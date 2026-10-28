<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use DateTimeZone;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;

/**
 * Flight status for passengers. There is no live aviation feed in this build, so every status comes from the
 * SkyRoute database. Tracking positions are simulated for demo flights and always labelled as such.
 */
final class FlightStatusService
{
    private const SOURCE = 'SkyRoute demo schedule. No live aviation data provider is configured.';

    public function search(string $query, string $date): array
    {
        $q = strtoupper(trim(preg_replace('/\s+/', ' ', $query) ?? ''));
        $where = [];
        $params = [];

        if (preg_match('/^([A-Z]{3})\s?-?\s?([A-Z]{3})$/', $q, $m) === 1) {
            $where[] = 'o.iata_code = :o AND d.iata_code = :d';
            $params += [':o' => $m[1], ':d' => $m[2]];
        } elseif (preg_match('/^[A-Z]{3}$/', $q) === 1) {
            $where[] = '(o.iata_code = :a OR d.iata_code = :a)';
            $params[':a'] = $q;
        } elseif (preg_match('/^([A-Z0-9]{2,3}) ?([0-9]{1,4}[A-Z]?)$/', $q, $m) === 1) {
            $where[] = 'al.code = :al AND f.flight_number = :num';
            $params += [':al' => $m[1], ':num' => $m[2]];
        } else {
            HttpException::validation(['q' => 'Enter a flight number (for example X1 101), a route (DEL-BOM), or an airport code.']);
        }

        if ($date !== '') {
            $where[] = '(f.departure_at AT TIME ZONE o.time_zone)::date = CAST(:date AS date)';
            $params[':date'] = $date;
        } else {
            $where[] = "f.departure_at BETWEEN now() - interval '1 day' AND now() + interval '3 days'";
        }

        $stmt = Database::connection()->prepare($this->baseSql() . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY f.departure_at LIMIT 20');
        $stmt->execute($params);
        return array_map(fn (array $r) => $this->summary($r), $stmt->fetchAll());
    }

    public function forFlight(int $id): array
    {
        $stmt = Database::connection()->prepare($this->baseSql() . ' WHERE f.id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'not_found', 'Flight not found.');
        }

        $last = Database::connection()->prepare('SELECT MAX(changed_at) FROM flight_status_history WHERE flight_id = :id');
        $last->execute([':id' => $id]);
        $updated = $last->fetchColumn();

        $dep = new DateTimeImmutable($row['departure_at']);
        $arr = new DateTimeImmutable($row['arrival_at']);
        $delay = (int) $row['delay_minutes'];
        $estDep = $dep->modify("+{$delay} minutes");
        $estArr = $arr->modify("+{$delay} minutes");
        $now = new DateTimeImmutable('now');
        $status = $row['status'];

        // Only departed, in-flight, and landed flights show a position, and it is always labelled as simulated.
        $tracking = null;
        if (in_array($status, ['departed', 'in_flight', 'landed'], true)) {
            $totalKm = Geo::distanceKm((float) $row['o_lat'], (float) $row['o_lon'], (float) $row['d_lat'], (float) $row['d_lon']);
            $span = max(1, $estArr->getTimestamp() - $estDep->getTimestamp());
            $progress = $status === 'landed' ? 1.0 : max(0.0, min(1.0, ($now->getTimestamp() - $estDep->getTimestamp()) / $span));
            $tracking = [
                'simulated' => true,
                'progress_percent' => round($progress * 100, 1),
                'total_km' => (int) round($totalKm),
                'remaining_km' => (int) round($totalKm * (1 - $progress)),
                'remaining_minutes' => max(0, intdiv($estArr->getTimestamp() - $now->getTimestamp(), 60)),
                // Linear interpolation between airports. Approximate: this is not a radar position.
                'position' => [
                    'lat' => round((float) $row['o_lat'] + ((float) $row['d_lat'] - (float) $row['o_lat']) * $progress, 5),
                    'lon' => round((float) $row['o_lon'] + ((float) $row['d_lon'] - (float) $row['o_lon']) * $progress, 5),
                ],
                'route' => [
                    'origin' => ['iata_code' => $row['o_code'], 'lat' => (float) $row['o_lat'], 'lon' => (float) $row['o_lon']],
                    'destination' => ['iata_code' => $row['d_code'], 'lat' => (float) $row['d_lat'], 'lon' => (float) $row['d_lon']],
                ],
                'note' => 'Simulated demo position along a straight line. Not a real aircraft position.',
            ];
        }

        // A scheduled flight whose time has passed without an update is flagged, not presented as on time.
        $stale = $status === 'scheduled' && $now > $dep->modify('+30 minutes');

        return array_merge($this->summary($row), [
            'status_label' => $this->label($status, $delay),
            'scheduled_departure_local' => $this->local($dep, $row['o_tz']),
            'scheduled_arrival_local' => $this->local($arr, $row['d_tz']),
            'estimated_departure_local' => $this->local($estDep, $row['o_tz']),
            'estimated_arrival_local' => $this->local($estArr, $row['d_tz']),
            'actual_departure_local' => in_array($status, ['departed', 'in_flight', 'landed'], true)
                ? $this->local($estDep, $row['o_tz']) : null,
            'actual_departure_note' => 'Estimated from the schedule and delay, not a recorded departure time.',
            'delay_minutes' => $delay,
            'cancel_reason' => $row['cancel_reason'],
            'last_updated' => $updated ? (new DateTimeImmutable($updated))->format(DATE_ATOM) : null,
            'stale' => $stale,
            'stale_note' => $stale ? 'No status update has been recorded since the scheduled departure. Confirm with the airline before travelling.' : null,
            'data_source' => self::SOURCE,
            'tracking' => $tracking,
            'gate_and_terminal' => null,
            'gate_note' => 'Gate, terminal, and baggage carousel data are not configured for this demo.',
            'generated_at' => $now->format(DATE_ATOM),
        ]);
    }

    private function summary(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'flight_number' => $r['airline_code'] . ' ' . $r['flight_number'],
            'airline' => $r['airline_name'],
            'status' => $r['status'],
            'origin' => ['iata_code' => $r['o_code'], 'city' => $r['o_city'], 'time_zone' => $r['o_tz']],
            'destination' => ['iata_code' => $r['d_code'], 'city' => $r['d_city'], 'time_zone' => $r['d_tz']],
            'departure_local' => $this->local(new DateTimeImmutable($r['departure_at']), $r['o_tz']),
            'arrival_local' => $this->local(new DateTimeImmutable($r['arrival_at']), $r['d_tz']),
            'delay_minutes' => (int) $r['delay_minutes'],
            'is_demo' => true,
        ];
    }

    private function label(string $status, int $delay): string
    {
        return match ($status) {
            'scheduled' => 'Scheduled',
            'boarding' => 'Boarding',
            'departed' => 'Departed',
            'in_flight' => 'In flight',
            'delayed' => $delay > 0 ? "Delayed by {$delay} min" : 'Delayed',
            'landed' => 'Landed',
            'cancelled' => 'Cancelled',
            default => ucfirst($status),
        };
    }

    private function local(DateTimeImmutable $t, string $tz): string
    {
        return $t->setTimezone(new DateTimeZone($tz))->format(DATE_ATOM);
    }

    private function baseSql(): string
    {
        return "SELECT f.id, f.flight_number, f.departure_at, f.arrival_at, f.status, f.delay_minutes, f.cancel_reason,
                       al.code AS airline_code, al.name AS airline_name,
                       o.iata_code AS o_code, o.city AS o_city, o.time_zone AS o_tz, o.latitude AS o_lat, o.longitude AS o_lon,
                       d.iata_code AS d_code, d.city AS d_city, d.time_zone AS d_tz, d.latitude AS d_lat, d.longitude AS d_lon
                FROM flights f
                JOIN airlines al ON al.id = f.airline_id
                JOIN airports o ON o.id = f.origin_airport_id
                JOIN airports d ON d.id = f.destination_airport_id";
    }
}
