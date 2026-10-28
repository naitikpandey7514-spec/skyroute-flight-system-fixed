<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use PDO;
use SkyRoute\Core\Database;

final class PaymentRepository
{
    public function findByIdempotency(int $userId, string $key): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM payments WHERE user_id = :user AND idempotency_key = :key');
        $stmt->execute([':user' => $userId, ':key' => $key]);
        return $stmt->fetch() ?: null;
    }

    public function findOwned(int $userId, int $paymentId, bool $lock = false): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM payments WHERE id = :id AND user_id = :user' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':id' => $paymentId, ':user' => $userId]);
        return $stmt->fetch() ?: null;
    }

    public function hasSuccess(int $bookingId): bool
    {
        $stmt = Database::connection()->prepare("SELECT 1 FROM payments WHERE booking_id = :b AND status = 'succeeded'");
        $stmt->execute([':b' => $bookingId]);
        return $stmt->fetchColumn() !== false;
    }

    /** Attempts that count toward the limit: everything except payments still in progress. */
    public function countAttempts(int $bookingId): int
    {
        $stmt = Database::connection()->prepare('SELECT COUNT(*) FROM payments WHERE booking_id = :b');
        $stmt->execute([':b' => $bookingId]);
        return (int) $stmt->fetchColumn();
    }

    public function insert(array $p): int
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO payments (payment_reference, booking_id, user_id, method, amount, currency, status,
                                  masked_instrument, request_hash, idempotency_key)
            VALUES (:ref, :booking, :user, :method, :amount, :currency, \'initiated\', :masked, :hash, :key)
            RETURNING id
        ');
        $stmt->execute([
            ':ref' => $p['reference'], ':booking' => $p['booking_id'], ':user' => $p['user_id'],
            ':method' => $p['method'], ':amount' => $p['amount'], ':currency' => 'INR',
            ':masked' => $p['masked'], ':hash' => $p['hash'], ':key' => $p['key'],
        ]);
        return (int) $stmt->fetchColumn();
    }

    public function finish(int $paymentId, string $status, ?string $reason, ?string $providerRef): void
    {
        $stmt = Database::connection()->prepare('
            UPDATE payments
            SET status = :status, failure_reason = :reason, provider_reference = :pref,
                completed_at = now(), updated_at = now()
            WHERE id = :id
        ');
        $stmt->execute([':status' => $status, ':reason' => $reason, ':pref' => $providerRef, ':id' => $paymentId]);
    }

    public function markProcessing(int $paymentId): void
    {
        Database::connection()->prepare("UPDATE payments SET status = 'processing', updated_at = now() WHERE id = :id AND status = 'initiated'")
            ->execute([':id' => $paymentId]);
    }

    public function successfulForBooking(int $bookingId): ?array
    {
        $stmt = Database::connection()->prepare("SELECT * FROM payments WHERE booking_id = :b AND status = 'succeeded'");
        $stmt->execute([':b' => $bookingId]);
        return $stmt->fetch() ?: null;
    }

    public function insertReceipt(int $bookingId, int $paymentId, string $number): void
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO receipts (booking_id, payment_id, receipt_number) VALUES (:b, :p, :n)
        ');
        $stmt->execute([':b' => $bookingId, ':p' => $paymentId, ':n' => $number]);
    }

    public function receiptForBooking(int $bookingId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM receipts WHERE booking_id = :b ORDER BY id DESC LIMIT 1');
        $stmt->execute([':b' => $bookingId]);
        return $stmt->fetch() ?: null;
    }
}
