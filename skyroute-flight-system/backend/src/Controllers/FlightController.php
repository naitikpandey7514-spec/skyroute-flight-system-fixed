<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use DateTimeImmutable;
use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Validator;
use SkyRoute\Repositories\AirportRepository;
use SkyRoute\Services\FlightDetailService;
use SkyRoute\Services\FlightSearchService;

final class FlightController
{
    private const CABINS = ['economy', 'premium_economy', 'business', 'first'];
    private const STOPS = ['any', 'nonstop', 'connecting'];
    private const SORTS = ['fare', 'departure', 'duration', 'airline'];
    private const MAX_PASSENGERS = 9;

    /** GET /api/flights/search : one-way results for a route and local departure date. */
    public function search(Request $request, array $params): array
    {
        $v = new Validator($request->query);

        $from = strtoupper($v->text('from', 3, 3));
        $v->pattern('from', $from, '/^[A-Z]{3}$/', 'Use a 3-letter airport code.');
        $to = strtoupper($v->text('to', 3, 3));
        $v->pattern('to', $to, '/^[A-Z]{3}$/', 'Use a 3-letter airport code.');
        $date = $v->date('date');

        $cabin = $v->choice('cabin', self::CABINS, 'economy');
        $stops = $v->choice('stops', self::STOPS, 'any');
        $sort = $v->choice('sort', self::SORTS, 'fare');
        [$adults, $children, $infants] = $this->passengers($v, false);
        $airlines = $this->csv($v, 'airlines', '/^[A-Z0-9]{2,3}$/', 10);
        $bands = $this->csv($v, 'departure_bands', null, 4, array_keys(FlightSearchService::BANDS));
        $minPrice = $this->price($v, 'min_price');
        $maxPrice = $this->price($v, 'max_price');
        if ($minPrice !== null && $maxPrice !== null && $maxPrice < $minPrice) {
            $v->fail('max_price', 'Maximum price must be at least the minimum price.');
        }
        $page = $this->intParam($v, 'page', 1, 1000, 1);
        $perPage = $this->intParam($v, 'per_page', 1, 50, 20);

        if ($from !== '' && $from === $to) {
            $v->fail('to', 'Destination must be different from origin.');
        }
        if ($date !== null && new DateTimeImmutable($date) < new DateTimeImmutable('today')) {
            $v->fail('date', 'Departure date cannot be in the past.');
        }
        $v->validate();

        $airports = new AirportRepository();
        if (!$airports->existsActive($from)) {
            throw new HttpException(422, 'validation_failed', 'Please correct the highlighted fields.', ['fields' => ['from' => 'Unknown airport code.']]);
        }
        if (!$airports->existsActive($to)) {
            throw new HttpException(422, 'validation_failed', 'Please correct the highlighted fields.', ['fields' => ['to' => 'Unknown airport code.']]);
        }

        return (new FlightSearchService())->search([
            'from' => $from,
            'to' => $to,
            'date' => $date,
            'cabin' => $cabin,
            'adults' => $adults,
            'children' => $children,
            'infants' => $infants,
            'stops' => $stops,
            'sort' => $sort,
            'airlines' => $airlines,
            'bands' => $bands,
            'min_price' => $minPrice,
            'max_price' => $maxPrice,
            'page' => $page,
            'per_page' => $perPage,
        ]);
    }

    /** GET /api/flights/{id} : flight details, every cabin's fare, and the fare breakdown for the party. */
    public function show(Request $request, array $params): array
    {
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Flight id must be a positive integer.');
        }

        $v = new Validator($request->query);
        $cabin = $v->choice('cabin', self::CABINS, 'economy');
        [$adults, $children, $infants] = $this->passengers($v, true);
        $v->validate();

        return (new FlightDetailService())->details((int) $id, $cabin, [
            'adults' => $adults,
            'children' => $children,
            'infants' => $infants,
        ]);
    }

    /** GET /api/flights/{id}/seats?cabin= : seat map with live availability. */
    public function seats(Request $request, array $params): array
    {
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Flight id must be a positive integer.');
        }
        $v = new Validator($request->query);
        $cabin = $v->choice('cabin', self::CABINS, 'economy');
        $v->validate();

        return \SkyRoute\Services\SeatService::map((int) $id, $cabin);
    }

    /** @return array{0:int,1:int,2:int} */
    private function passengers(Validator $v, bool $defaultsOnly): array
    {
        $adults = $this->intParam($v, 'adults', 1, self::MAX_PASSENGERS, 1);
        $children = $this->intParam($v, 'children', 0, self::MAX_PASSENGERS, 0);
        $infants = $this->intParam($v, 'infants', 0, self::MAX_PASSENGERS, 0);
        if ($adults < 1) {
            $v->fail('adults', 'At least one adult is required.');
        }
        if ($infants > $adults) {
            $v->fail('infants', 'Each infant must be accompanied by an adult.');
        }
        if ($adults + $children + $infants > self::MAX_PASSENGERS) {
            $v->fail('adults', 'Maximum ' . self::MAX_PASSENGERS . ' passengers per booking.');
        }
        return [$adults, $children, $infants];
    }

    private function intParam(Validator $v, string $field, int $min, int $max, int $default): int
    {
        $raw = trim($v->raw($field));
        if ($raw === '') {
            return $default;
        }
        if (!ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
            $v->fail($field, "Enter a whole number from {$min} to {$max}.");
            return $default;
        }
        return (int) $raw;
    }

    private function price(Validator $v, string $field): ?float
    {
        $raw = trim($v->raw($field));
        if ($raw === '') {
            return null;
        }
        if (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > 10000000) {
            $v->fail($field, 'Enter a valid amount in rupees.');
            return null;
        }
        return round((float) $raw, 2);
    }

    /** @return string[] */
    private function csv(Validator $v, string $field, ?string $pattern, int $max, ?array $allowed = null): array
    {
        $raw = trim($v->raw($field));
        if ($raw === '') {
            return [];
        }
        $items = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim($s)),
            explode(',', $raw)
        ), fn ($s) => $s !== '')));
        if (count($items) > $max) {
            $v->fail($field, "Select at most {$max} options.");
            return [];
        }
        foreach ($items as $item) {
            if ($allowed !== null && !in_array(strtolower($item), $allowed, true) && !in_array($item, $allowed, true)) {
                $v->fail($field, 'One or more options are not valid.');
                return [];
            }
            if ($pattern !== null && preg_match($pattern, $item) !== 1) {
                $v->fail($field, 'One or more codes are not valid.');
                return [];
            }
        }
        return $allowed !== null ? array_map('strtolower', $items) : $items;
    }
}
