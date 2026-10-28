<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\NotificationRepository;
use SkyRoute\Repositories\TripRepository;

/**
 * Simulated refunds. A refund moves from "processing" to "completed" after a configured delay.
 * No money moves. Completion is performed by a sweep that runs on reads and from bin/process_refunds.php.
 */
final class RefundService
{
    public static function completeDue(): int
    {
        $trips = new TripRepository();
        $notifications = new NotificationRepository();
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $due = $trips->dueRefunds();
            foreach ($due as $r) {
                $trips->completeRefund((int) $r['id']);
                $notifications->insert(
                    (int) $r['user_id'],
                    'refund_completed',
                    'Refund completed for booking ' . $r['booking_reference'],
                    'Your simulated refund of INR ' . number_format((float) $r['amount'], 2, '.', ',')
                        . ' (reference ' . $r['refund_reference'] . ') has completed. This is a demo workflow.',
                    null
                );
            }
            $pdo->commit();
            return count($due);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[refunds] sweep failed: ' . $e->getMessage());
            return 0;
        }
    }

    public function show(int $userId, int $refundId): array
    {
        self::completeDue();
        $refund = (new TripRepository())->refundWithOwner($refundId);
        if ($refund === null || (int) $refund['user_id'] !== $userId) {
            throw new HttpException(404, 'not_found', 'Refund not found.');
        }
        return self::present($refund);
    }

    public static function present(array $r): array
    {
        $iso = fn (?string $v) => $v ? (new DateTimeImmutable($v))->format(DATE_ATOM) : null;
        return [
            'id' => (int) $r['id'],
            'reference' => $r['refund_reference'],
            'booking_id' => (int) $r['booking_id'],
            'amount' => (float) $r['amount'],
            'currency' => $r['currency'],
            'status' => $r['status'],
            'created_at' => $iso($r['created_at']),
            'complete_after' => $iso($r['complete_after']),
            'completed_at' => $iso($r['completed_at']),
            'provider' => 'demo',
            'demo' => true,
            'notice' => 'Simulated refund workflow. No money is moved.',
        ];
    }
}
