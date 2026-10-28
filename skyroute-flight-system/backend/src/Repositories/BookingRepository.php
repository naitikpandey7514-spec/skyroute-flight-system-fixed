<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use DateTimeImmutable;
use PDO;
use SkyRoute\Core\Database;

final class BookingRepository
{
    private function pdo(): PDO
    {
        return Database::connection();
    }

    /** Flight plus the fare for one cabin. Returns null if the flight or cabin does not exist. */
    public function flightForBooking(int $flightId, string $cabin): ?array
    {
        $stmt = $this->pdo()->prepare('
            SELECT f.id, f.flight_number, f.departure_at, f.arrival_at, f.status, f.aircraft_id,
                   al.code AS airline_code, al.name AS airline_name,
                   o.id AS origin_id, o.iata_code AS origin_code, o.city AS origin_city,
                   o.country AS origin_country, o.time_zone AS origin_tz,
                   d.iata_code AS dest_code, d.city AS dest_city,
                   d.country AS dest_country, d.time_zone AS dest_tz,
                   ff.base_fare, ff.taxes_and_fees, ff.currency,
                   fc.code AS fare_code, fc.baggage_kg, fc.cabin_bag_kg
            FROM flights f
            JOIN airlines al ON al.id = f.airline_id
            JOIN airports o ON o.id = f.origin_airport_id
            JOIN airports d ON d.id = f.destination_airport_id
            JOIN flight_fares ff ON ff.flight_id = f.id AND ff.cabin_class = :cabin AND ff.is_active
            JOIN fare_classes fc ON fc.id = ff.fare_class_id
            WHERE f.id = :id
        ');
        $stmt->bindValue(':id', $flightId, PDO::PARAM_INT);
        $stmt->bindValue(':cabin', $cabin);
        $stmt->execute();
        return $stmt->fetch() ?: null;
    }

    /**
     * Seats for a flight by seat number. When $lock is true the seat rows are locked until the transaction ends,
     * in a stable order (flight_seats.id) to avoid deadlocks between concurrent bookings.
     */
    public function seatsForFlight(int $flightId, array $seatNumbers, bool $lock): array
    {
        if ($seatNumbers === []) {
            return [];
        }
        $placeholders = [];
        $params = [':flight' => $flightId];
        foreach (array_values($seatNumbers) as $i => $number) {
            $placeholders[] = ":n{$i}";
            $params[":n{$i}"] = $number;
        }
        $sql = '
            SELECT fs.id AS flight_seat_id, fs.status, fs.held_until,
                   s.id AS aircraft_seat_id, s.seat_number, s.cabin_class, s.seat_surcharge
            FROM flight_seats fs
            JOIN aircraft_seats s ON s.id = fs.aircraft_seat_id
            JOIN flights f ON f.id = fs.flight_id AND f.aircraft_id = s.aircraft_id
            WHERE fs.flight_id = :flight AND s.seat_number IN (' . implode(',', $placeholders) . ')
            ORDER BY fs.id
        ' . ($lock ? ' FOR UPDATE OF fs' : '');
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** True when the same passenger (name and date of birth) already holds a live booking on this flight. */
    public function duplicateExists(int $userId, int $flightId, string $fullName, string $dob): bool
    {
        $stmt = $this->pdo()->prepare('
            SELECT 1
            FROM booking_passengers bp
            JOIN bookings b ON b.id = bp.booking_id
            JOIN booking_flights bf ON bf.booking_id = b.id AND bf.flight_id = :flight
            WHERE b.user_id = :user
              AND b.status IN (\'PENDING_PAYMENT\', \'CONFIRMED\')
              AND LOWER(bp.full_name) = LOWER(:name)
              AND bp.date_of_birth = CAST(:dob AS date)
            LIMIT 1
        ');
        $stmt->execute([':flight' => $flightId, ':user' => $userId, ':name' => $fullName, ':dob' => $dob]);
        return $stmt->fetchColumn() !== false;
    }

    public function findByIdempotency(int $userId, string $key): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT id, request_hash FROM bookings WHERE user_id = :user AND idempotency_key = :key');
        $stmt->execute([':user' => $userId, ':key' => $key]);
        return $stmt->fetch() ?: null;
    }

    public function referenceExists(string $reference): bool
    {
        $stmt = $this->pdo()->prepare('SELECT 1 FROM bookings WHERE booking_reference = :ref');
        $stmt->execute([':ref' => $reference]);
        return $stmt->fetchColumn() !== false;
    }

    public function insertBooking(array $b): int
    {
        $stmt = $this->pdo()->prepare('
            INSERT INTO bookings (booking_reference, user_id, status, trip_type, contact_email, contact_mobile,
                                  adults, children, infants, total_amount, currency, expires_at,
                                  idempotency_key, request_hash)
            VALUES (:ref, :user, \'PENDING_PAYMENT\', :trip, :email, :mobile, :adults, :children, :infants,
                    :total, :currency, :expires, :key, :hash)
            RETURNING id
        ');
        $stmt->execute([
            ':ref' => $b['reference'], ':user' => $b['user_id'], ':trip' => $b['trip_type'],
            ':email' => $b['email'], ':mobile' => $b['mobile'], ':adults' => $b['adults'],
            ':children' => $b['children'], ':infants' => $b['infants'], ':total' => $b['total'],
            ':currency' => 'INR', ':expires' => $b['expires_at'], ':key' => $b['key'], ':hash' => $b['hash'],
        ]);
        return (int) $stmt->fetchColumn();
    }

    public function insertBookingFlight(int $bookingId, array $f): void
    {
        $stmt = $this->pdo()->prepare('
            INSERT INTO booking_flights (booking_id, flight_id, leg, cabin_class, fare_code, base_per_adult,
                                         taxes_per_adult, seat_charges_total, leg_total,
                                         baggage_check_in_kg, baggage_cabin_kg)
            VALUES (:booking, :flight, :leg, :cabin, :fare, :base, :tax, :seats, :total, :checkin, :cabinbag)
        ');
        $stmt->execute([
            ':booking' => $bookingId, ':flight' => $f['flight_id'], ':leg' => $f['leg'], ':cabin' => $f['cabin'],
            ':fare' => $f['fare_code'], ':base' => $f['base'], ':tax' => $f['taxes'], ':seats' => $f['seat_charges'],
            ':total' => $f['total'], ':checkin' => $f['check_in_kg'], ':cabinbag' => $f['cabin_kg'],
        ]);
    }

    public function insertPassenger(int $bookingId, array $p): int
    {
        $stmt = $this->pdo()->prepare('
            INSERT INTO booking_passengers (booking_id, sequence, passenger_type, full_name, date_of_birth, gender,
                                            nationality, passport_last4, passport_expiry)
            VALUES (:booking, :seq, :type, :name, :dob, :gender, :nationality, :last4, :expiry)
            RETURNING id
        ');
        $stmt->execute([
            ':booking' => $bookingId, ':seq' => $p['sequence'], ':type' => $p['type'], ':name' => $p['full_name'],
            ':dob' => $p['date_of_birth'], ':gender' => $p['gender'], ':nationality' => $p['nationality'],
            ':last4' => $p['passport_last4'], ':expiry' => $p['passport_expiry'],
        ]);
        return (int) $stmt->fetchColumn();
    }

    public function insertBookingSeat(int $bookingId, int $passengerId, array $s): void
    {
        $stmt = $this->pdo()->prepare('
            INSERT INTO booking_seats (booking_id, booking_passenger_id, flight_id, flight_seat_id, seat_number,
                                       cabin_class, surcharge, is_active)
            VALUES (:booking, :passenger, :flight, :fseat, :seat, :cabin, :surcharge, TRUE)
        ');
        $stmt->execute([
            ':booking' => $bookingId, ':passenger' => $passengerId, ':flight' => $s['flight_id'],
            ':fseat' => $s['flight_seat_id'], ':seat' => $s['seat_number'], ':cabin' => $s['cabin'],
            ':surcharge' => $s['surcharge'],
        ]);
    }

    /** Marks seats as held by a booking. The CHECK constraints on flight_seats keep status, hold expiry, and owner consistent. */
    public function holdSeats(int $bookingId, array $flightSeatIds, DateTimeImmutable $until): void
    {
        if ($flightSeatIds === []) {
            return;
        }
        $placeholders = [];
        $params = [':booking' => $bookingId, ':until' => $until->format('Y-m-d H:i:sP')];
        foreach (array_values($flightSeatIds) as $i => $id) {
            $placeholders[] = ":s{$i}";
            $params[":s{$i}"] = $id;
        }
        $stmt = $this->pdo()->prepare('
            UPDATE flight_seats SET status = \'held\', held_until = :until, booking_id = :booking
            WHERE id IN (' . implode(',', $placeholders) . ')
        ');
        $stmt->execute($params);
    }

    public function updateTotal(int $bookingId, float $total): void
    {
        $stmt = $this->pdo()->prepare('UPDATE bookings SET total_amount = :total WHERE id = :id');
        $stmt->execute([':total' => $total, ':id' => $bookingId]);
    }

    public function findOwned(int $userId, int $bookingId, bool $lock = false): ?array
    {
        $stmt = $this->pdo()->prepare(
            'SELECT * FROM bookings WHERE id = :id AND user_id = :user' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':id' => $bookingId, ':user' => $userId]);
        return $stmt->fetch() ?: null;
    }

    public function listForUser(int $userId, int $limit = 50): array
    {
        $stmt = $this->pdo()->prepare('SELECT id FROM bookings WHERE user_id = :user ORDER BY created_at DESC LIMIT :lim');
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function legs(int $bookingId): array
    {
        $stmt = $this->pdo()->prepare('
            SELECT bf.leg, bf.cabin_class, bf.fare_code, bf.base_per_adult, bf.taxes_per_adult,
                   bf.cancellation_fee_percent, bf.reschedule_allowed, bf.reschedule_fee_percent,
                   bf.seat_charges_total, bf.leg_total, bf.baggage_check_in_kg, bf.baggage_cabin_kg,
                   f.id AS flight_id, f.flight_number, f.departure_at, f.arrival_at,
                   al.code AS airline_code, al.name AS airline_name,
                   o.iata_code AS origin_code, o.city AS origin_city, o.time_zone AS origin_tz,
                   d.iata_code AS dest_code, d.city AS dest_city, d.time_zone AS dest_tz
            FROM booking_flights bf
            JOIN flights f ON f.id = bf.flight_id
            JOIN airlines al ON al.id = f.airline_id
            JOIN airports o ON o.id = f.origin_airport_id
            JOIN airports d ON d.id = f.destination_airport_id
            WHERE bf.booking_id = :booking
            ORDER BY CASE bf.leg WHEN \'outbound\' THEN 1 ELSE 2 END
        ');
        $stmt->execute([':booking' => $bookingId]);
        return $stmt->fetchAll();
    }

    public function passengers(int $bookingId): array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM booking_passengers WHERE booking_id = :booking ORDER BY sequence');
        $stmt->execute([':booking' => $bookingId]);
        return $stmt->fetchAll();
    }

    public function activeSeats(int $bookingId): array
    {
        $stmt = $this->pdo()->prepare('
            SELECT bs.booking_passenger_id, bs.flight_id, bs.seat_number, bs.cabin_class, bs.surcharge,
                   bf.leg
            FROM booking_seats bs
            JOIN booking_flights bf ON bf.booking_id = bs.booking_id AND bf.flight_id = bs.flight_id
            WHERE bs.booking_id = :booking AND bs.is_active
            ORDER BY bs.booking_passenger_id, bf.leg
        ');
        $stmt->execute([':booking' => $bookingId]);
        return $stmt->fetchAll();
    }

    /** Releases a booking's seats and marks the booking. Runs inside the caller's transaction. */
    public function releaseBooking(int $bookingId, string $status, string $reason): void
    {
        $pdo = $this->pdo();
        $stmt = $pdo->prepare('
            UPDATE bookings SET status = :status, cancelled_at = now(), cancellation_reason = :reason, updated_at = now()
            WHERE id = :id
        ');
        $stmt->execute([':status' => $status, ':reason' => $reason, ':id' => $bookingId]);

        $pdo->prepare('UPDATE booking_seats SET is_active = FALSE WHERE booking_id = :id AND is_active')
            ->execute([':id' => $bookingId]);
        $pdo->prepare("UPDATE flight_seats SET status = 'available', held_until = NULL, booking_id = NULL WHERE booking_id = :id")
            ->execute([':id' => $bookingId]);
    }

    /** Booking by public reference, for verification. Returns only non-sensitive columns. */
    public function findByReference(string $reference): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT id, booking_reference, status, trip_type FROM bookings WHERE booking_reference = :ref');
        $stmt->execute([':ref' => $reference]);
        return $stmt->fetch() ?: null;
    }

    /** Moves a payable booking to CONFIRMED. The caller must hold the booking lock. */
    public function markConfirmed(int $bookingId): void
    {
        $this->pdo()->prepare("UPDATE bookings SET status = 'CONFIRMED', confirmed_at = now(), updated_at = now() WHERE id = :id")
            ->execute([':id' => $bookingId]);
    }

    /** Converts held seats to booked when payment succeeds. Released or expired seats are not touched. */
    public function bookHeldSeats(int $bookingId): void
    {
        $this->pdo()->prepare("UPDATE flight_seats SET status = 'booked', held_until = NULL WHERE booking_id = :id AND status = 'held'")
            ->execute([':id' => $bookingId]);
    }

    public function passengerIds(int $bookingId): array
    {
        $stmt = $this->pdo()->prepare('SELECT id FROM booking_passengers WHERE booking_id = :id ORDER BY sequence');
        $stmt->execute([':id' => $bookingId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The user's bookings with optional filters. Returns booking ids, newest first.
     * status: any or one booking status. period: all, upcoming, or past (by first departure). q: reference or passenger name.
     */
    public function searchForUser(int $userId, string $status, string $period, string $q, int $limit = 50): array
    {
        $departure = "(SELECT MIN(f.departure_at) FROM booking_flights bf JOIN flights f ON f.id = bf.flight_id
                       WHERE bf.booking_id = b.id AND bf.leg = 'outbound')";
        $where = ['b.user_id = :user'];
        $params = [':user' => $userId];
        if ($status !== 'any') {
            $where[] = 'b.status = :status';
            $params[':status'] = $status;
        }
        if ($period === 'upcoming') {
            $where[] = "{$departure} >= now()";
        } elseif ($period === 'past') {
            $where[] = "{$departure} < now()";
        }
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(b.booking_reference ILIKE :q1 OR EXISTS (SELECT 1 FROM booking_passengers bp
                        WHERE bp.booking_id = b.id AND bp.full_name ILIKE :q2))';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
        }
        $stmt = $this->pdo()->prepare('SELECT b.id FROM bookings b WHERE ' . implode(' AND ', $where)
            . ' ORDER BY b.created_at DESC, b.id DESC LIMIT :lim');
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
