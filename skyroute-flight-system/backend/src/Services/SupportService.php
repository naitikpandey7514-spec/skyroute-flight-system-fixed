<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\BookingRepository;
use SkyRoute\Repositories\NotificationRepository;

/** Support requests (tickets): customer and staff workflows, messages, attachments, and SLA due times. */
final class SupportService
{
    public const CATEGORIES = ['refund', 'cancellation', 'payment_failure', 'baggage', 'service', 'flight_issue', 'other'];
    public const STATUSES = ['open', 'in_progress', 'awaiting_customer', 'resolved', 'rejected'];
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];
    private const CLOSED = ['resolved', 'rejected'];
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private AuditLogger $audit;
    private NotificationRepository $notifications;

    public function __construct()
    {
        $this->audit = new AuditLogger();
        $this->notifications = new NotificationRepository();
    }

    public function create(int $userId, array $in, string $ip): array
    {
        $errors = [];
        $category = (string) ($in['category'] ?? '');
        if (!in_array($category, self::CATEGORIES, true)) {
            $errors['category'] = 'Choose a category.';
        }
        $subject = trim((string) ($in['subject'] ?? ''));
        if (mb_strlen($subject) < 5 || mb_strlen($subject) > 160) {
            $errors['subject'] = 'Subject must be 5 to 160 characters.';
        }
        $body = trim((string) ($in['body'] ?? ''));
        if (mb_strlen($body) < 10 || mb_strlen($body) > 2000) {
            $errors['body'] = 'Describe the issue in 10 to 2000 characters.';
        }

        $bookingId = null;
        $bookingRef = null;
        if (isset($in['booking_id']) && $in['booking_id'] !== '' && $in['booking_id'] !== null) {
            if (!ctype_digit((string) $in['booking_id'])) {
                $errors['booking_id'] = 'Choose one of your bookings.';
            } else {
                $booking = (new BookingRepository())->findOwned($userId, (int) $in['booking_id']);
                if ($booking === null) {
                    $errors['booking_id'] = 'Choose one of your bookings.';
                } else {
                    $bookingId = (int) $booking['id'];
                    $bookingRef = $booking['booking_reference'];
                }
            }
        }
        if ($errors !== []) {
            HttpException::validation($errors);
        }

        $priority = match ($category) {
            'payment_failure', 'flight_issue' => 'high',
            'other' => 'low',
            default => 'normal',
        };
        $due = (new DateTimeImmutable('now'))->modify('+' . (int) Config::get('support.sla_hours', 24) . ' hours');
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $reference = $this->newReference();
            $stmt = $pdo->prepare('
                INSERT INTO support_tickets (reference, user_id, booking_id, category, priority, subject, due_at)
                VALUES (:ref, :u, :b, :c, :p, :s, :d) RETURNING id
            ');
            $stmt->execute([':ref' => $reference, ':u' => $userId, ':b' => $bookingId, ':c' => $category,
                ':p' => $priority, ':s' => $subject, ':d' => $due->format('Y-m-d H:i:sP')]);
            $ticketId = (int) $stmt->fetchColumn();
            $this->addMessage($ticketId, $userId, 'customer', $body, false);
            $this->notifications->insert($userId, 'support_ticket_created', "Request {$reference} received",
                'We will reply within ' . Config::get('support.sla_hours', 24) . ' hours. You can follow progress under My requests.', $bookingId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->audit->record($userId, 'support.ticket_created', 'support_ticket', (string) $ticketId, ['category' => $category], $ip);
        return $this->presentTicket($this->ticketRow($ticketId), $bookingRef);
    }

    public function listMine(int $userId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM support_tickets WHERE user_id = :u ORDER BY updated_at DESC LIMIT 50');
        $stmt->execute([':u' => $userId]);
        return array_map(fn (array $t) => $this->presentTicket($t, null), $stmt->fetchAll());
    }

    /** Customer view hides internal notes. Staff view includes them. */
    public function detail(int $viewerId, int $ticketId, bool $staff): array
    {
        $t = $this->ticketRow($ticketId);
        if (!$staff && (int) $t['user_id'] !== $viewerId) {
            throw new HttpException(404, 'not_found', 'Request not found.');
        }
        $messages = Database::connection()->prepare('
            SELECT m.id, m.author_type, m.body, m.is_internal, m.created_at, u.full_name AS author
            FROM support_messages m LEFT JOIN users u ON u.id = m.author_user_id
            WHERE m.ticket_id = :t' . ($staff ? '' : ' AND NOT m.is_internal') . ' ORDER BY m.created_at, m.id
        ');
        $messages->execute([':t' => $ticketId]);
        $att = Database::connection()->prepare('SELECT id, original_name, mime, size_bytes, created_at FROM support_attachments WHERE ticket_id = :t ORDER BY id');
        $att->execute([':t' => $ticketId]);
        $bookingRef = null;
        if ($t['booking_id']) {
            $b = Database::connection()->prepare('SELECT booking_reference FROM bookings WHERE id = :b');
            $b->execute([':b' => $t['booking_id']]);
            $bookingRef = $b->fetchColumn() ?: null;
        }

        $out = $this->presentTicket($t, $bookingRef);
        $out['messages'] = array_map(fn (array $m) => [
            'id' => (int) $m['id'],
            'author_type' => $m['author_type'],
            'author' => $m['author_type'] === 'staff' ? 'SkyRoute support' : ($m['author_type'] === 'system' ? 'System' : ($m['author'] ?? 'You')),
            'body' => $m['body'],
            'internal' => (bool) $m['is_internal'],
            'created_at' => (new DateTimeImmutable($m['created_at']))->format(DATE_ATOM),
        ], $messages->fetchAll());
        $out['attachments'] = array_map(fn (array $a) => [
            'id' => (int) $a['id'], 'name' => $a['original_name'], 'mime' => $a['mime'], 'size_bytes' => (int) $a['size_bytes'],
        ], $att->fetchAll());
        $out['closed'] = in_array($t['status'], self::CLOSED, true);
        return $out;
    }

    public function customerReply(int $userId, int $ticketId, string $body, string $ip): array
    {
        $t = $this->ownedOrFail($userId, $ticketId);
        $this->assertOpen($t);
        $this->writeReply($ticketId, $userId, 'customer', $body, false, $t, null);
        if ($t['status'] === 'awaiting_customer') {
            Database::connection()->prepare("UPDATE support_tickets SET status = 'in_progress', updated_at = now() WHERE id = :id")
                ->execute([':id' => $ticketId]);
        }
        $this->audit->record($userId, 'support.customer_reply', 'support_ticket', (string) $ticketId, [], $ip);
        return $this->detail($userId, $ticketId, false);
    }

    public function attach(int $userId, int $ticketId, string $filename, string $base64, bool $staff, string $ip): array
    {
        $t = $staff ? $this->ticketRow($ticketId) : $this->ownedOrFail($userId, $ticketId);
        $this->assertOpen($t);
        $saved = AttachmentStore::save($ticketId, $userId, $filename, $base64);
        $this->audit->record($userId, 'support.attachment_added', 'support_ticket', (string) $ticketId, ['type' => $saved['mime']], $ip);
        return $saved;
    }

    public function staffList(array $f): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($f['status'] !== 'any') {
            $where[] = 't.status = :status';
            $params[':status'] = $f['status'];
        }
        if ($f['category'] !== 'any') {
            $where[] = 't.category = :category';
            $params[':category'] = $f['category'];
        }
        if ($f['priority'] !== 'any') {
            $where[] = 't.priority = :priority';
            $params[':priority'] = $f['priority'];
        }
        if ($f['mine']) {
            $where[] = 't.assigned_to = :me';
            $params[':me'] = $f['me'];
        }
        $stmt = Database::connection()->prepare('
            SELECT t.*, u.full_name AS customer, a.full_name AS assignee
            FROM support_tickets t JOIN users u ON u.id = t.user_id LEFT JOIN users a ON a.id = t.assigned_to
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY CASE t.priority WHEN \'urgent\' THEN 1 WHEN \'high\' THEN 2 WHEN \'normal\' THEN 3 ELSE 4 END, t.created_at
            LIMIT 100
        ');
        $stmt->execute($params);
        return array_map(fn (array $t) => $this->presentTicket($t, null) + [
            'customer' => $t['customer'], 'assignee' => $t['assignee'],
            'overdue' => !in_array($t['status'], self::CLOSED, true) && strtotime($t['due_at']) < time(),
        ], $stmt->fetchAll());
    }

    public function staffReply(int $staffId, int $ticketId, string $body, bool $internal, string $ip): array
    {
        $t = $this->ticketRow($ticketId);
        $this->writeReply($ticketId, $staffId, 'staff', $body, $internal, $t, $staffId);
        if (!$internal && in_array($t['status'], ['open', 'in_progress'], true)) {
            Database::connection()->prepare("UPDATE support_tickets SET status = 'awaiting_customer', updated_at = now() WHERE id = :id")
                ->execute([':id' => $ticketId]);
        }
        if (!$internal) {
            $this->notifications->insert((int) $t['user_id'], 'support_reply', "Update on request {$t['reference']}",
                'Our team has replied. Open the request to read it.', $t['booking_id'] ? (int) $t['booking_id'] : null);
        }
        $this->audit->record($staffId, $internal ? 'support.internal_note' : 'support.staff_reply', 'support_ticket', (string) $ticketId, [], $ip);
        return $this->detail($staffId, $ticketId, true);
    }

    /** Staff changes to status, priority, or assignment. Resolving or rejecting needs a note visible to the customer. */
    public function staffUpdate(int $staffId, int $ticketId, array $in, string $ip): array
    {
        $t = $this->ticketRow($ticketId);
        $status = $in['status'] ?? $t['status'];
        $priority = $in['priority'] ?? $t['priority'];
        $errors = [];
        if (!in_array($status, self::STATUSES, true)) {
            $errors['status'] = 'Choose a valid status.';
        }
        if (!in_array($priority, self::PRIORITIES, true)) {
            $errors['priority'] = 'Choose a valid priority.';
        }
        if ($errors !== []) {
            HttpException::validation($errors);
        }
        $closing = in_array($status, self::CLOSED, true) && !in_array($t['status'], self::CLOSED, true);
        if ($closing) {
            $note = trim((string) ($in['note'] ?? ''));
            if (mb_strlen($note) < 10) {
                HttpException::validation(['note' => 'Write a note of at least 10 characters for the customer before closing.']);
            }
            $this->writeReply($ticketId, $staffId, 'staff', $note, false, $t, $staffId);
            $this->notifications->insert((int) $t['user_id'], 'support_closed', "Request {$t['reference']} " . ($status === 'resolved' ? 'resolved' : 'closed'),
                'Our team has closed this request. The final note is in the request.', $t['booking_id'] ? (int) $t['booking_id'] : null);
        }
        $assignee = array_key_exists('assign_to_me', $in) && $in['assign_to_me'] ? $staffId : $t['assigned_to'];
        Database::connection()->prepare('
            UPDATE support_tickets SET status = :s, priority = :p, assigned_to = :a, updated_at = now(),
                   resolved_at = CASE WHEN :s2 IN (\'resolved\', \'rejected\') THEN COALESCE(resolved_at, now()) ELSE NULL END
            WHERE id = :id
        ')->execute([':s' => $status, ':s2' => $status, ':p' => $priority, ':a' => $assignee, ':id' => $ticketId]);
        $this->audit->record($staffId, 'support.updated', 'support_ticket', (string) $ticketId, [
            'from' => $t['status'], 'to' => $status, 'priority' => $priority,
        ], $ip);
        return $this->detail($staffId, $ticketId, true);
    }

    /** Ops notice to every passenger with a live booking on a flight. Recorded in the audit log. */
    public function flightNotice(int $staffId, int $flightId, string $message, string $ip): array
    {
        $stmt = Database::connection()->prepare("
            SELECT DISTINCT b.user_id FROM booking_flights bf JOIN bookings b ON b.id = bf.booking_id
            WHERE bf.flight_id = :f AND b.status IN ('PENDING_PAYMENT', 'CONFIRMED')
        ");
        $stmt->execute([':f' => $flightId]);
        $users = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        foreach ($users as $userId) {
            $this->notifications->insert($userId, 'ops_notice', 'Update about your flight', $message, null);
        }
        $this->audit->record($staffId, 'flight.passenger_notice', 'flight', (string) $flightId, ['recipients' => count($users)], $ip);
        return ['recipients' => count($users)];
    }

    private function writeReply(int $ticketId, int $authorId, string $type, string $body, bool $internal, array $t, ?int $staffId): void
    {
        $body = trim($body);
        if (mb_strlen($body) < 2 || mb_strlen($body) > 2000) {
            HttpException::validation(['body' => 'Write a message of 2 to 2000 characters.']);
        }
        $this->addMessage($ticketId, $authorId, $type, $body, $internal);
        Database::connection()->prepare('UPDATE support_tickets SET updated_at = now() WHERE id = :id')->execute([':id' => $ticketId]);
    }

    private function addMessage(int $ticketId, ?int $authorId, string $type, string $body, bool $internal): void
    {
        Database::connection()->prepare('INSERT INTO support_messages (ticket_id, author_user_id, author_type, body, is_internal)
                                         VALUES (:t, :u, :type, :b, :i)')
            ->execute([':t' => $ticketId, ':u' => $authorId, ':type' => $type, ':b' => $body, ':i' => $internal ? 'true' : 'false']);
    }

    private function assertOpen(array $t): void
    {
        if (in_array($t['status'], self::CLOSED, true)) {
            throw new HttpException(409, 'ticket_closed', 'This request is closed. Open a new request if you need more help.');
        }
    }

    private function ownedOrFail(int $userId, int $ticketId): array
    {
        $t = $this->ticketRow($ticketId);
        if ((int) $t['user_id'] !== $userId) {
            throw new HttpException(404, 'not_found', 'Request not found.');
        }
        return $t;
    }

    private function ticketRow(int $id): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM support_tickets WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'not_found', 'Request not found.');
        }
        return $row;
    }

    private function newReference(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $ref = 'SUP-';
            for ($k = 0; $k < 6; $k++) {
                $ref .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $stmt = Database::connection()->prepare('SELECT 1 FROM support_tickets WHERE reference = :r');
            $stmt->execute([':r' => $ref]);
            if ($stmt->fetchColumn() === false) {
                return $ref;
            }
        }
        throw new \RuntimeException('Could not allocate a request reference.');
    }

    private function presentTicket(array $t, ?string $bookingRef): array
    {
        return [
            'id' => (int) $t['id'],
            'reference' => $t['reference'],
            'category' => $t['category'],
            'status' => $t['status'],
            'priority' => $t['priority'],
            'subject' => $t['subject'],
            'booking_id' => $t['booking_id'] !== null ? (int) $t['booking_id'] : null,
            'booking_reference' => $bookingRef,
            'due_at' => (new DateTimeImmutable($t['due_at']))->format(DATE_ATOM),
            'created_at' => (new DateTimeImmutable($t['created_at']))->format(DATE_ATOM),
            'updated_at' => (new DateTimeImmutable($t['updated_at']))->format(DATE_ATOM),
            'resolved_at' => $t['resolved_at'] ? (new DateTimeImmutable($t['resolved_at']))->format(DATE_ATOM) : null,
            'status_note' => match ($t['status']) {
                'open' => 'Received. Our team will reply soon.',
                'in_progress' => 'Being handled by our team.',
                'awaiting_customer' => 'We need a reply from you to continue.',
                'resolved' => 'Resolved.',
                'rejected' => 'Closed. See the final message for details.',
                default => '',
            },
        ];
    }
}
