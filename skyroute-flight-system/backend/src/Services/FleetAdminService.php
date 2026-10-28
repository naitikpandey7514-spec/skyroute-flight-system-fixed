<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use DateTimeZone;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;

/** Aircraft, maintenance windows, airports, and fare rules. */
final class FleetAdminService
{
    private AuditLogger $audit;

    public function __construct()
    {
        $this->audit = new AuditLogger();
    }

    public function aircraftList(): array
    {
        $rows = Database::connection()->query('
            SELECT a.id, a.registration, a.manufacturer, a.model, a.total_seats, a.status,
                   a.last_maintenance_on, a.next_maintenance_due,
                   (SELECT COUNT(*) FROM flights f WHERE f.aircraft_id = a.id AND f.status <> \'cancelled\'
                      AND f.departure_at > now()) AS upcoming_flights
            FROM aircraft a ORDER BY a.registration
        ')->fetchAll();
        return array_map(fn (array $r) => [
            'id' => (int) $r['id'],
            'registration' => $r['registration'],
            'manufacturer' => $r['manufacturer'],
            'model' => $r['model'],
            'total_seats' => (int) $r['total_seats'],
            'status' => $r['status'],
            'last_maintenance_on' => $r['last_maintenance_on'],
            'next_maintenance_due' => $r['next_maintenance_due'],
            'upcoming_flights' => (int) $r['upcoming_flights'],
        ], $rows);
    }

    /**
     * Creates an aircraft with its cabin layouts and seat map. Each cabin is
     * [cabin_class, first_row, last_row, seat_layout, exit_rows[]].
     */
    public function aircraftCreate(array $in, int $adminId, string $ip): array
    {
        $errors = [];
        $reg = strtoupper(trim((string) ($in['registration'] ?? '')));
        if (preg_match('/^[A-Z0-9-]{4,12}$/', $reg) !== 1) {
            $errors['registration'] = 'Use 4 to 12 letters, digits, or hyphens.';
        }
        $manufacturer = trim((string) ($in['manufacturer'] ?? ''));
        $model = trim((string) ($in['model'] ?? ''));
        if ($manufacturer === '' || $model === '') {
            $errors['model'] = 'Manufacturer and model are required.';
        }
        $cabins = is_array($in['cabins'] ?? null) ? $in['cabins'] : [];
        if ($cabins === []) {
            $errors['cabins'] = 'Add at least one cabin.';
        }
        $clean = [];
        foreach ($cabins as $i => $c) {
            $c = is_array($c) ? $c : [];
            $class = (string) ($c['cabin_class'] ?? '');
            $first = (int) ($c['first_row'] ?? 0);
            $last = (int) ($c['last_row'] ?? 0);
            $layout = strtoupper(trim((string) ($c['seat_layout'] ?? '')));
            if (!in_array($class, ['economy', 'premium_economy', 'business', 'first'], true)) {
                $errors["cabins.$i.cabin_class"] = 'Choose a cabin class.';
            }
            if ($first < 1 || $last < $first || $last > 99) {
                $errors["cabins.$i.rows"] = 'Rows must run from 1 to 99 in ascending order.';
            }
            if (preg_match('/^[A-K]( ?[A-K])*$/', $layout) !== 1 || !str_contains($layout, ' ')) {
                $errors["cabins.$i.seat_layout"] = 'Layout like "ABC DEF" with a space for the aisle.';
            }
            $exit = array_values(array_filter(array_map('intval', (array) ($c['exit_rows'] ?? [])), fn (int $r) => $r >= $first && $r <= $last));
            $clean[] = ['cabin_class' => $class, 'first_row' => $first, 'last_row' => $last, 'seat_layout' => $layout, 'exit_rows' => $exit];
        }
        if ($errors !== []) {
            \SkyRoute\Core\HttpException::validation($errors);
        }
        $total = 0;
        foreach ($clean as $c) {
            $total += ($c['last_row'] - $c['first_row'] + 1) * strlen(str_replace(' ', '', $c['seat_layout']));
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            try {
                $stmt = $pdo->prepare('INSERT INTO aircraft (registration, manufacturer, model, total_seats, status)
                                       VALUES (:r, :m, :mo, :t, \'active\') RETURNING id');
                $stmt->execute([':r' => $reg, ':m' => $manufacturer, ':mo' => $model, ':t' => $total]);
            } catch (\PDOException $e) {
                if ($e->getCode() === '23505') {
                    throw new HttpException(409, 'duplicate_registration', 'An aircraft with this registration already exists.');
                }
                throw $e;
            }
            $id = (int) $stmt->fetchColumn();
            $cabinInsert = $pdo->prepare('INSERT INTO aircraft_cabins (aircraft_id, cabin_class, first_row, last_row, seat_layout, exit_rows)
                                          VALUES (:a, :c, :f, :l, :s, :e)');
            foreach ($clean as $c) {
                $exitArray = '{' . implode(',', $c['exit_rows']) . '}';
                $cabinInsert->execute([':a' => $id, ':c' => $c['cabin_class'], ':f' => $c['first_row'], ':l' => $c['last_row'],
                    ':s' => $c['seat_layout'], ':e' => $exitArray]);
            }
            $this->generateSeats($id);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->audit->record($adminId, 'aircraft.created', 'aircraft', (string) $id, ['registration' => $reg, 'seats' => $total], $ip);
        return ['id' => $id, 'registration' => $reg, 'total_seats' => $total];
    }

    public function aircraftUpdate(int $id, array $in, int $adminId, string $ip): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM aircraft WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $ac = $stmt->fetch();
        if ($ac === false) {
            throw new HttpException(404, 'not_found', 'Aircraft not found.');
        }
        $status = array_key_exists('status', $in) ? (string) $in['status'] : $ac['status'];
        if (!in_array($status, ['active', 'maintenance', 'retired'], true)) {
            \SkyRoute\Core\HttpException::validation(['status' => 'Choose active, maintenance, or retired.']);
        }
        if ($status === 'retired' || $status === 'maintenance') {
            $future = Database::connection()->prepare("SELECT COUNT(*) FROM flights WHERE aircraft_id = :a AND status <> 'cancelled' AND departure_at > now()");
            $future->execute([':a' => $id]);
            if ((int) $future->fetchColumn() > 0 && $status === 'retired') {
                throw new HttpException(409, 'has_flights', 'Move or cancel this aircraft\'s upcoming flights before retiring it.');
            }
        }
        $next = $in['next_maintenance_due'] ?? $ac['next_maintenance_due'];
        $last = $in['last_maintenance_on'] ?? $ac['last_maintenance_on'];
        foreach (['next_maintenance_due' => $next, 'last_maintenance_on' => $last] as $field => $value) {
            if ($value !== null && $value !== '' && DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value) === false) {
                \SkyRoute\Core\HttpException::validation([$field => 'Use the date format YYYY-MM-DD.']);
            }
        }
        Database::connection()->prepare('UPDATE aircraft SET status = :s, last_maintenance_on = :l, next_maintenance_due = :n, updated_at = now() WHERE id = :id')
            ->execute([':s' => $status, ':l' => $last ?: null, ':n' => $next ?: null, ':id' => $id]);
        $this->audit->record($adminId, 'aircraft.updated', 'aircraft', (string) $id, ['status' => $status, 'from' => $ac['status']], $ip);
        return ['id' => $id, 'status' => $status];
    }

    /** Adds a maintenance window. Refused when an existing flight overlaps it. */
    public function addMaintenance(int $aircraftId, array $in, int $adminId, string $ip): array
    {
        $from = $this->utc((string) ($in['from_at'] ?? ''), 'from_at');
        $to = $this->utc((string) ($in['to_at'] ?? ''), 'to_at');
        if ($to <= $from) {
            \SkyRoute\Core\HttpException::validation(['to_at' => 'The end must be after the start.']);
        }
        $pdo = Database::connection();
        $clash = $pdo->prepare("
            SELECT al.code || ' ' || f.flight_number FROM flights f JOIN airlines al ON al.id = f.airline_id
            WHERE f.aircraft_id = :a AND f.status <> 'cancelled'
              AND (f.departure_at, f.arrival_at) OVERLAPS (CAST(:from AS timestamptz), CAST(:to AS timestamptz))
            ORDER BY f.departure_at
        ");
        $clash->execute([':a' => $aircraftId, ':from' => $from->format(DATE_ATOM), ':to' => $to->format(DATE_ATOM)]);
        $conflicts = $clash->fetchAll(\PDO::FETCH_COLUMN);
        if ($conflicts !== []) {
            throw new HttpException(409, 'maintenance_conflict', 'Maintenance overlaps these flights: ' . implode(', ', $conflicts) . '. Move them first.', ['flights' => $conflicts]);
        }
        $notes = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 200);
        $stmt = $pdo->prepare('INSERT INTO aircraft_maintenance (aircraft_id, from_at, to_at, notes) VALUES (:a, :f, :t, :n) RETURNING id');
        $stmt->execute([':a' => $aircraftId, ':f' => $from->format(DATE_ATOM), ':t' => $to->format(DATE_ATOM), ':n' => $notes]);
        $id = (int) $stmt->fetchColumn();
        $this->audit->record($adminId, 'aircraft.maintenance_added', 'aircraft', (string) $aircraftId, ['window_id' => $id], $ip);
        return ['id' => $id];
    }

    public function airportsList(string $q): array
    {
        $stmt = Database::connection()->prepare('
            SELECT id, iata_code, icao_code, name, city, state, country, latitude, longitude, time_zone, is_active
            FROM airports
            WHERE (CAST(:q1 AS text) = \'\' OR name ILIKE :q2 OR city ILIKE :q3 OR iata_code ILIKE :q4)
            ORDER BY city, iata_code
        ');
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $stmt->execute([':q1' => $q, ':q2' => $like, ':q3' => $like, ':q4' => $like]);
        return array_map(fn (array $r) => [
            'id' => (int) $r['id'], 'iata_code' => $r['iata_code'], 'icao_code' => $r['icao_code'], 'name' => $r['name'],
            'city' => $r['city'], 'state' => $r['state'], 'country' => $r['country'],
            'latitude' => (float) $r['latitude'], 'longitude' => (float) $r['longitude'],
            'time_zone' => $r['time_zone'], 'is_active' => \SkyRoute\Core\Database::toBool($r['is_active']),
        ], $stmt->fetchAll());
    }

    public function airportSave(?int $id, array $in, int $adminId, string $ip): array
    {
        $errors = [];
        $iata = strtoupper(trim((string) ($in['iata_code'] ?? '')));
        if ($id === null && preg_match('/^[A-Z]{3}$/', $iata) !== 1) {
            $errors['iata_code'] = 'Use a 3-letter IATA code.';
        }
        $name = trim((string) ($in['name'] ?? ''));
        $city = trim((string) ($in['city'] ?? ''));
        $country = trim((string) ($in['country'] ?? ''));
        if (mb_strlen($name) < 3 || mb_strlen($city) < 2 || mb_strlen($country) < 2) {
            $errors['name'] = 'Name, city, and country are required.';
        }
        $lat = $in['latitude'] ?? null;
        $lon = $in['longitude'] ?? null;
        if (!is_numeric($lat) || (float) $lat < -90 || (float) $lat > 90) {
            $errors['latitude'] = 'Latitude must be between -90 and 90.';
        }
        if (!is_numeric($lon) || (float) $lon < -180 || (float) $lon > 180) {
            $errors['longitude'] = 'Longitude must be between -180 and 180.';
        }
        $tz = trim((string) ($in['time_zone'] ?? ''));
        if (!in_array($tz, timezone_identifiers_list(), true)) {
            $errors['time_zone'] = 'Choose a valid IANA time zone, such as Asia/Kolkata.';
        }
        if ($errors !== []) {
            \SkyRoute\Core\HttpException::validation($errors);
        }
        $active = array_key_exists('is_active', $in) ? (bool) $in['is_active'] : true;
        $data = [
            ':name' => $name, ':city' => $city, ':state' => trim((string) ($in['state'] ?? '')) ?: null,
            ':country' => $country, ':lat' => round((float) $lat, 6), ':lon' => round((float) $lon, 6),
            ':tz' => $tz, ':icao' => strtoupper(trim((string) ($in['icao_code'] ?? ''))) ?: null,
            ':active' => $active ? 'true' : 'false',
        ];
        $pdo = Database::connection();
        try {
            if ($id === null) {
                $stmt = $pdo->prepare('INSERT INTO airports (iata_code, icao_code, name, city, state, country, latitude, longitude, time_zone, is_active)
                                       VALUES (:iata, :icao, :name, :city, :state, :country, :lat, :lon, :tz, :active) RETURNING id');
                $stmt->execute($data + [':iata' => $iata]);
                $id = (int) $stmt->fetchColumn();
                $action = 'airport.created';
            } else {
                $stmt = $pdo->prepare('UPDATE airports SET icao_code = :icao, name = :name, city = :city, state = :state, country = :country,
                                       latitude = :lat, longitude = :lon, time_zone = :tz, is_active = :active, updated_at = now()
                                       WHERE id = :id');
                $stmt->execute($data + [':id' => $id]);
                if ($stmt->rowCount() === 0) {
                    throw new HttpException(404, 'not_found', 'Airport not found.');
                }
                $action = 'airport.updated';
            }
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new HttpException(409, 'duplicate_airport', 'An airport with this code already exists.');
            }
            throw $e;
        }
        $this->audit->record($adminId, $action, 'airport', (string) $id, ['active' => $active], $ip);
        return ['id' => $id];
    }

    public function fareClasses(): array
    {
        return Database::connection()->query('SELECT * FROM fare_classes ORDER BY id')->fetchAll();
    }

    /** Changes future pricing rules. Existing bookings keep their own snapshot. */
    public function fareClassUpdate(int $id, array $in, int $adminId, string $ip): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM fare_classes WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $old = $stmt->fetch();
        if ($old === false) {
            throw new HttpException(404, 'not_found', 'Fare class not found.');
        }
        $errors = [];
        $baggage = (int) ($in['baggage_kg'] ?? $old['baggage_kg']);
        $cabinBag = (int) ($in['cabin_bag_kg'] ?? $old['cabin_bag_kg']);
        $cancelFee = (float) ($in['cancellation_fee_percent'] ?? $old['cancellation_fee_percent']);
        $reschedFee = (float) ($in['reschedule_fee_percent'] ?? $old['reschedule_fee_percent']);
        if ($baggage < 0 || $baggage > 80) {
            $errors['baggage_kg'] = 'Check-in baggage must be 0 to 80 kg.';
        }
        if ($cabinBag < 0 || $cabinBag > 20) {
            $errors['cabin_bag_kg'] = 'Cabin baggage must be 0 to 20 kg.';
        }
        if ($cancelFee < 0 || $cancelFee > 100) {
            $errors['cancellation_fee_percent'] = 'Enter a percentage from 0 to 100.';
        }
        if ($reschedFee < 0 || $reschedFee > 100) {
            $errors['reschedule_fee_percent'] = 'Enter a percentage from 0 to 100.';
        }
        if ($errors !== []) {
            \SkyRoute\Core\HttpException::validation($errors);
        }
        $reschedAllowed = array_key_exists('reschedule_allowed', $in) ? (bool) $in['reschedule_allowed'] : (bool) \SkyRoute\Core\Database::toBool($old['reschedule_allowed']);
        Database::connection()->prepare('
            UPDATE fare_classes SET baggage_kg = :b, cabin_bag_kg = :cb, cancellation_fee_percent = :cf,
                   reschedule_allowed = :ra, reschedule_fee_percent = :rf WHERE id = :id
        ')->execute([':b' => $baggage, ':cb' => $cabinBag, ':cf' => $cancelFee, ':ra' => $reschedAllowed ? 'true' : 'false',
            ':rf' => $reschedFee, ':id' => $id]);
        $this->audit->record($adminId, 'fare_rules.updated', 'fare_class', (string) $id, [
            'old' => ['cancellation_fee_percent' => (float) $old['cancellation_fee_percent'], 'reschedule_fee_percent' => (float) $old['reschedule_fee_percent']],
            'new' => ['cancellation_fee_percent' => $cancelFee, 'reschedule_fee_percent' => $reschedFee],
        ], $ip);
        return ['id' => $id];
    }

    private function generateSeats(int $aircraftId): void
    {
        Database::connection()->prepare("
            INSERT INTO aircraft_seats (aircraft_id, cabin_class, seat_row, seat_letter, seat_number, seat_type,
                                        is_exit_row, is_extra_legroom, seat_surcharge)
            SELECT x.aircraft_id, x.cabin_class, x.rn, x.letter, x.rn::text || x.letter, x.seat_type,
                   x.is_exit, x.is_exit,
                   CASE WHEN x.cabin_class = 'economy' AND x.is_exit THEN 650.00
                        WHEN x.cabin_class = 'economy' AND x.seat_type <> 'middle' THEN 150.00
                        ELSE 0.00 END
            FROM (
                SELECT c.aircraft_id, c.cabin_class, r.rn, SUBSTR(c.seat_layout, g.i, 1) AS letter,
                       CASE WHEN g.i = 1 OR g.i = LENGTH(c.seat_layout) THEN 'window'
                            WHEN (g.i < LENGTH(c.seat_layout) AND SUBSTR(c.seat_layout, g.i + 1, 1) = ' ')
                              OR (g.i > 1 AND SUBSTR(c.seat_layout, g.i - 1, 1) = ' ') THEN 'aisle'
                            ELSE 'middle' END AS seat_type,
                       (r.rn = ANY (c.exit_rows)) AS is_exit
                FROM aircraft_cabins c
                CROSS JOIN LATERAL generate_series(c.first_row, c.last_row) AS r(rn)
                CROSS JOIN LATERAL generate_series(1, LENGTH(c.seat_layout)) AS g(i)
                WHERE c.aircraft_id = :a AND SUBSTR(c.seat_layout, g.i, 1) <> ' '
            ) x
        ")->execute([':a' => $aircraftId]);
    }

    private function utc(string $value, string $field): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($value);
        } catch (\Exception) {
            \SkyRoute\Core\HttpException::validation([$field => 'Enter a date and time with an offset, for example 2026-10-27T06:00:00+05:30.']);
        }
    }
}
