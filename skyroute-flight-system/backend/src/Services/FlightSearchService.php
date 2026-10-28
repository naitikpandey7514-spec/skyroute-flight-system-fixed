<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use DateTimeZone;
use SkyRoute\Repositories\FlightRepository;

/**
 * One-way flight search for a single route and local date.
 * Fares are priced per adult including taxes. Seat availability is checked against the party size.
 * Filtering, facets, sorting, and paging run on the server so every client sees the same results.
 */
final class FlightSearchService
{
    /** Local departure hour bands. Keys are the values accepted by the departure_bands parameter. */
    public const BANDS = [
        'early' => [0, 5],
        'morning' => [6, 11],
        'afternoon' => [12, 17],
        'evening' => [18, 23],
    ];

    private FlightRepository $repo;

    public function __construct()
    {
        $this->repo = new FlightRepository();
    }

    /** @param array $q Validated query from FlightController::search() */
    public function search(array $q): array
    {
        $rows = $this->repo->searchCandidates($q['from'], $q['to'], $q['date'], $q['cabin']);
        $partySeats = $q['adults'] + $q['children'];

        $eligible = [];
        $soldOut = 0;
        foreach ($rows as $row) {
            if ((int) $row['seats_available'] < $partySeats) {
                $soldOut++;
                continue;
            }
            $eligible[] = $this->present($row, $q['cabin']);
        }

        $facets = $this->facets($eligible);
        $filtered = array_values(array_filter($eligible, fn (array $f) => $this->matches($f, $q)));
        $sorted = $this->sort($filtered, $q['sort']);

        $total = count($sorted);
        $perPage = $q['per_page'];
        $page = $q['page'];

        return [
            'data' => array_slice($sorted, ($page - 1) * $perPage, $perPage),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => max(1, (int) ceil($total / $perPage)),
                'cabin' => $q['cabin'],
                'passengers' => ['adults' => $q['adults'], 'children' => $q['children'], 'infants' => $q['infants']],
                'hidden_sold_out' => $soldOut,
                'facets' => $facets,
                'applied' => [
                    'stops' => $q['stops'],
                    'airlines' => $q['airlines'],
                    'min_price' => $q['min_price'],
                    'max_price' => $q['max_price'],
                    'departure_bands' => $q['bands'],
                    'sort' => $q['sort'],
                ],
                'price_basis' => 'per adult, including taxes and fees',
                'demo' => true,
                'demo_notice' => 'Simulated demo inventory. Not live airline availability or fares.',
            ],
        ];
    }

    /** Presents one database row as a flight card. Times are returned in both UTC and local airport time. */
    public function present(array $row, string $cabin): array
    {
        $departure = new DateTimeImmutable($row['departure_at']);
        $arrival = new DateTimeImmutable($row['arrival_at']);
        $depLocal = $departure->setTimezone(new DateTimeZone($row['origin_tz']));
        $arrLocal = $arrival->setTimezone(new DateTimeZone($row['dest_tz']));

        $perAdultPaise = PricingService::toPaise($row['base_fare']) + PricingService::toPaise($row['taxes_and_fees']);
        $dayOffset = intdiv(
            strtotime($arrLocal->format('Y-m-d')) - strtotime($depLocal->format('Y-m-d')),
            86400
        );

        return [
            'id' => (int) $row['id'],
            'flight_number' => $row['airline_code'] . ' ' . $row['flight_number'],
            'airline' => ['code' => $row['airline_code'], 'name' => $row['airline_name'], 'is_demo' => true],
            'origin' => ['iata_code' => $row['origin_code'], 'city' => $row['origin_city'], 'name' => $row['origin_name'], 'time_zone' => $row['origin_tz']],
            'destination' => ['iata_code' => $row['dest_code'], 'city' => $row['dest_city'], 'name' => $row['dest_name'], 'time_zone' => $row['dest_tz']],
            'departure' => ['local' => $depLocal->format(DATE_ATOM), 'utc' => $departure->format(DATE_ATOM)],
            'arrival' => ['local' => $arrLocal->format(DATE_ATOM), 'utc' => $arrival->format(DATE_ATOM), 'day_offset' => $dayOffset],
            'duration_minutes' => intdiv($arrival->getTimestamp() - $departure->getTimestamp(), 60),
            'stops' => (int) $row['stops'],
            'cabin' => $cabin,
            'baggage' => ['cabin_kg' => (int) $row['cabin_bag_kg'], 'check_in_kg' => (int) $row['baggage_kg']],
            'fare' => [
                'currency' => $row['currency'],
                'base' => PricingService::fromPaise(PricingService::toPaise($row['base_fare'])),
                'taxes' => PricingService::fromPaise(PricingService::toPaise($row['taxes_and_fees'])),
                'per_adult_total' => PricingService::fromPaise($perAdultPaise),
            ],
            'seats_available' => (int) $row['seats_available'],
            'status' => $row['status'],
            'aircraft_model' => $row['aircraft_model'],
            'is_demo' => true,
        ];
    }

    private function matches(array $f, array $q): bool
    {
        if ($q['stops'] === 'nonstop' && $f['stops'] !== 0) {
            return false;
        }
        if ($q['stops'] === 'connecting' && $f['stops'] < 1) {
            return false;
        }
        if ($q['airlines'] !== [] && !in_array($f['airline']['code'], $q['airlines'], true)) {
            return false;
        }
        $price = $f['fare']['per_adult_total'];
        if ($q['min_price'] !== null && $price < $q['min_price']) {
            return false;
        }
        if ($q['max_price'] !== null && $price > $q['max_price']) {
            return false;
        }
        if ($q['bands'] !== [] && !in_array($this->band((int) substr($f['departure']['local'], 11, 2)), $q['bands'], true)) {
            return false;
        }
        return true;
    }

    private function band(int $hour): string
    {
        foreach (self::BANDS as $name => [$from, $to]) {
            if ($hour >= $from && $hour <= $to) {
                return $name;
            }
        }
        return 'evening';
    }

    /** Counts and ranges computed over all eligible flights, so filter options stay visible when applied. */
    private function facets(array $flights): array
    {
        $airlines = [];
        $stops = ['nonstop' => 0, 'connecting' => 0];
        $bands = array_fill_keys(array_keys(self::BANDS), 0);
        $prices = [];

        foreach ($flights as $f) {
            $code = $f['airline']['code'];
            $airlines[$code] ??= ['code' => $code, 'name' => $f['airline']['name'], 'count' => 0];
            $airlines[$code]['count']++;
            $stops[$f['stops'] === 0 ? 'nonstop' : 'connecting']++;
            $bands[$this->band((int) substr($f['departure']['local'], 11, 2))]++;
            $prices[] = $f['fare']['per_adult_total'];
        }
        usort($airlines, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return [
            'airlines' => array_values($airlines),
            'price' => $prices === [] ? null : ['min' => floor(min($prices)), 'max' => ceil(max($prices))],
            'stops' => $stops,
            'departure_bands' => $bands,
        ];
    }

    private function sort(array $flights, string $key): array
    {
        $byDeparture = fn ($a, $b) => strtotime($a['departure']['utc']) <=> strtotime($b['departure']['utc']);
        $byFare = fn ($a, $b) => $a['fare']['per_adult_total'] <=> $b['fare']['per_adult_total'];

        usort($flights, match ($key) {
            'departure' => fn ($a, $b) => $byDeparture($a, $b) ?: $byFare($a, $b),
            'duration' => fn ($a, $b) => $a['duration_minutes'] <=> $b['duration_minutes'] ?: $byFare($a, $b),
            'airline' => fn ($a, $b) => strcmp($a['airline']['name'], $b['airline']['name']) ?: $byDeparture($a, $b),
            default => fn ($a, $b) => $byFare($a, $b) ?: $byDeparture($a, $b),
        });
        return $flights;
    }
}
