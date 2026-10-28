<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use DateTimeZone;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\FlightRepository;

final class FlightDetailService
{
    /** Demo cabin features. Not a statement of any airline's product. */
    private const CABIN_FEATURES = [
        'economy' => ['Standard seat (demo)', 'Seat selection with fees (Phase 5)'],
        'premium_economy' => ['Extra legroom seats (demo)', 'Priority check-in (demo)'],
        'business' => ['Reclining seat (demo)', 'Lounge access (demo)', 'Priority boarding (demo)'],
        'first' => ['Lie-flat seat (demo)', 'Full lounge access (demo)', 'Priority boarding (demo)'],
    ];

    private FlightRepository $repo;

    public function __construct()
    {
        $this->repo = new FlightRepository();
    }

    /** @param array{adults:int,children:int,infants:int} $pax */
    public function details(int $id, string $cabin, array $pax): array
    {
        $row = $this->repo->findDetail($id);
        if ($row === null) {
            throw new HttpException(404, 'not_found', 'Flight not found.');
        }

        $fares = $this->repo->fareMatrix($id);
        if ($fares === []) {
            throw new HttpException(404, 'not_found', 'No fares are published for this flight.');
        }

        $cabins = [];
        $selected = null;
        foreach ($fares as $fare) {
            $presented = $this->presentCabin($fare);
            $cabins[] = $presented;
            if ($fare['cabin_class'] === $cabin) {
                $selected = $presented;
            }
        }
        if ($selected === null) {
            throw new HttpException(422, 'cabin_unavailable', 'This cabin is not offered on this flight.');
        }

        $breakdown = PricingService::breakdown(
            PricingService::toPaise($selected['fare']['base']),
            PricingService::toPaise($selected['fare']['taxes']),
            $pax['adults'],
            $pax['children'],
            $pax['infants']
        );

        $departure = new DateTimeImmutable($row['departure_at']);
        $arrival = new DateTimeImmutable($row['arrival_at']);
        $depLocal = $departure->setTimezone(new DateTimeZone($row['origin_tz']));
        $arrLocal = $arrival->setTimezone(new DateTimeZone($row['dest_tz']));

        return [
            'id' => (int) $row['id'],
            'flight_number' => $row['airline_code'] . ' ' . $row['flight_number'],
            'airline' => ['code' => $row['airline_code'], 'name' => $row['airline_name'], 'is_demo' => true],
            'status' => $row['status'],
            'aircraft' => ['model' => $row['aircraft_model'], 'manufacturer' => $row['aircraft_manufacturer']],
            'route' => [
                'origin' => $this->airport($row, 'origin'),
                'destination' => $this->airport($row, 'dest'),
                'distance_km' => (int) round(Geo::distanceKm(
                    (float) $row['origin_lat'], (float) $row['origin_lon'],
                    (float) $row['dest_lat'], (float) $row['dest_lon']
                )),
                'distance_type' => 'great_circle',
            ],
            'schedule' => [
                'departure_local' => $depLocal->format(DATE_ATOM),
                'departure_utc' => $departure->format(DATE_ATOM),
                'arrival_local' => $arrLocal->format(DATE_ATOM),
                'arrival_utc' => $arrival->format(DATE_ATOM),
                'duration_minutes' => intdiv($arrival->getTimestamp() - $departure->getTimestamp(), 60),
                'stops' => (int) $row['stops'],
            ],
            'passengers' => $pax,
            'selected_cabin' => $cabin,
            'cabins' => $cabins,
            'fare_breakdown' => $breakdown,
            'rules' => $this->rules($selected),
            'notice' => 'Simulated demo flight. Times, fares, and availability are not live airline data. '
                . 'Rules shown are demo rules, not any airline\'s conditions of carriage.',
        ];
    }

    private function presentCabin(array $fare): array
    {
        $base = PricingService::toPaise($fare['base_fare']);
        $tax = PricingService::toPaise($fare['taxes_and_fees']);
        return [
            'cabin_class' => $fare['cabin_class'],
            'fare_code' => $fare['fare_code'],
            'name' => $fare['fare_name'],
            'fare' => [
                'currency' => $fare['currency'],
                'base' => PricingService::fromPaise($base),
                'taxes' => PricingService::fromPaise($tax),
                'per_adult_total' => PricingService::fromPaise($base + $tax),
            ],
            'seats_available' => (int) $fare['seats_available'],
            'seat_capacity' => (int) $fare['seat_capacity'],
            'baggage' => ['cabin_kg' => (int) $fare['cabin_bag_kg'], 'check_in_kg' => (int) $fare['baggage_kg']],
            'rules' => [
                'refundable' => (float) $fare['cancellation_fee_percent'] < 100,
                'cancellation_fee_percent' => (float) $fare['cancellation_fee_percent'],
                'reschedule_allowed' => (bool) $this->bool($fare['reschedule_allowed']),
                'reschedule_fee_percent' => (float) $fare['reschedule_fee_percent'],
            ],
            'features' => self::CABIN_FEATURES[$fare['cabin_class']] ?? [],
        ];
    }

    private function rules(array $cabin): array
    {
        $r = $cabin['rules'];
        $cancel = $r['refundable']
            ? "Cancellation allowed with a fee of {$r['cancellation_fee_percent']}% of the fare; refund processing is covered in a later phase."
            : 'Non-refundable: cancellation does not return the fare.';
        if ($r['cancellation_fee_percent'] == 0.0) {
            $cancel = 'Cancellation allowed with no cancellation fee (demo rule); refund processing is covered in a later phase.';
        }
        $reschedule = $r['reschedule_allowed']
            ? "Rescheduling allowed with a fee of {$r['reschedule_fee_percent']}% of the fare, subject to seat availability."
            : 'Rescheduling is not allowed for this fare.';

        return [
            'cancellation' => $cancel,
            'rescheduling' => $reschedule,
            'refund_eligibility' => $r['refundable'] ? 'Eligible, less the cancellation fee.' : 'Not eligible.',
            'baggage' => "Cabin baggage {$cabin['baggage']['cabin_kg']} kg; check-in baggage {$cabin['baggage']['check_in_kg']} kg (demo allowances).",
        ];
    }

    private function airport(array $row, string $side): array
    {
        return [
            'iata_code' => $row["{$side}_code"],
            'name' => $row["{$side}_name"],
            'city' => $row["{$side}_city"],
            'state' => $row["{$side}_state"] ?? null,
            'country' => $row["{$side}_country"],
            'time_zone' => $row["{$side}_tz"],
        ];
    }

    private function bool(mixed $value): bool
    {
        return \SkyRoute\Core\Database::toBool($value);
    }
}
