<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\BookingRepository;
use SkyRoute\Repositories\TripRepository;
use SkyRoute\Repositories\PaymentRepository;
use SkyRoute\Repositories\TicketRepository;

/**
 * Booking creation, quoting, release, and presentation.
 *
 * Safety properties:
 *  - Fares and seat charges are computed here from the database. Client amounts are ignored, except that
 *    an optional expected_total makes the server refuse to book if the price has changed.
 *  - Seat rows are locked with SELECT ... FOR UPDATE in a fixed order before any status check, so two
 *    requests can never both take the same seat.
 *  - Idempotency keys make retries safe: the same key with the same payload returns the existing booking.
 *  - Passport numbers are validated and reduced to their last four characters. The full number is never stored or logged.
 */
final class BookingService
{
    private const CABINS = ['economy', 'premium_economy', 'business', 'first'];
    private const SEAT_PATTERN = '/^[0-9]{1,2}[A-K]$/';
    private const REF_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private BookingRepository $repo;
    private AuditLogger $audit;

    public function __construct()
    {
        $this->repo = new BookingRepository();
        $this->audit = new AuditLogger();
    }

    /** Validates and prices a booking without reserving seats. Used on the review step. */
    public function quote(int $userId, array $input): array
    {
        return $this->presentPlan($this->prepare($userId, $input, false));
    }

    public function create(int $userId, array $input, string $idempotencyKey, string $ip): array
    {
        $hash = hash('sha256', json_encode(self::canonical($input), JSON_THROW_ON_ERROR));

        $existing = $this->repo->findByIdempotency($userId, $idempotencyKey);
        if ($existing !== null) {
            if (!hash_equals((string) $existing['request_hash'], $hash)) {
                throw new HttpException(409, 'idempotency_conflict', 'This request key was already used for a different booking.');
            }
            return ['booking' => $this->get($userId, (int) $existing['id']), 'replayed' => true];
        }

        SeatService::releaseExpired();

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $plan = $this->prepare($userId, $input, true);
            if (isset($input['expected_total']) && abs((float) $input['expected_total'] - $plan['total']) > 0.005) {
                throw new HttpException(409, 'price_changed', 'The fare has changed since you reviewed it. Check the new total and confirm again.', [
                    'new_total' => $plan['total'],
                ]);
            }
            $bookingId = $this->persist($userId, $plan, $idempotencyKey, $hash);
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e->getCode() === '23505') {
                throw new HttpException(409, 'conflict', 'Your booking conflicted with another request. Please try again.');
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->audit->record($userId, 'booking.created', 'booking', (string) $bookingId, [
            'legs' => count($plan['legs']),
            'passengers' => count($plan['passengers']),
            'total' => $plan['total'],
        ], $ip);

        return ['booking' => $this->get($userId, $bookingId), 'replayed' => false];
    }

    /** Releases seats for a booking awaiting payment. Confirmed bookings are handled by the cancellation flow (Phase 7). */
    public function release(int $userId, int $bookingId, string $ip): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $booking = $this->repo->findOwned($userId, $bookingId, true);
            if ($booking === null) {
                throw new HttpException(404, 'not_found', 'Booking not found.');
            }
            if ($booking['status'] !== 'PENDING_PAYMENT') {
                throw new HttpException(409, 'not_releasable', 'Only bookings awaiting payment can be released.');
            }
            $this->repo->releaseBooking($bookingId, 'CANCELLED', 'Released by passenger before payment');
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->audit->record($userId, 'booking.released', 'booking', (string) $bookingId, [], $ip);
        return ['status' => 'CANCELLED', 'message' => 'Seats were released. You can start a new booking.'];
    }

    public function get(int $userId, int $bookingId): array
    {
        RefundService::completeDue();
        $booking = $this->repo->findOwned($userId, $bookingId);
        if ($booking === null) {
            // Same response for "missing" and "belongs to someone else", so ids cannot be probed.
            throw new HttpException(404, 'not_found', 'Booking not found.');
        }
        return $this->present($booking);
    }

    /** Staff view of any booking. Callers must check the staff role first. */
    public function getById(int $bookingId): array
    {
        $booking = $this->repo->findById($bookingId);
        if ($booking === null) {
            throw new HttpException(404, 'not_found', 'Booking not found.');
        }
        return $this->present($booking);
    }

    /** @return array[] Filters: status, period (all|upcoming|past), q (reference or passenger name). */
    public function listFor(int $userId, array $filters = []): array
    {
        RefundService::completeDue();
        $ids = $this->repo->searchForUser(
            $userId,
            $filters['status'] ?? 'any',
            $filters['period'] ?? 'all',
            $filters['q'] ?? ''
        );
        return array_map(fn (int $id) => $this->get($userId, $id), $ids);
    }

    /**
     * Validates the whole request and prices it. When $lock is true the seat rows are locked
     * for the rest of the transaction, and the caller must commit or roll back.
     */
    private function prepare(int $userId, array $input, bool $lock): array
    {
        $errors = [];
        $legsIn = $input['legs'] ?? null;
        if (!is_array($legsIn) || count($legsIn) < 1 || count($legsIn) > 2) {
            $this->fail(['legs' => 'Select one flight, or an outbound and a return flight.']);
        }

        // 1. Flights and cabins
        $legs = [];
        foreach (array_values($legsIn) as $i => $leg) {
            $leg = is_array($leg) ? $leg : [];
            $flightId = ctype_digit((string) ($leg['flight_id'] ?? '')) ? (int) $leg['flight_id'] : 0;
            $cabin = (string) ($leg['cabin'] ?? '');
            $key = "legs.{$i}";
            if ($flightId === 0 || !in_array($cabin, self::CABINS, true)) {
                $errors[$key] = 'Choose a valid flight and cabin.';
                continue;
            }
            $row = $this->repo->flightForBooking($flightId, $cabin);
            if ($row === null) {
                $errors[$key] = 'This flight or cabin is not available for booking.';
                continue;
            }
            if ($row['status'] === 'cancelled' || strtotime($row['departure_at']) <= time()) {
                $errors[$key] = 'This flight can no longer be booked.';
                continue;
            }
            $legs[] = ['row' => $row, 'leg' => $i === 0 ? 'outbound' : 'return', 'cabin' => $cabin];
        }
        if (count($legs) === 2) {
            $out = $legs[0]['row'];
            $ret = $legs[1]['row'];
            if ($ret['origin_code'] !== $out['dest_code'] || $ret['dest_code'] !== $out['origin_code']) {
                $errors['legs.1'] = 'The return flight must fly back to the origin airport.';
            }
            if (strtotime($ret['departure_at']) <= strtotime($out['arrival_at'])) {
                $errors['legs.1'] = 'The return flight must depart after the outbound flight arrives.';
            }
        }
        if ($errors !== []) {
            $this->fail($errors);
        }

        $international = false;
        foreach ($legs as $l) {
            if ($l['row']['origin_country'] !== 'India' || $l['row']['dest_country'] !== 'India') {
                $international = true;
            }
        }

        // 2. Contact details
        $contact = is_array($input['contact'] ?? null) ? $input['contact'] : [];
        $email = mb_strtolower(trim((string) ($contact['email'] ?? '')));
        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['contact.email'] = 'Enter a valid email address.';
        }
        $mobile = preg_replace('/[\s-]/', '', (string) ($contact['mobile'] ?? ''));
        if (preg_match('/^\+?[0-9]{10,15}$/', $mobile) !== 1) {
            $errors['contact.mobile'] = 'Enter a valid mobile number with 10 to 15 digits.';
        }

        // 3. Passengers. Types are derived from age on the outbound local date, never from the client.
        $outbound = $legs[0]['row'];
        $refDate = (new DateTimeImmutable($outbound['departure_at']))
            ->setTimezone(new DateTimeZone($outbound['origin_tz']))->format('Y-m-d');
        $ref = new DateTimeImmutable($refDate);
        $today = new DateTimeImmutable('today');
        $lastArrival = $legs[count($legs) - 1]['row'];
        $lastArrivalDate = (new DateTimeImmutable($lastArrival['arrival_at']))
            ->setTimezone(new DateTimeZone($lastArrival['dest_tz']))->format('Y-m-d');

        $paxIn = $input['passengers'] ?? null;
        if (!is_array($paxIn) || count($paxIn) < 1 || count($paxIn) > (int) Config::get('booking.max_passengers', 9)) {
            $this->fail(['passengers' => 'Add between 1 and 9 passengers.']);
        }

        $passengers = [];
        $counts = ['adult' => 0, 'child' => 0, 'infant' => 0];
        foreach (array_values($paxIn) as $i => $p) {
            $p = is_array($p) ? $p : [];
            $k = "passengers.{$i}";
            $name = trim(preg_replace('/\s+/', ' ', (string) ($p['full_name'] ?? '')));
            if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match("/^[\\p{L} .'\\-]+$/u", $name) !== 1) {
                $errors["{$k}.full_name"] = 'Enter the name as it appears on the travel ID (letters only).';
            }

            $dob = (string) ($p['date_of_birth'] ?? '');
            $dobDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
            $type = null;
            if ($dobDate === false || $dobDate->format('Y-m-d') !== $dob || $dobDate > $today) {
                $errors["{$k}.date_of_birth"] = 'Enter a valid date of birth.';
            } else {
                $age = (int) $dobDate->diff($ref)->y;
                if ($dobDate > $ref) {
                    $errors["{$k}.date_of_birth"] = 'Date of birth cannot be after the travel date.';
                } elseif ($age >= 12) {
                    $type = 'adult';
                } elseif ($age >= 2) {
                    $type = 'child';
                } else {
                    $type = 'infant';
                }
            }

            $gender = (string) ($p['gender'] ?? '');
            if ($gender !== '' && !in_array($gender, ['female', 'male', 'other', 'prefer_not_to_say'], true)) {
                $errors["{$k}.gender"] = 'Select a valid option.';
            }
            $nationality = trim((string) ($p['nationality'] ?? ''));
            if (mb_strlen($nationality) > 100) {
                $errors["{$k}.nationality"] = 'Nationality is too long.';
            }

            $last4 = null;
            $expiry = null;
            if ($international) {
                $number = strtoupper(preg_replace('/\s+/', '', (string) ($p['passport_number'] ?? '')));
                if (preg_match('/^[A-Z0-9]{6,9}$/', $number) !== 1) {
                    $errors["{$k}.passport_number"] = 'Enter a valid passport number (6 to 9 letters or digits).';
                } else {
                    $last4 = substr($number, -4);
                }
                $expiryRaw = (string) ($p['passport_expiry'] ?? '');
                $expiryDate = DateTimeImmutable::createFromFormat('!Y-m-d', $expiryRaw);
                if ($expiryDate === false || $expiryDate->format('Y-m-d') !== $expiryRaw) {
                    $errors["{$k}.passport_expiry"] = 'Enter the passport expiry date.';
                } elseif ($expiryRaw <= $lastArrivalDate) {
                    $errors["{$k}.passport_expiry"] = 'Passport must remain valid beyond the final arrival date.';
                } else {
                    $expiry = $expiryRaw;
                }
            }

            if ($type !== null) {
                $counts[$type]++;
            }
            $passengers[] = [
                'sequence' => $i + 1,
                'type' => $type ?? 'adult',
                'full_name' => $name,
                'date_of_birth' => $dob,
                'gender' => $gender !== '' ? $gender : null,
                'nationality' => $nationality !== '' ? $nationality : null,
                'passport_last4' => $last4,
                'passport_expiry' => $expiry,
            ];
        }
        if ($counts['adult'] < 1) {
            $errors['passengers'] = 'At least one adult (12 or older) is required.';
        }
        if ($counts['infant'] > $counts['adult']) {
            $errors['passengers'] = 'Each infant must travel with an adult.';
        }

        // 4. Seat assignments: one per non-infant passenger per flight, no duplicates.
        $legFlightIds = array_map(fn (array $l) => (int) $l['row']['id'], $legs);
        $assign = [];
        $seatUsed = [];
        $seatsIn = is_array($input['seats'] ?? null) ? array_values($input['seats']) : [];
        foreach ($seatsIn as $j => $s) {
            $s = is_array($s) ? $s : [];
            $fid = ctype_digit((string) ($s['flight_id'] ?? '')) ? (int) $s['flight_id'] : 0;
            $pidx = $s['passenger_index'] ?? null;
            $seat = strtoupper(trim((string) ($s['seat_number'] ?? '')));
            if (!in_array($fid, $legFlightIds, true)) {
                $errors["seats.{$j}"] = 'Seat is not on a selected flight.';
                continue;
            }
            if (!is_int($pidx) && !ctype_digit((string) $pidx)) {
                $errors["seats.{$j}"] = 'Seat assignment is missing a passenger.';
                continue;
            }
            $pidx = (int) $pidx;
            if ($pidx < 0 || $pidx >= count($passengers)) {
                $errors["seats.{$j}"] = 'Seat assignment refers to an unknown passenger.';
                continue;
            }
            if ($passengers[$pidx]['type'] === 'infant') {
                $errors["seats.{$j}"] = 'Infants do not take a seat.';
                continue;
            }
            if (preg_match(self::SEAT_PATTERN, $seat) !== 1) {
                $errors["seats.{$j}"] = 'Seat number is not valid.';
                continue;
            }
            if (isset($assign[$fid][$pidx])) {
                $errors["seats.{$j}"] = 'A passenger can have only one seat per flight.';
                continue;
            }
            if (isset($seatUsed[$fid][$seat])) {
                $errors["seats.{$j}"] = 'The same seat was selected for two passengers.';
                continue;
            }
            $assign[$fid][$pidx] = $seat;
            $seatUsed[$fid][$seat] = true;
        }
        foreach ($legFlightIds as $fid) {
            foreach ($passengers as $idx => $p) {
                if ($p['type'] !== 'infant' && !isset($assign[$fid][$idx])) {
                    $errors['seats'] = 'Choose a seat for every passenger on every flight.';
                }
            }
        }

        // 5. Duplicate bookings for the same passenger on the same flight
        foreach ($legs as $l) {
            foreach ($passengers as $p) {
                if ($this->repo->duplicateExists($userId, (int) $l['row']['id'], $p['full_name'], $p['date_of_birth'])) {
                    $errors['passengers'] = "{$p['full_name']} already has an active booking on flight {$l['row']['airline_code']} {$l['row']['flight_number']}.";
                }
            }
        }
        if ($errors !== []) {
            $this->fail($errors);
        }

        // 6. Lock and check seats in a stable order (by flight id), then price each leg.
        $sortedLegs = $legs;
        usort($sortedLegs, fn (array $a, array $b) => (int) $a['row']['id'] <=> (int) $b['row']['id']);
        $seatData = [];
        foreach ($sortedLegs as $l) {
            $fid = (int) $l['row']['id'];
            $numbers = array_values($assign[$fid] ?? []);
            $found = $this->repo->seatsForFlight($fid, $numbers, $lock);
            $byNumber = [];
            foreach ($found as $r) {
                $byNumber[$r['seat_number']] = $r;
            }
            $unavailable = [];
            foreach (($assign[$fid] ?? []) as $pidx => $number) {
                $r = $byNumber[$number] ?? null;
                if ($r === null) {
                    $unavailable[] = $number;
                    continue;
                }
                if ($r['cabin_class'] !== $l['cabin']) {
                    $errors['seats'] = "Seat {$number} is not in the selected cabin.";
                    continue;
                }
                $free = $r['status'] === 'available'
                    || ($r['status'] === 'held' && $r['held_until'] !== null && strtotime($r['held_until']) < time());
                if (!$free) {
                    $unavailable[] = $number;
                    continue;
                }
                $seatData[$fid][] = [
                    'flight_id' => $fid,
                    'flight_seat_id' => (int) $r['flight_seat_id'],
                    'seat_number' => $number,
                    'cabin' => $r['cabin_class'],
                    'surcharge_paise' => PricingService::toPaise($r['seat_surcharge']),
                    'passenger_index' => $pidx,
                    'leg' => $l['leg'],
                ];
            }
            if ($unavailable !== []) {
                throw new HttpException(409, 'seat_unavailable', 'Some of the seats you selected are no longer available. Please choose again.', [
                    'flight_id' => $fid,
                    'seats' => array_values(array_unique($unavailable)),
                ]);
            }
        }
        if ($errors !== []) {
            $this->fail($errors);
        }

        $planLegs = [];
        $seatRows = [];
        $totalPaise = 0;
        foreach ($legs as $l) {
            $row = $l['row'];
            $fid = (int) $row['id'];
            $seatPaise = 0;
            foreach ($seatData[$fid] ?? [] as $s) {
                $seatPaise += $s['surcharge_paise'];
                $seatRows[] = $s;
            }
            $breakdown = PricingService::breakdown(
                PricingService::toPaise($row['base_fare']),
                PricingService::toPaise($row['taxes_and_fees']),
                $counts['adult'],
                $counts['child'],
                $counts['infant']
            );
            $legPaise = PricingService::toPaise($breakdown['total']) + $seatPaise;
            $totalPaise += $legPaise;

            $planLegs[] = [
                'flight_id' => $fid,
                'leg' => $l['leg'],
                'cabin' => $l['cabin'],
                'flight_number' => $row['airline_code'] . ' ' . $row['flight_number'],
                'airline_name' => $row['airline_name'],
                'fare_code' => $row['fare_code'],
                'departure_at' => $row['departure_at'],
                'arrival_at' => $row['arrival_at'],
                'origin' => ['iata_code' => $row['origin_code'], 'city' => $row['origin_city'], 'time_zone' => $row['origin_tz']],
                'destination' => ['iata_code' => $row['dest_code'], 'city' => $row['dest_city'], 'time_zone' => $row['dest_tz']],
                'base_per_adult' => PricingService::fromPaise(PricingService::toPaise($row['base_fare'])),
                'taxes_per_adult' => PricingService::fromPaise(PricingService::toPaise($row['taxes_and_fees'])),
                'seat_charges' => PricingService::fromPaise($seatPaise),
                'leg_total' => PricingService::fromPaise($legPaise),
                'check_in_kg' => (int) $row['baggage_kg'],
                'cabin_kg' => (int) $row['cabin_bag_kg'],
                'breakdown' => $breakdown,
            ];
        }

        return [
            'legs' => $planLegs,
            'passengers' => $passengers,
            'seats' => $seatRows,
            'trip_type' => count($legs) === 2 ? 'roundtrip' : 'oneway',
            'contact' => ['email' => $email, 'mobile' => $mobile],
            'counts' => $counts,
            'international' => $international,
            'total' => PricingService::fromPaise($totalPaise),
            'total_paise' => $totalPaise,
        ];
    }

    private function persist(int $userId, array $plan, string $key, string $hash): int
    {
        $expires = (new DateTimeImmutable('now'))->modify('+' . Config::get('booking.hold_minutes', 15) . ' minutes');
        $bookingId = $this->repo->insertBooking([
            'reference' => $this->newReference(),
            'user_id' => $userId,
            'trip_type' => $plan['trip_type'],
            'email' => $plan['contact']['email'],
            'mobile' => $plan['contact']['mobile'],
            'adults' => $plan['counts']['adult'],
            'children' => $plan['counts']['child'],
            'infants' => $plan['counts']['infant'],
            'total' => $plan['total'],
            'expires_at' => $expires->format('Y-m-d H:i:sP'),
            'key' => $key,
            'hash' => $hash,
        ]);

        $passengerIds = [];
        foreach ($plan['passengers'] as $idx => $p) {
            $passengerIds[$idx] = $this->repo->insertPassenger($bookingId, $p);
        }
        foreach ($plan['legs'] as $l) {
            $this->repo->insertBookingFlight($bookingId, [
                'flight_id' => $l['flight_id'],
                'leg' => $l['leg'],
                'cabin' => $l['cabin'],
                'fare_code' => $l['fare_code'],
                'base' => $l['base_per_adult'],
                'taxes' => $l['taxes_per_adult'],
                'seat_charges' => $l['seat_charges'],
                'total' => $l['leg_total'],
                'check_in_kg' => $l['check_in_kg'],
                'cabin_kg' => $l['cabin_kg'],
            ]);
        }

        $flightSeatIds = [];
        foreach ($plan['seats'] as $s) {
            $this->repo->insertBookingSeat($bookingId, $passengerIds[$s['passenger_index']], [
                'flight_id' => $s['flight_id'],
                'flight_seat_id' => $s['flight_seat_id'],
                'seat_number' => $s['seat_number'],
                'cabin' => $s['cabin'],
                'surcharge' => PricingService::fromPaise($s['surcharge_paise']),
            ]);
            $flightSeatIds[] = $s['flight_seat_id'];
        }
        $this->repo->holdSeats($bookingId, $flightSeatIds, $expires);
        return $bookingId;
    }

    private function newReference(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $ref = '';
            for ($i = 0; $i < 6; $i++) {
                $ref .= self::REF_ALPHABET[random_int(0, strlen(self::REF_ALPHABET) - 1)];
            }
            if (!$this->repo->referenceExists($ref)) {
                return $ref;
            }
        }
        throw new \RuntimeException('Could not allocate a booking reference.');
    }

    private function present(array $b): array
    {
        $id = (int) $b['id'];
        $seatsByPassenger = [];
        foreach ($this->repo->activeSeats($id) as $s) {
            $seatsByPassenger[(int) $s['booking_passenger_id']][] = [
                'leg' => $s['leg'],
                'flight_id' => (int) $s['flight_id'],
                'seat_number' => $s['seat_number'],
                'cabin' => $s['cabin_class'],
                'surcharge' => (float) $s['surcharge'],
            ];
        }

        $legs = array_map(function (array $l) {
            return [
                'leg' => $l['leg'],
                'flight_id' => (int) $l['flight_id'],
                'flight_number' => $l['airline_code'] . ' ' . $l['flight_number'],
                'airline_name' => $l['airline_name'],
                'origin' => ['iata_code' => $l['origin_code'], 'city' => $l['origin_city'], 'time_zone' => $l['origin_tz']],
                'destination' => ['iata_code' => $l['dest_code'], 'city' => $l['dest_city'], 'time_zone' => $l['dest_tz']],
                'departure_local' => (new DateTimeImmutable($l['departure_at']))->setTimezone(new DateTimeZone($l['origin_tz']))->format(DATE_ATOM),
                'arrival_local' => (new DateTimeImmutable($l['arrival_at']))->setTimezone(new DateTimeZone($l['dest_tz']))->format(DATE_ATOM),
                'cabin' => $l['cabin_class'],
                'fare_code' => $l['fare_code'],
                'base_per_adult' => (float) $l['base_per_adult'],
                'taxes_per_adult' => (float) $l['taxes_per_adult'],
                'seat_charges' => (float) $l['seat_charges_total'],
                'leg_total' => (float) $l['leg_total'],
                'baggage' => ['check_in_kg' => (int) $l['baggage_check_in_kg'], 'cabin_kg' => (int) $l['baggage_cabin_kg']],
            ];
        }, $this->repo->legs($id));

        $tickets = (new TicketRepository())->forBooking($id);
        $paymentRepo = new PaymentRepository();
        $paid = $paymentRepo->successfulForBooking($id);
        $receipt = $paid ? $paymentRepo->receiptForBooking($id) : null;

        $passengers = array_map(function (array $p) use ($seatsByPassenger, $tickets) {
            return [
                'id' => (int) $p['id'],
                'sequence' => (int) $p['sequence'],
                'type' => $p['passenger_type'],
                'full_name' => $p['full_name'],
                'date_of_birth' => $p['date_of_birth'],
                'gender' => $p['gender'],
                'nationality' => $p['nationality'],
                'passport_last4' => $p['passport_last4'],
                'passport_expiry' => $p['passport_expiry'],
                'ticket_number' => $tickets[(int) $p['id']] ?? null,
                'seats' => $seatsByPassenger[(int) $p['id']] ?? [],
            ];
        }, $this->repo->passengers($id));

        return [
            'id' => $id,
            'reference' => $b['booking_reference'],
            'status' => $b['status'],
            'trip_type' => $b['trip_type'],
            'total' => (float) $b['total_amount'],
            'currency' => $b['currency'],
            'party' => ['adults' => (int) $b['adults'], 'children' => (int) $b['children'], 'infants' => (int) $b['infants']],
            'contact' => ['email' => $b['contact_email'], 'mobile' => $b['contact_mobile']],
            'expires_at' => $b['expires_at'] ? (new DateTimeImmutable($b['expires_at']))->format(DATE_ATOM) : null,
            'created_at' => (new DateTimeImmutable($b['created_at']))->format(DATE_ATOM),
            'cancellation_reason' => $b['cancellation_reason'],
            'legs' => $legs,
            'passengers' => $passengers,
            // Booking status and payment status are separate. The payment summary comes from the payments table.
            'payment' => $paid ? [
                'reference' => $paid['payment_reference'],
                'method' => $paid['method'],
                'masked_instrument' => $paid['masked_instrument'],
                'amount' => (float) $paid['amount'],
                'paid_at' => (new DateTimeImmutable($paid['completed_at']))->format(DATE_ATOM),
                'receipt_number' => $receipt['receipt_number'] ?? null,
                'provider' => 'demo',
            ] : null,
            'verification' => $this->verificationFor($b),
            ...$this->tripSummary($id, $b, $paid),
        ];
    }

    private function presentPlan(array $plan): array
    {
        return [
            'trip_type' => $plan['trip_type'],
            'legs' => array_map(fn (array $l) => [
                'leg' => $l['leg'],
                'flight_id' => $l['flight_id'],
                'flight_number' => $l['flight_number'],
                'airline_name' => $l['airline_name'],
                'cabin' => $l['cabin'],
                'fare_code' => $l['fare_code'],
                'origin' => $l['origin'],
                'destination' => $l['destination'],
                'base_per_adult' => $l['base_per_adult'],
                'taxes_per_adult' => $l['taxes_per_adult'],
                'seat_charges' => $l['seat_charges'],
                'leg_total' => $l['leg_total'],
                'breakdown' => $l['breakdown'],
            ], $plan['legs']),
            'passengers' => array_map(fn (array $p) => [
                'sequence' => $p['sequence'],
                'type' => $p['type'],
                'full_name' => $p['full_name'],
                'date_of_birth' => $p['date_of_birth'],
                'passport_last4' => $p['passport_last4'],
            ], $plan['passengers']),
            'seats' => array_map(fn (array $s) => [
                'flight_id' => $s['flight_id'],
                'leg' => $s['leg'],
                'passenger_sequence' => $s['passenger_index'] + 1,
                'seat_number' => $s['seat_number'],
                'surcharge' => PricingService::fromPaise($s['surcharge_paise']),
            ], $plan['seats']),
            'total' => $plan['total'],
            'currency' => 'INR',
            'counts' => $plan['counts'],
            'hold_minutes' => (int) Config::get('booking.hold_minutes', 15),
            'quoted_at' => (new DateTimeImmutable('now'))->format(DATE_ATOM),
            'notice' => 'Simulated demo booking. No payment is taken in this phase.',
        ];
    }

    /** Public verification link and code for confirmed bookings. Null when APP_KEY is not configured. */
    /** Cancellation, refund, reschedule requests, and a single timeline derived from stored timestamps. */
    private function tripSummary(int $id, array $b, ?array $paid): array
    {
        $trips = new TripRepository();
        $cancel = $trips->cancellationFor($id);
        $refund = $trips->refundForBooking($id);
        $changes = $trips->changesForBooking($id);
        $iso = fn (?string $v) => $v ? (new DateTimeImmutable($v))->format(DATE_ATOM) : null;

        $events = [['at' => $b['created_at'], 'title' => 'Booking created', 'detail' => 'Seats held while you pay']];
        if ($paid) {
            $events[] = ['at' => $paid['completed_at'], 'title' => 'Payment confirmed (demo)', 'detail' => ($paid['masked_instrument'] ?? '') . ' · ' . $paid['payment_reference']];
        }
        foreach ($changes as $c) {
            $events[] = ['at' => $c['created_at'], 'title' => 'Reschedule requested', 'detail' => "{$c['from_number']} to {$c['to_number']}"];
            if ($c['decided_at']) {
                $events[] = ['at' => $c['decided_at'], 'title' => 'Reschedule ' . $c['status'], 'detail' => "{$c['from_number']} to {$c['to_number']}"];
            }
        }
        if ($cancel) {
            $events[] = ['at' => $cancel['created_at'], 'title' => 'Booking cancelled', 'detail' => $cancel['reason']];
        }
        if ($refund) {
            $events[] = ['at' => $refund['created_at'], 'title' => 'Refund started (demo)', 'detail' => $refund['refund_reference']];
            if ($refund['completed_at']) {
                $events[] = ['at' => $refund['completed_at'], 'title' => 'Refund completed (demo)', 'detail' => $refund['refund_reference']];
            }
        }
        if ($b['status'] === 'EXPIRED') {
            $events[] = ['at' => $b['expires_at'], 'title' => 'Seat hold expired', 'detail' => 'Payment was not completed in time'];
        }
        usort($events, fn (array $x, array $y) => (new DateTimeImmutable($x['at'])) <=> (new DateTimeImmutable($y['at'])));

        return [
            'cancellation' => CancellationService::present($cancel),
            'refund' => $refund ? [
                'id' => (int) $refund['id'],
                'reference' => $refund['refund_reference'],
                'amount' => (float) $refund['amount'],
                'status' => $refund['status'],
                'complete_after' => $iso($refund['complete_after']),
                'completed_at' => $iso($refund['completed_at']),
                'demo' => true,
            ] : null,
            'change_requests' => array_map(fn (array $c) => [
                'id' => (int) $c['id'],
                'leg' => $c['leg'],
                'from' => $c['from_airline'] . ' ' . $c['from_number'],
                'to' => $c['to_airline'] . ' ' . $c['to_number'],
                'to_departure_local' => (new DateTimeImmutable($c['to_departure_at']))->setTimezone(new DateTimeZone($c['to_origin_tz']))->format(DATE_ATOM),
                'status' => $c['status'],
                'change_fee' => (float) $c['change_fee'],
                'fare_difference' => (float) $c['fare_difference'],
                'reason' => $c['reason'],
                'staff_note' => $c['staff_note'],
                'created_at' => $iso($c['created_at']),
                'decided_at' => $iso($c['decided_at']),
            ], $changes),
            'timeline' => array_map(fn (array $e) => [
                'at' => (new DateTimeImmutable($e['at']))->format(DATE_ATOM),
                'title' => $e['title'],
                'detail' => $e['detail'],
            ], $events),
        ];
    }

    private function verificationFor(array $b): ?array
    {
        if ($b['status'] !== 'CONFIRMED') {
            return null;
        }
        try {
            return [
                'url' => TicketService::verificationUrl($b['booking_reference']),
                'code' => TicketService::verificationToken($b['booking_reference']),
            ];
        } catch (\RuntimeException) {
            return null;
        }
    }

    private function fail(array $fields): never
    {
        throw new HttpException(422, 'validation_failed', 'Please correct the highlighted fields.', ['fields' => $fields]);
    }

    /** Sorts associative keys recursively so equivalent payloads produce the same hash. */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map([self::class, 'canonical'], $value);
        }
        ksort($value);
        return array_map([self::class, 'canonical'], $value);
    }
}
