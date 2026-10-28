<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use PDO;
use SkyRoute\Core\Database;

/** Cancellations, refunds, and reschedule requests. */
final class TripRepository
{
    private function pdo(): PDO
    {
        return Database::connection();
    }

    public function cancellationFor(int $bookingId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM booking_cancellations WHERE booking_id = :b');
        $stmt->execute([':b' => $bookingId]);
        return $stmt->fetch() ?: null;
    }

    public function insertCancellation(array $c): int
    {
        $stmt = $this->pdo()->prepare('
            INSERT INTO booking_cancellations (booking_id, user_id, reason, fare_total, fee_amount,
                                               seat_charges_refund, refund_amount, policy_rule)
            VALUES (:b, :u, :reason, :fare, :fee, :seats, :refund, :rule)
            RETURNING id
        ');
        $stmt->execute([
            ':b' => $c['booking_id'], ':u' => $c['user_id'], ':reason' => $c['reason'], ':fare' => $c['fare_total'],
            ':fee' => $c['fee_amount'], ':seats' => $c['seat_charges_refund'], ':refund' => $c['refund_amount'],
            ':rule' => $c['policy_rule'],
        ]);
        return (int) $stmt->fetchColumn();
    }

    public function insertRefund(array $r): void
    {
        $stmt = $this->pdo()->prepare('
            INSERT INTO refunds (refund_reference, booking_id, payment_id, cancellation_id, amount, complete_after)
            VALUES (:ref, :b, :p, :c, :amount, :after)
        ');
        $stmt->execute([
            ':ref' => $r['reference'], ':b' => $r['booking_id'], ':p' => $r['payment_id'],
            ':c' => $r['cancellation_id'], ':amount' => $r['amount'], ':after' => $r['complete_after'],
        ]);
    }

    public function refundForBooking(int $bookingId): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM refunds WHERE booking_id = :b ORDER BY id DESC LIMIT 1');
        $stmt->execute([':b' => $bookingId]);
        return $stmt->fetch() ?: null;
    }

    /** Refund with its owner, for ownership checks. */
    public function refundWithOwner(int $refundId): ?array
    {
        $stmt = $this->pdo()->prepare('
            SELECT r.*, b.user_id, b.booking_reference
            FROM refunds r JOIN bookings b ON b.id = r.booking_id WHERE r.id = :id
        ');
        $stmt->execute([':id' => $refundId]);
        return $stmt->fetch() ?: null;
    }

    /** Refunds whose simulated processing time has passed. Locked with SKIP LOCKED so parallel sweeps do not collide. */
    public function dueRefunds(int $limit = 50): array
    {
        $stmt = $this->pdo()->prepare("
            SELECT r.id, r.amount, r.refund_reference, b.user_id, b.booking_reference
            FROM refunds r JOIN bookings b ON b.id = r.booking_id
            WHERE r.status = 'processing' AND r.complete_after <= now()
            ORDER BY r.complete_after
            LIMIT :lim
            FOR UPDATE OF r SKIP LOCKED
        ");
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function completeRefund(int $refundId): void
    {
        $this->pdo()->prepare("UPDATE refunds SET status = 'completed', completed_at = now() WHERE id = :id")
            ->execute([':id' => $refundId]);
    }

    public function changesForBooking(int $bookingId): array
    {
        $stmt = $this->pdo()->prepare('
            SELECT bcr.*, ff.flight_number AS from_number, al1.code AS from_airline,
                   tf.flight_number AS to_number, al2.code AS to_airline,
                   tf.departure_at AS to_departure_at, tf.arrival_at AS to_arrival_at,
                   o.time_zone AS to_origin_tz, d.time_zone AS to_dest_tz
            FROM booking_change_requests bcr
            JOIN flights ff ON ff.id = bcr.from_flight_id
            JOIN airlines al1 ON al1.id = ff.airline_id
            JOIN flights tf ON tf.id = bcr.to_flight_id
            JOIN airlines al2 ON al2.id = tf.airline_id
            JOIN airports o ON o.id = tf.origin_airport_id
            JOIN airports d ON d.id = tf.destination_airport_id
            WHERE bcr.booking_id = :b
            ORDER BY bcr.created_at DESC
        ');
        $stmt->execute([':b' => $bookingId]);
        return $stmt->fetchAll();
    }

    public function findChangeOwned(int $userId, int $changeId, bool $lock = false): ?array
    {
        $stmt = $this->pdo()->prepare(
            'SELECT * FROM booking_change_requests WHERE id = :id AND user_id = :u' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':id' => $changeId, ':u' => $userId]);
        return $stmt->fetch() ?: null;
    }

    public function insertChange(array $c): int
    {
        $stmt = $this->pdo()->prepare('
            INSERT INTO booking_change_requests (booking_id, user_id, leg, from_flight_id, to_flight_id,
                                                 change_fee, fare_difference, reason)
            VALUES (:b, :u, :leg, :from, :to, :fee, :diff, :reason)
            RETURNING id
        ');
        $stmt->execute([
            ':b' => $c['booking_id'], ':u' => $c['user_id'], ':leg' => $c['leg'], ':from' => $c['from_flight_id'],
            ':to' => $c['to_flight_id'], ':fee' => $c['change_fee'], ':diff' => $c['fare_difference'], ':reason' => $c['reason'],
        ]);
        return (int) $stmt->fetchColumn();
    }

    public function pendingChangeFor(int $bookingId, string $leg): ?array
    {
        $stmt = $this->pdo()->prepare("SELECT id FROM booking_change_requests WHERE booking_id = :b AND leg = :leg AND status = 'pending'");
        $stmt->execute([':b' => $bookingId, ':leg' => $leg]);
        return $stmt->fetch() ?: null;
    }

    public function setChangeStatus(int $changeId, string $status): void
    {
        $this->pdo()->prepare('UPDATE booking_change_requests SET status = :s, decided_at = now() WHERE id = :id')
            ->execute([':s' => $status, ':id' => $changeId]);
    }

    /** Seats still free for a cabin on a flight, counting expired holds as free. */
    public function availableSeats(int $flightId, string $cabin): int
    {
        $stmt = $this->pdo()->prepare("
            SELECT COUNT(*) FROM flight_seats fs
            JOIN aircraft_seats s ON s.id = fs.aircraft_seat_id
            WHERE fs.flight_id = :f AND s.cabin_class = :c
              AND (fs.status = 'available' OR (fs.status = 'held' AND fs.held_until < now()))
        ");
        $stmt->execute([':f' => $flightId, ':c' => $cabin]);
        return (int) $stmt->fetchColumn();
    }
}
