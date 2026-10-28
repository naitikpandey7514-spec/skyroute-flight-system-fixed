<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use PDOException;
use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\BookingRepository;
use SkyRoute\Repositories\NotificationRepository;
use SkyRoute\Repositories\PaymentRepository;
use SkyRoute\Repositories\TicketRepository;

/**
 * DEMO payments. Nothing is sent to a bank or card network. The payment method details are validated
 * for format only, reduced to a masked label, and discarded. Outcomes come from the chosen simulation scenario.
 *
 * Confirmation rules:
 *  - The amount is always the booking total from the database. The client cannot choose it.
 *  - Only the "success" scenario confirms a booking. Failed and cancelled attempts leave the booking awaiting payment.
 *  - Processing locks the payment and booking rows, so a double-click or retry cannot confirm the booking twice.
 */
final class PaymentService
{
    private const METHODS = ['upi', 'debit_card', 'credit_card', 'net_banking', 'wallet'];
    private const SCENARIOS = ['success', 'failed', 'cancelled'];
    private const BANKS = ['demo_bank_a' => 'Demo Bank A', 'demo_bank_b' => 'Demo Bank B', 'demo_bank_c' => 'Demo Bank C'];
    private const WALLETS = ['demo_wallet_a' => 'Demo Wallet A', 'demo_wallet_b' => 'Demo Wallet B'];

    private PaymentRepository $payments;
    private BookingRepository $bookings;
    private NotificationRepository $notifications;
    private TicketRepository $tickets;
    private AuditLogger $audit;

    public function __construct()
    {
        $this->payments = new PaymentRepository();
        $this->bookings = new BookingRepository();
        $this->notifications = new NotificationRepository();
        $this->tickets = new TicketRepository();
        $this->audit = new AuditLogger();
    }

    public function create(int $userId, array $input, string $key, string $ip): array
    {
        $bookingId = ctype_digit((string) ($input['booking_id'] ?? '')) ? (int) $input['booking_id'] : 0;
        $method = (string) ($input['method'] ?? '');
        if ($bookingId === 0) {
            $this->fail(['booking_id' => 'Booking is required.']);
        }
        if (!in_array($method, self::METHODS, true)) {
            $this->fail(['method' => 'Choose a payment method.']);
        }
        $details = is_array($input['details'] ?? null) ? $input['details'] : [];
        $masked = $this->validateMethod($method, $details);

        $hash = hash('sha256', json_encode([$bookingId, $method, $masked], JSON_THROW_ON_ERROR));
        $existing = $this->payments->findByIdempotency($userId, $key);
        if ($existing !== null) {
            if (!hash_equals((string) $existing['request_hash'], $hash)) {
                throw new HttpException(409, 'idempotency_conflict', 'This request key was already used for a different payment.');
            }
            return ['payment' => self::present($existing), 'replayed' => true];
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $booking = $this->bookings->findOwned($userId, $bookingId, true);
            if ($booking === null) {
                throw new HttpException(404, 'not_found', 'Booking not found.');
            }
            if ($booking['status'] === 'CONFIRMED' || $this->payments->hasSuccess($bookingId)) {
                throw new HttpException(409, 'already_paid', 'This booking has already been paid.');
            }
            if ($booking['status'] !== 'PENDING_PAYMENT') {
                throw new HttpException(409, 'booking_not_payable', 'This booking is not awaiting payment.');
            }
            if (strtotime($booking['expires_at']) <= time()) {
                throw new HttpException(409, 'booking_expired', 'The seat hold for this booking has expired. Start a new booking.');
            }
            if ($this->payments->countAttempts($bookingId) >= (int) Config::get('payment.max_attempts', 5)) {
                throw new HttpException(429, 'too_many_attempts', 'Too many payment attempts for this booking. Start a new booking.');
            }

            $paymentId = $this->payments->insert([
                'reference' => $this->newReference(),
                'booking_id' => $bookingId,
                'user_id' => $userId,
                'method' => $method,
                'amount' => $booking['total_amount'],
                'masked' => $masked,
                'hash' => $hash,
                'key' => $key,
            ]);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e->getCode() === '23505') {
                throw new HttpException(409, 'conflict', 'A payment with this request was already created. Refresh and try again.');
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->audit->record($userId, 'payment.created', 'payment', (string) $paymentId, ['method' => $method, 'booking_id' => $bookingId], $ip);
        return ['payment' => self::present($this->payments->findOwned($userId, $paymentId)), 'replayed' => false];
    }

    /** Runs the demo outcome for a payment. Terminal states are returned unchanged, so repeated calls are safe. */
    public function process(int $userId, int $paymentId, string $scenario, string $ip): array
    {
        if (!in_array($scenario, self::SCENARIOS, true)) {
            $this->fail(['scenario' => 'Choose a simulation scenario.']);
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $payment = $this->payments->findOwned($userId, $paymentId, true);
            if ($payment === null) {
                throw new HttpException(404, 'not_found', 'Payment not found.');
            }
            if (in_array($payment['status'], ['succeeded', 'failed', 'cancelled'], true)) {
                $pdo->commit();
                return ['payment' => self::present($payment)];
            }

            $booking = $this->bookings->findOwned($userId, (int) $payment['booking_id'], true);
            $bookingId = (int) $payment['booking_id'];

            if ($booking['status'] !== 'PENDING_PAYMENT') {
                $this->payments->finish($paymentId, 'failed', 'The booking is no longer awaiting payment.', null);
            } elseif (strtotime($booking['expires_at']) <= time()) {
                $this->payments->finish($paymentId, 'failed', 'The seat hold expired before payment was completed.', null);
            } elseif ($scenario === 'failed') {
                $this->payments->finish($paymentId, 'failed', 'Demo bank declined the payment. No money was taken.', null);
            } elseif ($scenario === 'cancelled') {
                $this->payments->finish($paymentId, 'cancelled', 'Payment was cancelled on the demo bank page.', null);
            } else {
                $this->confirm($userId, $paymentId, $bookingId, $payment, $booking);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $result = self::present($this->payments->findOwned($userId, $paymentId));
        $this->audit->record($userId, 'payment.processed', 'payment', (string) $paymentId, ['status' => $result['status'], 'scenario' => $scenario], $ip);
        return ['payment' => $result];
    }

    public function show(int $userId, int $paymentId): array
    {
        $payment = $this->payments->findOwned($userId, $paymentId);
        if ($payment === null) {
            throw new HttpException(404, 'not_found', 'Payment not found.');
        }
        return self::present($payment);
    }

    /** Runs inside process(): marks the payment, confirms the booking, books seats, and issues tickets. */
    private function confirm(int $userId, int $paymentId, int $bookingId, array $payment, array $booking): void
    {
        $this->payments->finish($paymentId, 'succeeded', null, 'DEMO-' . strtoupper(bin2hex(random_bytes(5))));
        $this->bookings->markConfirmed($bookingId);
        $this->bookings->bookHeldSeats($bookingId);
        $this->tickets->issue($bookingId, $this->bookings->passengerIds($bookingId));

        $receiptNumber = 'RCPT-' . gmdate('Ymd') . '-' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->payments->insertReceipt($bookingId, $paymentId, $receiptNumber);

        $this->notifications->insert(
            $userId,
            'booking_confirmed',
            'Booking ' . $booking['booking_reference'] . ' confirmed',
            'Your demo payment was successful. Your e-ticket and receipt are ready to download.',
            $bookingId
        );
        $this->audit->record($userId, 'booking.confirmed', 'booking', (string) $bookingId, ['payment_id' => $paymentId]);
    }

    /**
     * Checks the method details and returns a masked label. Card numbers are checked with Luhn and never stored.
     * CVV is never requested or accepted.
     */
    private function validateMethod(string $method, array $d): string
    {
        switch ($method) {
            case 'upi':
                $vpa = trim((string) ($d['vpa'] ?? ''));
                if (preg_match('/^[a-zA-Z0-9.\-_]{2,256}@[a-zA-Z]{2,64}$/', $vpa) !== 1) {
                    $this->fail(['details.vpa' => 'Enter a valid UPI ID, for example name@bank.']);
                }
                return substr($vpa, 0, 1) . '***@' . explode('@', $vpa)[1];

            case 'debit_card':
            case 'credit_card':
                $name = trim((string) ($d['card_name'] ?? ''));
                if (mb_strlen($name) < 2 || preg_match("/^[\\p{L} .'\\-]+$/u", $name) !== 1) {
                    $this->fail(['details.card_name' => 'Enter the name printed on the card.']);
                }
                $number = preg_replace('/[\s-]/', '', (string) ($d['card_number'] ?? '')) ?? '';
                if (preg_match('/^[0-9]{13,19}$/', $number) !== 1 || !self::luhnValid($number)) {
                    $this->fail(['details.card_number' => 'Enter a valid card number. For a demo, 4111 1111 1111 1111 works.']);
                }
                $expiry = (string) ($d['card_expiry'] ?? '');
                if (preg_match('/^(0[1-9]|1[0-2])\/([0-9]{2})$/', $expiry, $m) !== 1) {
                    $this->fail(['details.card_expiry' => 'Enter the expiry as MM/YY.']);
                }
                $endOfMonth = DateTimeImmutable::createFromFormat('!m/y', $expiry)->modify('last day of this month');
                if ($endOfMonth < new DateTimeImmutable('today')) {
                    $this->fail(['details.card_expiry' => 'This card has expired.']);
                }
                $brand = match ($number[0]) { '4' => 'Visa', '5' => 'Mastercard', '3' => 'Amex', default => 'Card' };
                $kind = $method === 'debit_card' ? 'Debit' : 'Credit';
                return "{$kind} {$brand} ending " . substr($number, -4);

            case 'net_banking':
                $bank = (string) ($d['bank'] ?? '');
                if (!isset(self::BANKS[$bank])) {
                    $this->fail(['details.bank' => 'Choose a bank.']);
                }
                return self::BANKS[$bank];

            case 'wallet':
                $wallet = (string) ($d['wallet'] ?? '');
                if (!isset(self::WALLETS[$wallet])) {
                    $this->fail(['details.wallet' => 'Choose a wallet.']);
                }
                return self::WALLETS[$wallet];
        }
        $this->fail(['method' => 'Choose a payment method.']);
    }

    private static function luhnValid(string $number): bool
    {
        $sum = 0;
        $double = false;
        for ($i = strlen($number) - 1; $i >= 0; $i--) {
            $digit = (int) $number[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = !$double;
        }
        return $sum % 10 === 0;
    }

    private function newReference(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ0123456789';
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $ref = 'PAY';
            for ($i = 0; $i < 9; $i++) {
                $ref .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            return $ref;
        }
        throw new \RuntimeException('Could not allocate a payment reference.');
    }

    public static function present(array $p): array
    {
        $iso = fn (?string $v) => $v ? (new DateTimeImmutable($v))->format(DATE_ATOM) : null;
        return [
            'id' => (int) $p['id'],
            'reference' => $p['payment_reference'],
            'booking_id' => (int) $p['booking_id'],
            'method' => $p['method'],
            'status' => $p['status'],
            'amount' => (float) $p['amount'],
            'currency' => $p['currency'],
            'masked_instrument' => $p['masked_instrument'],
            'failure_reason' => $p['failure_reason'],
            'created_at' => $iso($p['created_at']),
            'completed_at' => $iso($p['completed_at']),
            'provider' => 'demo',
            'demo' => true,
        ];
    }

    private function fail(array $fields): never
    {
        throw new HttpException(422, 'validation_failed', 'Please correct the highlighted fields.', ['fields' => $fields]);
    }
}
