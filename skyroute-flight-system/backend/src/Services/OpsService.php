<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use DateTimeZone;
use SkyRoute\Core\Database;

/** Dashboard statistics, disruption monitoring, and the audit log. Read-only. */
final class OpsService
{
    public function dashboard(): array
    {
        $pdo = Database::connection();
        $count = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();

        $stats = [
            'users' => $count('SELECT COUNT(*) FROM users'),
            'flights_total' => $count('SELECT COUNT(*) FROM flights'),
            'flights_active' => $count("SELECT COUNT(*) FROM flights WHERE status <> 'cancelled' AND departure_at > now()"),
            'bookings_total' => $count('SELECT COUNT(*) FROM bookings'),
            'bookings_confirmed' => $count("SELECT COUNT(*) FROM bookings WHERE status = 'CONFIRMED'"),
            'bookings_cancelled' => $count("SELECT COUNT(*) FROM bookings WHERE status = 'CANCELLED'"),
            'bookings_pending' => $count("SELECT COUNT(*) FROM bookings WHERE status = 'PENDING_PAYMENT'"),
            'revenue_confirmed' => (float) $pdo->query("SELECT COALESCE(SUM(total_amount), 0) FROM bookings WHERE status = 'CONFIRMED'")->fetchColumn(),
            'refunds_processing' => $count("SELECT COUNT(*) FROM refunds WHERE status = 'processing'"),
            'changes_pending' => $count("SELECT COUNT(*) FROM booking_change_requests WHERE status = 'pending'"),
            'disrupted_upcoming' => $count("SELECT COUNT(*) FROM flights WHERE status IN ('delayed','cancelled') AND departure_at > now()"),
            'occupancy_percent_14d' => round((float) $pdo->query("
                SELECT COALESCE(100.0 * SUM(CASE WHEN fs.status = 'booked' THEN 1 ELSE 0 END) / NULLIF(COUNT(*), 0), 0)
                FROM flight_seats fs JOIN flights f ON f.id = fs.flight_id
                WHERE f.status <> 'cancelled' AND f.departure_at BETWEEN now() AND now() + interval '14 days'
            ")->fetchColumn(), 1),
        ];

        // Bookings per day for the last 14 days, with zero-filled gaps for the chart.
        $byDay = [];
        foreach ($pdo->query("
            SELECT (created_at AT TIME ZONE 'UTC')::date AS day, COUNT(*) AS bookings,
                   COALESCE(SUM(CASE WHEN status = 'CONFIRMED' THEN total_amount ELSE 0 END), 0) AS revenue
            FROM bookings WHERE created_at >= now() - interval '14 days'
            GROUP BY 1
        ")->fetchAll() as $r) {
            $byDay[$r['day']] = ['bookings' => (int) $r['bookings'], 'revenue' => (float) $r['revenue']];
        }
        $series = [];
        for ($i = 13; $i >= 0; $i--) {
            $day = (new DateTimeImmutable("-{$i} days"))->format('Y-m-d');
            $series[] = ['day' => $day] + ($byDay[$day] ?? ['bookings' => 0, 'revenue' => 0.0]);
        }

        $statusBreakdown = $pdo->query('SELECT status, COUNT(*) AS n FROM bookings GROUP BY status ORDER BY status')->fetchAll();

        $recentBookings = $pdo->query('
            SELECT booking_reference, status, total_amount, created_at FROM bookings ORDER BY created_at DESC LIMIT 8
        ')->fetchAll();

        $recentPayments = $pdo->query('
            SELECT p.payment_reference, p.status, p.amount, p.method, p.created_at, b.booking_reference
            FROM payments p JOIN bookings b ON b.id = p.booking_id ORDER BY p.created_at DESC LIMIT 8
        ')->fetchAll();

        $departures = $pdo->query("
            SELECT f.id, al.code || ' ' || f.flight_number AS flight, o.iata_code AS origin, d.iata_code AS destination,
                   f.departure_at, f.status, o.time_zone AS tz
            FROM flights f JOIN airlines al ON al.id = f.airline_id
            JOIN airports o ON o.id = f.origin_airport_id JOIN airports d ON d.id = f.destination_airport_id
            WHERE f.departure_at > now() AND f.status <> 'cancelled'
            ORDER BY f.departure_at LIMIT 8
        ")->fetchAll();

        return [
            'stats' => $stats,
            'charts' => ['bookings_by_day' => $series, 'status_breakdown' => array_map(
                fn (array $r) => ['status' => $r['status'], 'count' => (int) $r['n']], $statusBreakdown
            )],
            'recent_bookings' => array_map(fn (array $r) => [
                'reference' => $r['booking_reference'], 'status' => $r['status'],
                'total' => (float) $r['total_amount'], 'created_at' => (new DateTimeImmutable($r['created_at']))->format(DATE_ATOM),
            ], $recentBookings),
            'recent_payments' => array_map(fn (array $r) => [
                'reference' => $r['payment_reference'], 'booking' => $r['booking_reference'], 'status' => $r['status'],
                'amount' => (float) $r['amount'], 'method' => $r['method'],
                'created_at' => (new DateTimeImmutable($r['created_at']))->format(DATE_ATOM),
            ], $recentPayments),
            'upcoming_departures' => array_map(fn (array $r) => [
                'id' => (int) $r['id'], 'flight' => $r['flight'], 'route' => $r['origin'] . '-' . $r['destination'],
                'departure_local' => (new DateTimeImmutable($r['departure_at']))->setTimezone(new DateTimeZone($r['tz']))->format('Y-m-d H:i'),
                'status' => $r['status'],
            ], $departures),
            'demo_notice' => 'Statistics come from the SkyRoute database. All flights, fares, and payments are demo data. Revenue is demo revenue.',
        ];
    }

    /** Disruptions, schedule conflicts, maintenance, and alternatives for cancelled flights. */
    public function operations(): array
    {
        $pdo = Database::connection();

        $disrupted = $pdo->query("
            SELECT f.id, al.code || ' ' || f.flight_number AS flight, o.iata_code || '-' || d.iata_code AS route,
                   f.status, f.delay_minutes, f.cancel_reason, f.departure_at, o.time_zone AS tz
            FROM flights f JOIN airlines al ON al.id = f.airline_id
            JOIN airports o ON o.id = f.origin_airport_id JOIN airports d ON d.id = f.destination_airport_id
            WHERE f.status IN ('delayed', 'cancelled') AND f.departure_at > now() - interval '1 day'
            ORDER BY f.departure_at LIMIT 50
        ")->fetchAll();

        $conflicts = $pdo->query("
            SELECT ac.registration, al1.code || ' ' || f1.flight_number AS first_flight,
                   al2.code || ' ' || f2.flight_number AS second_flight, f1.departure_at
            FROM flights f1
            JOIN flights f2 ON f1.aircraft_id = f2.aircraft_id AND f1.id < f2.id
            JOIN aircraft ac ON ac.id = f1.aircraft_id
            JOIN airlines al1 ON al1.id = f1.airline_id JOIN airlines al2 ON al2.id = f2.airline_id
            WHERE f1.status <> 'cancelled' AND f2.status <> 'cancelled'
              AND (f1.departure_at, f1.arrival_at) OVERLAPS (f2.departure_at, f2.arrival_at)
            ORDER BY f1.departure_at LIMIT 50
        ")->fetchAll();

        $maintenance = $pdo->query("
            SELECT ac.registration, m.from_at, m.to_at, m.notes
            FROM aircraft_maintenance m JOIN aircraft ac ON ac.id = m.aircraft_id
            WHERE m.to_at > now() ORDER BY m.from_at LIMIT 20
        ")->fetchAll();

        $grounded = $pdo->query("SELECT registration, status FROM aircraft WHERE status <> 'active' ORDER BY registration")->fetchAll();

        // For each cancelled upcoming flight, other flights on the same route and UTC date with seats left.
        $alternatives = [];
        $cancelled = $pdo->query("
            SELECT f.id, f.origin_airport_id, f.destination_airport_id, f.departure_at, al.code || ' ' || f.flight_number AS flight
            FROM flights f JOIN airlines al ON al.id = f.airline_id
            WHERE f.status = 'cancelled' AND f.departure_at > now() ORDER BY f.departure_at LIMIT 10
        ")->fetchAll();
        $alt = $pdo->prepare("
            SELECT al.code || ' ' || f.flight_number AS flight, f.departure_at,
                   (SELECT COUNT(*) FROM flight_seats fs JOIN aircraft_seats s ON s.id = fs.aircraft_seat_id
                     WHERE fs.flight_id = f.id AND s.cabin_class = 'economy' AND fs.status = 'available') AS economy_seats
            FROM flights f JOIN airlines al ON al.id = f.airline_id
            WHERE f.origin_airport_id = :o AND f.destination_airport_id = :d AND f.id <> :f
              AND f.status NOT IN ('cancelled', 'departed', 'in_flight', 'landed')
              AND f.departure_at::date = CAST(:date AS date)
            ORDER BY f.departure_at LIMIT 3
        ");
        foreach ($cancelled as $c) {
            $alt->execute([':o' => $c['origin_airport_id'], ':d' => $c['destination_airport_id'], ':f' => $c['id'],
                ':date' => (new DateTimeImmutable($c['departure_at']))->format('Y-m-d')]);
            $alternatives[] = [
                'cancelled_flight' => $c['flight'],
                'departure_utc' => (new DateTimeImmutable($c['departure_at']))->format(DATE_ATOM),
                'options' => array_map(fn (array $r) => [
                    'flight' => $r['flight'], 'departure_utc' => (new DateTimeImmutable($r['departure_at']))->format(DATE_ATOM),
                    'economy_seats' => (int) $r['economy_seats'],
                ], $alt->fetchAll()),
            ];
        }

        return [
            'disrupted_flights' => array_map(fn (array $r) => [
                'id' => (int) $r['id'], 'flight' => $r['flight'], 'route' => $r['route'], 'status' => $r['status'],
                'delay_minutes' => (int) $r['delay_minutes'], 'reason' => $r['cancel_reason'],
                'departure_local' => (new DateTimeImmutable($r['departure_at']))->setTimezone(new DateTimeZone($r['tz']))->format('Y-m-d H:i'),
            ], $disrupted),
            'schedule_conflicts' => array_map(fn (array $r) => [
                'aircraft' => $r['registration'], 'flights' => [$r['first_flight'], $r['second_flight']],
                'departure_utc' => (new DateTimeImmutable($r['departure_at']))->format(DATE_ATOM),
            ], $conflicts),
            'maintenance_windows' => array_map(fn (array $r) => [
                'aircraft' => $r['registration'], 'from' => (new DateTimeImmutable($r['from_at']))->format(DATE_ATOM),
                'to' => (new DateTimeImmutable($r['to_at']))->format(DATE_ATOM), 'notes' => $r['notes'],
            ], $maintenance),
            'grounded_aircraft' => array_map(fn (array $r) => ['registration' => $r['registration'], 'status' => $r['status']], $grounded),
            'alternatives' => $alternatives,
            'notice' => 'Refunds for airline-cancelled flights are created when the cancel action runs. Alternatives are suggestions only; passengers must accept a change through a reschedule request.',
        ];
    }

    public function auditLog(string $action, string $entity, int $limit): array
    {
        $where = ['1 = 1'];
        $params = [':lim' => $limit];
        if ($action !== '') {
            $where[] = 'a.action ILIKE :action';
            $params[':action'] = $action . '%';
        }
        if ($entity !== '') {
            $where[] = 'a.entity_type = :entity';
            $params[':entity'] = $entity;
        }
        $stmt = Database::connection()->prepare('
            SELECT a.id, a.action, a.entity_type, a.entity_id, a.metadata, a.created_at, u.full_name AS actor, u.role AS actor_role
            FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id
            WHERE ' . implode(' AND ', $where) . ' ORDER BY a.created_at DESC, a.id DESC LIMIT :lim
        ');
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->execute();
        return array_map(fn (array $r) => [
            'id' => (int) $r['id'],
            'action' => $r['action'],
            'entity' => $r['entity_type'] . ($r['entity_id'] !== null ? ' #' . $r['entity_id'] : ''),
            'actor' => $r['actor'] ?? 'system',
            'actor_role' => $r['actor_role'],
            'metadata' => json_decode((string) $r['metadata'], true) ?: [],
            'created_at' => (new DateTimeImmutable($r['created_at']))->format(DATE_ATOM),
        ], $stmt->fetchAll());
    }
}
