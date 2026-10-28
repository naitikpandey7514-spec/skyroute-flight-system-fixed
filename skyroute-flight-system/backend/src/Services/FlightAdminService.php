<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use DateTimeZone;
use SkyRoute\Core\Config;
use SkyRoute\Services\Geo;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\BookingRepository;
use SkyRoute\Repositories\NotificationRepository;
use SkyRoute\Repositories\PaymentRepository;
use SkyRoute\Repositories\TripRepository;

/**
 * Flight scheduling and disruption management for staff.
 * Every change is validated on the server and written to the audit log.
 */
final class FlightAdminService
{
    public const STATUSES = ['scheduled', 'boarding', 'departed', 'in_flight', 'delayed', 'landed'];
    // Same per-km demo rates as the database seed, so admin-created flights are priced consistently.
    private const RATES = ['economy' => 3.8, 'premium_economy' => 6.5, 'business' => 11.0, 'first' => 16.0];

    private AuditLogger $audit;
    private NotificationRepository $notifications;

    public function __construct()
    {
        $this->audit = new AuditLogger();
        $this->notifications = new NotificationRepository();
    }

    public function list(array $f): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($f['date'] !== '') {
            $where[] = '(f.departure_at AT TIME ZONE o.time_zone)::date = CAST(:date AS date)';
            $params[':date'] = $f['date'];
        }
        if ($f['status'] !== '') {
            $where[] = 'f.status = :status';
            $params[':status'] = $f['status'];
        }
        if ($f['q'] !== '') {
            $where[] = '(f.flight_number ILIKE :q1 OR al.code ILIKE :q2 OR o.iata_code ILIKE :q3 OR d.iata_code ILIKE :q4)';
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            $params += [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like];
        }
        $stmt = Database::connection()->prepare($this->baseSql() . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY f.departure_at LIMIT 200');
        $stmt->execute($params);
        return array_map([self::class, 'row'], $stmt->fetchAll());
    }

    public function detail(int $id): array
    {
        $row = $this->find($id);
        $stmt = Database::connection()->prepare('
            SELECT ff.id, ff.cabin_class, ff.base_fare, ff.taxes_and_fees, ff.is_active, ff.seat_capacity,
                   fc.code AS fare_code, fc.name AS fare_name,
                   (SELECT COUNT(*) FROM flight_seats fs JOIN aircraft_seats s ON s.id = fs.aircraft_seat_id
                     WHERE fs.flight_id = ff.flight_id AND s.cabin_class = ff.cabin_class AND fs.status = \'booked\') AS booked
            FROM flight_fares ff JOIN fare_classes fc ON fc.id = ff.fare_class_id
            WHERE ff.flight_id = :f ORDER BY fc.id
        ');
        $stmt->execute([':f' => $id]);
        $history = Database::connection()->prepare('
            SELECT h.status, h.note, h.changed_at, u.full_name AS changed_by
            FROM flight_status_history h LEFT JOIN users u ON u.id = h.changed_by
            WHERE h.flight_id = :f ORDER BY h.changed_at DESC LIMIT 20
        ');
        $history->execute([':f' => $id]);

        return array_merge(self::row($row), [
            'cancel_reason' => $row['cancel_reason'],
            'fares' => array_map(fn (array $f) => [
                'cabin_class' => $f['cabin_class'],
                'fare_code' => $f['fare_code'],
                'name' => $f['fare_name'],
                'base_fare' => (float) $f['base_fare'],
                'taxes_and_fees' => (float) $f['taxes_and_fees'],
                'is_active' => \SkyRoute\Core\Database::toBool($f['is_active']),
                'seat_capacity' => (int) $f['seat_capacity'],
                'booked' => (int) $f['booked'],
            ], $stmt->fetchAll()),
            'history' => array_map(fn (array $h) => [
                'status' => $h['status'], 'note' => $h['note'], 'changed_at' => $h['changed_at'], 'changed_by' => $h['changed_by'],
            ], $history->fetchAll()),
        ]);
    }

    public function create(array $in, int $adminId, string $ip): array
    {
        $errors = [];
        $airline = strtoupper(trim((string) ($in['airline_code'] ?? '')));
        $number = strtoupper(trim((string) ($in['flight_number'] ?? '')));
        if (preg_match('/^[A-Z0-9]{2,3}$/', $airline) !== 1) {
            $errors['airline_code'] = 'Enter a 2 or 3 character airline code.';
        }
        if (preg_match('/^[0-9]{1,4}[A-Z]?$/', $number) !== 1) {
            $errors['flight_number'] = 'Use 1 to 4 digits, optionally followed by a letter.';
        }
        $origin = strtoupper(trim((string) ($in['origin'] ?? '')));
        $dest = strtoupper(trim((string) ($in['destination'] ?? '')));
        $aircraftId = ctype_digit((string) ($in['aircraft_id'] ?? '')) ? (int) $in['aircraft_id'] : 0;
        $stops = (string) ($in['stops'] ?? '0');
        if (preg_match('/^[0-2]$/', $stops) !== 1) {
            $errors['stops'] = 'Stops must be 0, 1, or 2.';
        }
        if ($aircraftId === 0) {
            $errors['aircraft_id'] = 'Choose an aircraft.';
        }
        if ($errors !== []) {
            HttpException::validation($errors);
        }

        [$depUtc, $arrUtc, $originRow, $destRow] = $this->times($origin, $dest, (string) ($in['departure_local'] ?? ''), (string) ($in['arrival_local'] ?? ''));
        $this->assertAircraftFree($aircraftId, $depUtc, $arrUtc, null);

        $airlineId = Database::connection()->prepare('SELECT id FROM airlines WHERE code = :c');
        $airlineId->execute([':c' => $airline]);
        $airlineRow = $airlineId->fetchColumn();
        if ($airlineRow === false) {
            HttpException::validation(['airline_code' => 'Unknown airline code. Add the airline first.']);
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            try {
                $stmt = $pdo->prepare('
                    INSERT INTO flights (airline_id, flight_number, origin_airport_id, destination_airport_id, aircraft_id,
                                         departure_at, arrival_at, stops, status, is_demo)
                    VALUES (:al, :num, :o, :d, :ac, :dep, :arr, :stops, \'scheduled\', TRUE)
                    RETURNING id
                ');
                $stmt->execute([
                    ':al' => $airlineRow, ':num' => $number, ':o' => $originRow['id'], ':d' => $destRow['id'],
                    ':ac' => $aircraftId, ':dep' => $depUtc->format('Y-m-d H:i:sP'), ':arr' => $arrUtc->format('Y-m-d H:i:sP'),
                    ':stops' => (int) $stops,
                ]);
            } catch (\PDOException $e) {
                if ($e->getCode() === '23505') {
                    throw new HttpException(409, 'duplicate_flight', 'A flight with this number already departs at this time.');
                }
                throw $e;
            }
            $flightId = (int) $stmt->fetchColumn();
            $this->generateInventory($flightId, $aircraftId, $this->distanceKm($originRow, $destRow));
            $this->recordHistory($flightId, 'scheduled', 'Flight created', $adminId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->audit->record($adminId, 'flight.created', 'flight', (string) $flightId, ['flight' => $airline . ' ' . $number], $ip);
        return $this->detail($flightId);
    }

    public function update(int $id, array $in, int $adminId, string $ip): array
    {
        $flight = $this->find($id);
        if ($flight['status'] === 'cancelled') {
            throw new HttpException(409, 'flight_cancelled', 'A cancelled flight cannot be edited.');
        }
        $before = self::row($flight);

        $errors = [];
        $origin = $flight['origin_iata'];
        $dest = $flight['dest_iata'];
        $depLocal = trim((string) ($in['departure_local'] ?? ''));
        $arrLocal = trim((string) ($in['arrival_local'] ?? ''));
        $timesChanged = $depLocal !== '' || $arrLocal !== '';
        if ($timesChanged) {
            $depLocal = $depLocal !== '' ? $depLocal : (new DateTimeImmutable($flight['departure_at']))
                ->setTimezone(new DateTimeZone($flight['origin_tz']))->format('Y-m-d\TH:i');
            $arrLocal = $arrLocal !== '' ? $arrLocal : (new DateTimeImmutable($flight['arrival_at']))
                ->setTimezone(new DateTimeZone($flight['dest_tz']))->format('Y-m-d\TH:i');
            [$depUtc, $arrUtc] = $this->times($origin, $dest, $depLocal, $arrLocal);
        } else {
            $depUtc = new DateTimeImmutable($flight['departure_at']);
            $arrUtc = new DateTimeImmutable($flight['arrival_at']);
        }

        $aircraftId = array_key_exists('aircraft_id', $in) ? (int) $in['aircraft_id'] : (int) $flight['aircraft_id'];
        $aircraftChanged = $aircraftId !== (int) $flight['aircraft_id'];
        $stops = array_key_exists('stops', $in) ? (string) $in['stops'] : (string) $flight['stops'];
        if (preg_match('/^[0-2]$/', $stops) !== 1) {
            $errors['stops'] = 'Stops must be 0, 1, or 2.';
        }
        if ($errors !== []) {
            HttpException::validation($errors);
        }

        $this->assertAircraftFree($aircraftId, $depUtc, $arrUtc, $id);
        $bookings = $this->activeBookingUsers($id);
        if ($aircraftChanged && $bookings['count'] > 0) {
            throw new HttpException(409, 'has_bookings', 'The aircraft cannot be changed while the flight has active bookings.');
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('
                UPDATE flights SET departure_at = :dep, arrival_at = :arr, aircraft_id = :ac, stops = :stops, updated_at = now()
                WHERE id = :id
            ')->execute([
                ':dep' => $depUtc->format('Y-m-d H:i:sP'), ':arr' => $arrUtc->format('Y-m-d H:i:sP'),
                ':ac' => $aircraftId, ':stops' => (int) $stops, ':id' => $id,
            ]);
            if ($aircraftChanged) {
                $pdo->prepare('DELETE FROM flight_seats WHERE flight_id = :f')->execute([':f' => $id]);
                $pdo->prepare('DELETE FROM flight_fares WHERE flight_id = :f')->execute([':f' => $id]);
                $origin = $this->airportRow($flight['origin_iata']);
                $dest = $this->airportRow($flight['dest_iata']);
                $this->generateInventory($id, $aircraftId, $this->distanceKm($origin, $dest));
            }
            if ($timesChanged) {
                $this->recordHistory($id, $flight['status'], 'Schedule changed', $adminId);
                foreach ($bookings['users'] as $userId) {
                    $this->notifications->insert($userId, 'schedule_changed',
                        'Schedule change for ' . $flight['flight_number'],
                        'The departure or arrival time of your flight has changed. Check your booking for the new times.', null);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->audit->record($adminId, 'flight.updated', 'flight', (string) $id, [
            'before' => ['departure_at' => $before['departure_local'], 'aircraft_changed' => false],
            'aircraft_changed' => $aircraftChanged,
            'times_changed' => $timesChanged,
        ], $ip);
        return $this->detail($id);
    }

    public function setStatus(int $id, string $status, ?int $delay, string $note, int $adminId, string $ip): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            HttpException::validation(['status' => 'Choose a valid status.']);
        }
        $flight = $this->find($id);
        if ($flight['status'] === 'cancelled') {
            throw new HttpException(409, 'flight_cancelled', 'Use the cancel action for cancelled flights.');
        }

        $pdo = Database::connection();
        $pdo->prepare('UPDATE flights SET status = :s, delay_minutes = :d, updated_at = now() WHERE id = :id')
            ->execute([':s' => $status, ':d' => max(0, (int) ($delay ?? $flight['delay_minutes'])), ':id' => $id]);
        $this->recordHistory($id, $status, $note !== '' ? $note : null, $adminId);

        if ($status === 'delayed') {
            foreach ($this->activeBookingUsers($id)['users'] as $userId) {
                $this->notifications->insert($userId, 'flight_delayed',
                    'Delay on flight ' . $flight['flight_number'],
                    "Your flight is delayed by about {$delay} minutes. Check My Trips for the latest status.", null);
            }
        }
        $this->audit->record($adminId, 'flight.status_changed', 'flight', (string) $id, ['status' => $status, 'from' => $flight['status']], $ip);
        return $this->detail($id);
    }

    /**
     * Cancels a flight and every booking that uses it. Confirmed bookings receive a full refund (demo) because the
     * airline, not the passenger, cancelled. Round trips are cancelled as a whole.
     */
    public function cancel(int $id, string $reason, int $adminId, string $ip): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $flight = $this->find($id, true);
            if ($flight['status'] === 'cancelled') {
                throw new HttpException(409, 'already_cancelled', 'This flight is already cancelled.');
            }
            $pdo->prepare("UPDATE flights SET status = 'cancelled', cancelled_at = now(), cancel_reason = :r, updated_at = now() WHERE id = :id")
                ->execute([':r' => $reason, ':id' => $id]);
            $this->recordHistory($id, 'cancelled', $reason, $adminId);

            $bookingsStmt = $pdo->prepare("
                SELECT DISTINCT b.id, b.user_id, b.status, b.total_amount, b.booking_reference
                FROM bookings b JOIN booking_flights bf ON bf.booking_id = b.id
                WHERE bf.flight_id = :f AND b.status IN ('PENDING_PAYMENT', 'CONFIRMED')
            ");
            $bookingsStmt->execute([':f' => $id]);
            $bookings = new BookingRepository();
            $trips = new TripRepository();
            $payments = new PaymentRepository();
            $refunds = 0;

            foreach ($bookingsStmt->fetchAll() as $b) {
                $bid = (int) $b['id'];
                $title = 'Booking ' . $b['booking_reference'] . ' cancelled by SkyRoute';
                if ($b['status'] === 'CONFIRMED') {
                    $seatStmt = $pdo->prepare('SELECT COALESCE(SUM(surcharge), 0) FROM booking_seats WHERE booking_id = :b AND is_active');
                    $seatStmt->execute([':b' => $bid]);
                    $seats = (float) $seatStmt->fetchColumn();
                    $total = (float) $b['total_amount'];
                    $cancellationId = $trips->insertCancellation([
                        'booking_id' => $bid, 'user_id' => (int) $b['user_id'], 'reason' => mb_substr($reason, 0, 200),
                        'fare_total' => $total - $seats, 'fee_amount' => 0, 'seat_charges_refund' => $seats,
                        'refund_amount' => $total, 'policy_rule' => 'Airline-initiated cancellation: full refund (demo)',
                    ]);
                    $bookings->releaseBooking($bid, 'CANCELLED', 'Flight cancelled by SkyRoute');
                    $payment = $payments->successfulForBooking($bid);
                    if ($total > 0 && $payment !== null) {
                        $refunds++;
                        $trips->insertRefund([
                            'reference' => 'RFN' . strtoupper(bin2hex(random_bytes(5))), 'booking_id' => $bid,
                            'payment_id' => (int) $payment['id'], 'cancellation_id' => $cancellationId, 'amount' => $total,
                            'complete_after' => (new DateTimeImmutable('+' . (int) Config::get('cancellation.refund_delay_seconds', 60) . ' seconds'))->format('Y-m-d H:i:sP'),
                        ]);
                    }
                    $this->notifications->insert((int) $b['user_id'], 'booking_cancelled', $title,
                        'The airline cancelled this flight. A full refund of INR ' . number_format($total, 2, '.', ',') . ' is processing (demo).', $bid);
                } else {
                    $bookings->releaseBooking($bid, 'CANCELLED', 'Flight cancelled by SkyRoute');
                    $this->notifications->insert((int) $b['user_id'], 'booking_cancelled', $title,
                        'The flight was cancelled before payment. Your held seats have been released.', $bid);
                }
            }

            $pdo->prepare("UPDATE flight_seats SET status = 'available', held_until = NULL, booking_id = NULL
                           WHERE flight_id = :f AND status IN ('held', 'booked')")->execute([':f' => $id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->audit->record($adminId, 'flight.cancelled', 'flight', (string) $id, ['reason' => $reason, 'refunds_started' => $refunds], $ip);
        return $this->detail($id);
    }

    /** Changes one fare. Existing bookings keep their own snapshot, so only new bookings use the new value. */
    public function updateFare(int $flightId, string $cabin, array $in, int $adminId, string $ip): array
    {
        $errors = [];
        $base = $in['base_fare'] ?? null;
        $taxes = $in['taxes_and_fees'] ?? null;
        if (!is_numeric($base) || (float) $base <= 0 || (float) $base > 10000000) {
            $errors['base_fare'] = 'Enter a base fare above zero.';
        }
        if (!is_numeric($taxes) || (float) $taxes < 0 || (float) $taxes > 10000000) {
            $errors['taxes_and_fees'] = 'Enter taxes of zero or more.';
        }
        if ($errors !== []) {
            HttpException::validation($errors);
        }
        $stmt = Database::connection()->prepare('SELECT * FROM flight_fares WHERE flight_id = :f AND cabin_class = :c FOR UPDATE');
        $stmt->execute([':f' => $flightId, ':c' => $cabin]);
        $old = $stmt->fetch();
        if ($old === false) {
            throw new HttpException(404, 'not_found', 'This cabin is not offered on this flight.');
        }
        $isActive = array_key_exists('is_active', $in) ? (bool) $in['is_active'] : \SkyRoute\Core\Database::toBool($old['is_active']);
        Database::connection()->prepare('
            UPDATE flight_fares SET base_fare = :b, taxes_and_fees = :t, is_active = :a, updated_at = now()
            WHERE flight_id = :f AND cabin_class = :c
        ')->execute([':b' => round((float) $base, 2), ':t' => round((float) $taxes, 2),
            ':a' => $isActive ? 'true' : 'false', ':f' => $flightId, ':c' => $cabin]);

        $this->audit->record($adminId, 'fare.updated', 'flight_fare', $flightId . ':' . $cabin, [
            'old' => ['base_fare' => (float) $old['base_fare'], 'taxes_and_fees' => (float) $old['taxes_and_fees']],
            'new' => ['base_fare' => round((float) $base, 2), 'taxes_and_fees' => round((float) $taxes, 2)],
        ], $ip);
        return $this->detail($flightId);
    }

    public static function row(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'flight_number' => $r['airline_code'] . ' ' . $r['flight_number'],
            'airline_code' => $r['airline_code'],
            'origin' => $r['origin'],
            'destination' => $r['destination'],
            'departure_local' => (new DateTimeImmutable($r['departure_at']))->setTimezone(new DateTimeZone($r['origin_tz']))->format('Y-m-d\TH:i'),
            'arrival_local' => (new DateTimeImmutable($r['arrival_at']))->setTimezone(new DateTimeZone($r['dest_tz']))->format('Y-m-d\TH:i'),
            'departure_utc' => (new DateTimeImmutable($r['departure_at']))->format(DATE_ATOM),
            'status' => $r['status'],
            'stops' => (int) $r['stops'],
            'delay_minutes' => (int) $r['delay_minutes'],
            'aircraft' => $r['registration'] ?? null,
            'aircraft_model' => $r['model'] ?? null,
            'aircraft_id' => isset($r['aircraft_id']) ? (int) $r['aircraft_id'] : null,
            'seats_total' => (int) ($r['seats_total'] ?? 0),
            'seats_booked' => (int) ($r['seats_booked'] ?? 0),
        ];
    }

    private function baseSql(): string
    {
        return "SELECT f.id, f.flight_number, f.departure_at, f.arrival_at, f.status, f.stops, f.delay_minutes,
                       f.aircraft_id, f.cancel_reason,
                       al.code AS airline_code, o.iata_code AS origin, o.time_zone AS origin_tz,
                       d.iata_code AS destination, d.time_zone AS dest_tz,
                       ac.registration, ac.model,
                       (SELECT COUNT(*) FROM flight_seats fs WHERE fs.flight_id = f.id) AS seats_total,
                       (SELECT COUNT(*) FROM flight_seats fs WHERE fs.flight_id = f.id AND fs.status = 'booked') AS seats_booked
                FROM flights f
                JOIN airlines al ON al.id = f.airline_id
                JOIN airports o ON o.id = f.origin_airport_id
                JOIN airports d ON d.id = f.destination_airport_id
                LEFT JOIN aircraft ac ON ac.id = f.aircraft_id";
    }

    private function find(int $id, bool $lock = false): array
    {
        $stmt = Database::connection()->prepare(
            $this->baseSql() . ' WHERE f.id = :id' . ($lock ? ' FOR UPDATE OF f' : '')
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'not_found', 'Flight not found.');
        }
        // Extra fields used by update and cancel logic.
        $codes = Database::connection()->prepare('SELECT o.iata_code AS origin_iata, d.iata_code AS dest_iata, f.flight_number,
                                                         o.time_zone AS o_tz
                                                  FROM flights f JOIN airports o ON o.id = f.origin_airport_id
                                                  JOIN airports d ON d.id = f.destination_airport_id WHERE f.id = :id');
        $codes->execute([':id' => $id]);
        $extra = $codes->fetch();
        $row['origin_iata'] = $extra['origin_iata'];
        $row['dest_iata'] = $extra['dest_iata'];
        $row['flight_number'] = $extra['flight_number'];
        $row['origin_tz'] = $row['origin_tz'] ?? $row['origin'] ?? null;
        return $row;
    }

    private function times(string $origin, string $dest, string $depLocal, string $arrLocal): array
    {
        $originRow = $this->airportRow($origin);
        $destRow = $this->airportRow($dest);
        if ($originRow === null || $destRow === null) {
            HttpException::validation(['origin' => 'Choose active origin and destination airports.']);
        }
        if ($originRow['iata'] === $destRow['iata']) {
            HttpException::validation(['destination' => 'Destination must differ from origin.']);
        }
        $dep = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $depLocal, new DateTimeZone($originRow['time_zone']));
        $arr = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $arrLocal, new DateTimeZone($destRow['time_zone']));
        $errors = [];
        if ($dep === false) {
            $errors['departure_local'] = 'Enter the departure as YYYY-MM-DDTHH:MM in origin local time.';
        }
        if ($arr === false) {
            $errors['arrival_local'] = 'Enter the arrival as YYYY-MM-DDTHH:MM in destination local time.';
        }
        if ($errors !== []) {
            HttpException::validation($errors);
        }
        $depUtc = $dep->setTimezone(new DateTimeZone('UTC'));
        $arrUtc = $arr->setTimezone(new DateTimeZone('UTC'));
        $minutes = intdiv($arrUtc->getTimestamp() - $depUtc->getTimestamp(), 60);
        if ($depUtc <= new DateTimeImmutable('now')) {
            HttpException::validation(['departure_local' => 'Departure must be in the future.']);
        }
        if ($minutes <= 0 || $minutes > 24 * 60) {
            HttpException::validation(['arrival_local' => 'Arrival must be after departure, and within 24 hours.']);
        }
        return [$depUtc, $arrUtc, $originRow, $destRow];
    }

    private function airportRow(string $iata): ?array
    {
        $stmt = Database::connection()->prepare('SELECT id, iata_code AS iata, time_zone, latitude, longitude FROM airports WHERE iata_code = :c AND is_active');
        $stmt->execute([':c' => strtoupper($iata)]);
        return $stmt->fetch() ?: null;
    }

    private function distanceKm(array $a, array $b): float
    {
        return Geo::distanceKm((float) $a['latitude'], (float) $a['longitude'], (float) $b['latitude'], (float) $b['longitude']);
    }

    /** Stops a flight from using an aircraft in maintenance, retired, or already on an overlapping flight. */
    private function assertAircraftFree(int $aircraftId, DateTimeImmutable $dep, DateTimeImmutable $arr, ?int $exceptFlight): void
    {
        $pdo = Database::connection();
        $ac = $pdo->prepare('SELECT registration, status FROM aircraft WHERE id = :id');
        $ac->execute([':id' => $aircraftId]);
        $aircraft = $ac->fetch();
        if ($aircraft === false) {
            HttpException::validation(['aircraft_id' => 'Choose an aircraft.']);
        }
        if ($aircraft['status'] !== 'active') {
            throw new HttpException(409, 'aircraft_unavailable', "Aircraft {$aircraft['registration']} is {$aircraft['status']}.");
        }
        $depS = $dep->format('Y-m-d H:i:sP');
        $arrS = $arr->format('Y-m-d H:i:sP');

        $maint = $pdo->prepare('SELECT notes FROM aircraft_maintenance WHERE aircraft_id = :a AND (from_at, to_at) OVERLAPS (CAST(:d AS timestamptz), CAST(:r AS timestamptz)) LIMIT 1');
        $maint->execute([':a' => $aircraftId, ':d' => $depS, ':r' => $arrS]);
        if ($maint->fetch() !== false) {
            throw new HttpException(409, 'maintenance_conflict', "Aircraft {$aircraft['registration']} is in a maintenance window at this time.");
        }

        $clash = $pdo->prepare("
            SELECT al.code || ' ' || f.flight_number AS num FROM flights f JOIN airlines al ON al.id = f.airline_id
            WHERE f.aircraft_id = :a AND f.status <> 'cancelled' AND (CAST(:x1 AS int) IS NULL OR f.id <> CAST(:x2 AS int))
              AND (f.departure_at, f.arrival_at) OVERLAPS (CAST(:d AS timestamptz), CAST(:r AS timestamptz))
            LIMIT 1
        ");
        $clash->execute([':a' => $aircraftId, ':x1' => $exceptFlight, ':x2' => $exceptFlight, ':d' => $depS, ':r' => $arrS]);
        $other = $clash->fetchColumn();
        if ($other !== false) {
            throw new HttpException(409, 'aircraft_conflict', "Aircraft {$aircraft['registration']} is already scheduled on {$other} at this time.");
        }
    }

    /** Creates fares for each cabin on the aircraft and one inventory row per seat. */
    private function generateInventory(int $flightId, int $aircraftId, float $km): void
    {
        $pdo = Database::connection();
        $cabins = $pdo->prepare('
            SELECT c.cabin_class, fc.id AS fare_class_id,
                   (SELECT COUNT(*) FROM aircraft_seats s WHERE s.aircraft_id = c.aircraft_id AND s.cabin_class = c.cabin_class) AS capacity
            FROM aircraft_cabins c JOIN fare_classes fc ON fc.cabin_class = c.cabin_class
            WHERE c.aircraft_id = :a
        ');
        $cabins->execute([':a' => $aircraftId]);
        $insert = $pdo->prepare('
            INSERT INTO flight_fares (flight_id, cabin_class, fare_class_id, base_fare, taxes_and_fees, currency, seat_capacity)
            VALUES (:f, :c, :fc, :base, :tax, \'INR\', :cap)
        ');
        foreach ($cabins->fetchAll() as $c) {
            $base = round($km * self::RATES[$c['cabin_class']] + 1200, 2);
            $insert->execute([
                ':f' => $flightId, ':c' => $c['cabin_class'], ':fc' => $c['fare_class_id'],
                ':base' => $base, ':tax' => round($base * 0.05 + 550, 2), ':cap' => $c['capacity'],
            ]);
        }
        $pdo->prepare("INSERT INTO flight_seats (flight_id, aircraft_seat_id, status)
                       SELECT :f, s.id, 'available' FROM aircraft_seats s WHERE s.aircraft_id = :a")
            ->execute([':f' => $flightId, ':a' => $aircraftId]);
    }

    private function activeBookingUsers(int $flightId): array
    {
        $stmt = Database::connection()->prepare("
            SELECT DISTINCT b.user_id FROM booking_flights bf JOIN bookings b ON b.id = bf.booking_id
            WHERE bf.flight_id = :f AND b.status IN ('PENDING_PAYMENT', 'CONFIRMED')
        ");
        $stmt->execute([':f' => $flightId]);
        $users = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        return ['users' => $users, 'count' => count($users)];
    }

    private function recordHistory(int $flightId, string $status, ?string $note, int $adminId): void
    {
        Database::connection()->prepare('INSERT INTO flight_status_history (flight_id, status, note, changed_by) VALUES (:f, :s, :n, :u)')
            ->execute([':f' => $flightId, ':s' => $status, ':n' => $note, ':u' => $adminId]);
    }
}
