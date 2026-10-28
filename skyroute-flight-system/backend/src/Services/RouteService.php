<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;

/**
 * Route distances and nearby airports from stored airport coordinates.
 * Flight times are a rough planning model, not schedule data. Road routes need a routing provider, which is not configured.
 */
final class RouteService
{
    private const CRUISE_KMH = 800.0;
    private const TAXI_AND_CLIMB_MINUTES = 35;

    public function distance(string $from, string $to): array
    {
        $a = $this->airport($from);
        $b = $this->airport($to);
        if ($a['iata_code'] === $b['iata_code']) {
            HttpException::validation(['to' => 'Choose two different airports.']);
        }
        $km = Geo::distanceKm($a['lat'], $a['lon'], $b['lat'], $b['lon']);
        $minutes = (int) round($km / self::CRUISE_KMH * 60 + self::TAXI_AND_CLIMB_MINUTES);

        return [
            'from' => $a,
            'to' => $b,
            'straight_line_km' => (int) round($km),
            'flight_distance' => ['available' => false, 'note' => 'Flown-route distance needs an aviation data provider, which is not configured.'],
            'road_distance' => ['available' => false, 'note' => 'Road distance needs a routing provider, which is not configured.'],
            'estimated_flight_minutes' => $minutes,
            'estimate_basis' => 'Rough planning model: distance at 800 km/h cruise plus 35 minutes for taxi and climb. Not a schedule.',
            'demo' => true,
        ];
    }

    /** Distances from one origin to up to six destinations, sorted nearest first. */
    public function compare(string $from, array $toCodes): array
    {
        $codes = array_values(array_unique(array_map('strtoupper', $toCodes)));
        if ($codes === [] || count($codes) > 6) {
            HttpException::validation(['to' => 'Choose between 1 and 6 destinations.']);
        }
        $rows = array_map(fn (string $to) => $this->distance($from, $to), $codes);
        usort($rows, fn (array $x, array $y) => $x['straight_line_km'] <=> $y['straight_line_km']);
        return $rows;
    }

    /** Airports within a radius of an airport, nearest first. */
    public function nearby(string $iata, int $radiusKm): array
    {
        $origin = $this->airport($iata);
        $stmt = Database::connection()->query('SELECT iata_code, name, city, state, latitude, longitude FROM airports WHERE is_active');
        $found = [];
        foreach ($stmt->fetchAll() as $r) {
            if ($r['iata_code'] === $origin['iata_code']) {
                continue;
            }
            $km = Geo::distanceKm($origin['lat'], $origin['lon'], (float) $r['latitude'], (float) $r['longitude']);
            if ($km <= $radiusKm) {
                $found[] = ['iata_code' => $r['iata_code'], 'name' => $r['name'], 'city' => $r['city'], 'state' => $r['state'], 'distance_km' => (int) round($km)];
            }
        }
        usort($found, fn (array $x, array $y) => $x['distance_km'] <=> $y['distance_km']);
        return ['origin' => $origin['iata_code'], 'radius_km' => $radiusKm, 'airports' => array_slice($found, 0, 8)];
    }

    private function airport(string $iata): array
    {
        $stmt = Database::connection()->prepare('SELECT iata_code, name, city, latitude, longitude FROM airports WHERE iata_code = :c AND is_active');
        $stmt->execute([':c' => strtoupper($iata)]);
        $r = $stmt->fetch();
        if ($r === false) {
            HttpException::validation(['airport' => "Unknown airport code {$iata}."]);
        }
        return ['iata_code' => $r['iata_code'], 'name' => $r['name'], 'city' => $r['city'],
            'lat' => (float) $r['latitude'], 'lon' => (float) $r['longitude']];
    }
}
