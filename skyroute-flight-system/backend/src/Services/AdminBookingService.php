<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use SkyRoute\Core\Database;
use SkyRoute\Services\PricingService;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\NotificationRepository;

/** Staff booking search and reschedule approvals. Approval moves the passenger and re-allocates seats. */
final class AdminBookingService
{
    private AuditLogger $audit;
    private NotificationRepository $notifications;

    public function __construct()
    {
        $this->audit = new AuditLogger();
        $this->notifications = new NotificationRepository();
    }

    public function bookings(string $q, string $status): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($status !== 'any') {
            $where[] = 'b.status = :status';
            $params[':status'] = $status;
        }
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(b.booking_reference ILIKE :q1 OR b.contact_email ILIKE :q2 OR EXISTS (SELECT 1 FROM booking_passengers bp WHERE bp.booking_id = b.id AND bp.full_name ILIKE :q3))';
            $params += [':q1' => $like, ':q2' => $like, ':q3' => $like];
        }
        $stmt = Database::connection()->prepare('
            SELECT b.id, b.booking_reference, b.status, b.trip_type, b.total_amount, b.created_at, b.contact_email,
                   b.adults + b.children + b.infants AS travellers,
                   (SELECT string_agg(bp.full_name, \', \' ORDER BY bp.sequence) FROM booking_passengers bp WHERE bp.booking_id = b.id) AS passengers
            FROM bookings b WHERE ' . implode(' AND ', $where) . ' ORDER BY b.created_at DESC LIMIT 100
        ');
        $stmt->execute($params);
        return array_map(fn (array $r) => [
            'id' => (int) $r['id'],
            'reference' => $r['booking_reference'],
            'status' => $r['status'],
            'trip_type' => $r['trip_type'],
            'total' => (float) $r['total_amount'],
            'created_at' => (new DateTimeImmutable($r['created_at']))->format(DATE_ATOM),
            'contact_email' => $r['contact_email'],
            'travellers' => (int) $r['travellers'],
            'passengers' => $r['passengers'],
        ], $stmt->fetchAll());
    }

    public function changes(string $status): array
    {
        $where = $status === 'any' ? '1 = 1' : 'bcr.status = :status';
        $stmt = Database::connection()->prepare("
            SELECT bcr.id, bcr.leg, bcr.status, bcr.change_fee, bcr.fare_difference, bcr.reason, bcr.staff_note,
                   bcr.created_at, bcr.decided_at, b.id AS booking_id, b.booking_reference,
                   a1.code || ' ' || f1.flight_number AS from_flight, o1.iata_code || '-' || d1.iata_code AS route,
                   a2.code || ' ' || f2.flight_number AS to_flight, f2.departure_at AS to_departure_at
            FROM booking_change_requests bcr
            JOIN bookings b ON b.id = bcr.booking_id
            JOIN flights f1 ON f1.id = bcr.from_flight_id JOIN airlines a1 ON a1.id = f1.airline_id
            JOIN airports o1 ON o1.id = f1.origin_airport_id JOIN airports d1 ON d1.id = f1.destination_airport_id
            JOIN flights f2 ON f2.id = bcr.to_flight_id JOIN airlines a2 ON a2.id = f2.airline_id
            WHERE $where
            ORDER BY bcr.created_at DESC LIMIT 100
        ");
        if ($status !== 'any') {
            $stmt->execute([':status' => $status]);
        } else {
            $stmt->execute();
        }
        return array_map(fn (array $r) => [
            'id' => (int) $r['id'],
            'booking_id' => (int) $r['booking_id'],
            'reference' => $r['booking_reference'],
            'leg' => $r['leg'],
            'route' => $r['route'],
            'from_flight' => $r['from_flight'],
            'to_flight' => $r['to_flight'],
            'to_departure_at' => (new DateTimeImmutable($r['to_departure_at']))->format(DATE_ATOM),
            'status' => $r['status'],
            'change_fee' => (float) $r['change_fee'],
            'fare_difference' => (float) $r['fare_difference'],
            'reason' => $r['reason'],
            'staff_note' => $r['staff_note'],
            'created_at' => (new DateTimeImmutable($r['created_at']))->format(DATE_ATOM),
        ], $stmt->fetchAll());
    }

    /**
     * Applies a reschedule: moves the leg to the new flight, releases the old seats, allocates seats on the new
     * flight in the same cabin, and recalculates the leg price from the new flight's fare.
     *
     * The change fee and fare difference are recorded and sent to the passenger. Collecting them is not implemented
     * in this build, so the booking total changes and the amount due is a recorded adjustment.
     */
    public function approve(int $changeId, string $note, int $adminId, string $ip): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $change = $this->one("SELECT * FROM booking_change_requests WHERE id = :id FOR UPDATE", [':id' => $changeId]);
            if ($change === null) {
                throw new HttpException(404, 'not_found', 'Reschedule request not found.');
            }
            if ($change['status'] !== 'pending') {
                throw new HttpException(409, 'not_pending', 'Only pending requests can be approved.');
            }
            $bookingId = (int) $change['booking_id'];
            $booking = $this->one('SELECT * FROM bookings WHERE id = :id FOR UPDATE', [':id' => $bookingId]);
            if ($booking['status'] !== 'CONFIRMED') {
                throw new HttpException(409, 'booking_not_confirmed', 'Only confirmed bookings can be rescheduled.');
            }
            $leg = $this->one('SELECT * FROM booking_flights WHERE booking_id = :b AND leg = :leg FOR UPDATE',
                [':b' => $bookingId, ':leg' => $change['leg']]);
            $oldFlightId = (int) $leg['flight_id'];
            $newFlightId = (int) $change['to_flight_id'];

            $new = $this->one('
                SELECT f.id, f.status, f.departure_at, o.iata_code AS origin, d.iata_code AS dest
                FROM flights f JOIN airports o ON o.id = f.origin_airport_id JOIN airports d ON d.id = f.destination_airport_id
                WHERE f.id = :id
            ', [':id' => $newFlightId]);
            $old = $this->one('
                SELECT o.iata_code AS origin, d.iata_code AS dest FROM flights f
                JOIN airports o ON o.id = f.origin_airport_id JOIN airports d ON d.id = f.destination_airport_id WHERE f.id = :id
            ', [':id' => $oldFlightId]);
            if ($new['status'] === 'cancelled' || strtotime($new['departure_at']) <= time()
                || $new['origin'] !== $old['origin'] || $new['dest'] !== $old['dest']) {
                throw new HttpException(409, 'flight_unavailable', 'The requested flight can no longer be used for this change.');
            }
            if ((int) $pdo->query("SELECT COUNT(*) FROM booking_flights WHERE booking_id = {$bookingId} AND flight_id = {$newFlightId}")->fetchColumn() > 0) {
                throw new HttpException(409, 'already_on_booking', 'The booking already includes that flight.');
            }

            $fare = $this->one('
                SELECT ff.base_fare, ff.taxes_and_fees, fc.id AS fare_class_id, fc.code AS fare_code,
                       fc.baggage_kg, fc.cabin_bag_kg
                FROM flight_fares ff JOIN fare_classes fc ON fc.id = ff.fare_class_id
                WHERE ff.flight_id = :f AND ff.cabin_class = :c AND ff.is_active
            ', [':f' => $newFlightId, ':c' => $leg['cabin_class']]);
            if ($fare === null) {
                throw new HttpException(409, 'cabin_unavailable', 'That cabin is not offered on the new flight.');
            }

            $passengers = $pdo->prepare('SELECT id, passenger_type FROM booking_passengers WHERE booking_id = :b ORDER BY sequence');
            $passengers->execute([':b' => $bookingId]);
            $needing = array_values(array_filter($passengers->fetchAll(), fn (array $p) => $p['passenger_type'] !== 'infant'));

            // Release the old seats for this leg.
            $oldSeats = $pdo->prepare('SELECT flight_seat_id FROM booking_seats WHERE booking_id = :b AND flight_id = :f AND is_active');
            $oldSeats->execute([':b' => $bookingId, ':f' => $oldFlightId]);
            $oldIds = array_map('intval', $oldSeats->fetchAll(\PDO::FETCH_COLUMN));
            if ($oldIds !== []) {
                $in = implode(',', $oldIds);
                $pdo->exec("UPDATE flight_seats SET status = 'available', held_until = NULL, booking_id = NULL WHERE id IN ({$in})");
            }
            $pdo->prepare('UPDATE booking_seats SET is_active = FALSE WHERE booking_id = :b AND flight_id = :f AND is_active')
                ->execute([':b' => $bookingId, ':f' => $oldFlightId]);

            // Allocate new seats in the same cabin, front to back.
            $pick = $pdo->prepare("
                SELECT fs.id AS flight_seat_id, s.seat_number, s.seat_surcharge, s.id AS aircraft_seat_id
                FROM flight_seats fs JOIN aircraft_seats s ON s.id = fs.aircraft_seat_id
                WHERE fs.flight_id = :f AND s.cabin_class = :c AND fs.status = 'available'
                ORDER BY s.seat_row, s.seat_letter
                FOR UPDATE OF fs SKIP LOCKED
                LIMIT :n
            ");
            $pick->bindValue(':f', $newFlightId, \PDO::PARAM_INT);
            $pick->bindValue(':c', $leg['cabin_class']);
            $pick->bindValue(':n', count($needing), \PDO::PARAM_INT);
            $pick->execute();
            $free = $pick->fetchAll();
            if (count($free) < count($needing)) {
                throw new HttpException(409, 'insufficient_seats', 'The new flight does not have enough seats for every passenger in this cabin.');
            }

            $insertSeat = $pdo->prepare('
                INSERT INTO booking_seats (booking_id, booking_passenger_id, flight_id, flight_seat_id, seat_number, cabin_class, surcharge, is_active)
                VALUES (:b, :p, :f, :fs, :seat, :c, :s, TRUE)
            ');
            $seatCharges = 0;
            $bookedIds = [];
            foreach ($needing as $i => $p) {
                $seat = $free[$i];
                $insertSeat->execute([':b' => $bookingId, ':p' => $p['id'], ':f' => $newFlightId, ':fs' => $seat['flight_seat_id'],
                    ':seat' => $seat['seat_number'], ':c' => $leg['cabin_class'], ':s' => $seat['seat_surcharge']]);
                $seatCharges += PricingService::toPaise($seat['seat_surcharge']);
                $bookedIds[] = (int) $seat['flight_seat_id'];
            }
            if ($bookedIds !== []) {
                $in = implode(',', $bookedIds);
                $pdo->exec("UPDATE flight_seats SET status = 'booked', booking_id = {$bookingId}, held_until = NULL WHERE id IN ({$in})");
            }

            // Recalculate the leg price from the new flight's fare.
            $breakdown = PricingService::breakdown(
                PricingService::toPaise($fare['base_fare']), PricingService::toPaise($fare['taxes_and_fees']),
                (int) $booking['adults'], (int) $booking['children'], (int) $booking['infants']
            );
            $newLeg = PricingService::toPaise($breakdown['total']) + $seatCharges;
            $oldLeg = PricingService::toPaise($leg['leg_total']);

            $pdo->prepare('
                UPDATE booking_flights SET flight_id = :nf, fare_code = :fare, base_per_adult = :base, taxes_per_adult = :tax,
                       seat_charges_total = :seats, leg_total = :total, baggage_check_in_kg = :ci, baggage_cabin_kg = :cb
                WHERE id = :id
            ')->execute([
                ':nf' => $newFlightId, ':fare' => $fare['fare_code'],
                ':base' => PricingService::fromPaise(PricingService::toPaise($fare['base_fare'])),
                ':tax' => PricingService::fromPaise(PricingService::toPaise($fare['taxes_and_fees'])),
                ':seats' => PricingService::fromPaise($seatCharges), ':total' => PricingService::fromPaise($newLeg),
                ':ci' => $fare['baggage_kg'], ':cb' => $fare['cabin_bag_kg'], ':id' => $leg['id'],
            ]);
            $newTotal = PricingService::toPaise($booking['total_amount']) - $oldLeg + $newLeg;
            $pdo->prepare('UPDATE bookings SET total_amount = :t, updated_at = now() WHERE id = :id')
                ->execute([':t' => PricingService::fromPaise($newTotal), ':id' => $bookingId]);

            $pdo->prepare("UPDATE booking_change_requests SET status = 'approved', decided_at = now(), staff_note = :n WHERE id = :id")
                ->execute([':n' => mb_substr($note, 0, 200), ':id' => $changeId]);

            $this->notifications->insert((int) $booking['user_id'], 'reschedule_approved',
                'Reschedule approved for booking ' . $booking['booking_reference'],
                'Your ' . $change['leg'] . ' flight has been changed. Check your booking for the new flight and seats. '
                . 'Recorded change fee: INR ' . number_format((float) $change['change_fee'], 2, '.', ',') . '.', $bookingId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->audit->record($adminId, 'booking.reschedule_approved', 'booking_change_request', (string) $changeId, ['booking_id' => $bookingId], $ip);
        return ['id' => $changeId, 'status' => 'approved', 'booking_id' => $bookingId];
    }

    public function reject(int $changeId, string $note, int $adminId, string $ip): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $change = $this->one('SELECT bcr.*, b.user_id, b.booking_reference FROM booking_change_requests bcr
                                  JOIN bookings b ON b.id = bcr.booking_id WHERE bcr.id = :id FOR UPDATE OF bcr', [':id' => $changeId]);
            if ($change === null) {
                throw new HttpException(404, 'not_found', 'Reschedule request not found.');
            }
            if ($change['status'] !== 'pending') {
                throw new HttpException(409, 'not_pending', 'Only pending requests can be rejected.');
            }
            $pdo->prepare("UPDATE booking_change_requests SET status = 'rejected', decided_at = now(), staff_note = :n WHERE id = :id")
                ->execute([':n' => mb_substr($note, 0, 200), ':id' => $changeId]);
            $this->notifications->insert((int) $change['user_id'], 'reschedule_rejected',
                'Reschedule not approved for booking ' . $change['booking_reference'],
                'Your booking is unchanged. ' . ($note !== '' ? 'Note: ' . $note : ''), (int) $change['booking_id']);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->audit->record($adminId, 'booking.reschedule_rejected', 'booking_change_request', (string) $changeId, [], $ip);
        return ['id' => $changeId, 'status' => 'rejected'];
    }

    private function one(string $sql, array $params): ?array
    {
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch() ?: null;
    }
}
