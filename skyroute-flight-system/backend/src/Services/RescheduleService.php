<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use DateTimeZone;
use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\BookingRepository;
use SkyRoute\Repositories\NotificationRepository;
use SkyRoute\Repositories\TripRepository;

/**
 * Reschedule REQUESTS. A passenger proposes another flight on the same route for one leg.
 * Nothing changes on the booking until operations staff approve the request (Phase 8).
 * Seats are not moved by this flow.
 */
final class RescheduleService
{
    private BookingRepository $bookings;
    private TripRepository $trips;
    private NotificationRepository $notifications;
    private AuditLogger $audit;

    public function __construct()
    {
        $this->bookings = new BookingRepository();
        $this->trips = new TripRepository();
        $this->notifications = new NotificationRepository();
        $this->audit = new AuditLogger();
    }

    public function quote(int $userId, int $bookingId, string $leg, int $newFlightId): array
    {
        $booking = $this->bookings->findOwned($userId, $bookingId);
        if ($booking === null) {
            throw new HttpException(404, 'not_found', 'Booking not found.');
        }
        return $this->evaluate($booking, $this->legOrFail($bookingId, $leg), $newFlightId);
    }

    public function create(int $userId, int $bookingId, string $leg, int $newFlightId, string $reason, string $ip): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $booking = $this->bookings->findOwned($userId, $bookingId, true);
            if ($booking === null) {
                throw new HttpException(404, 'not_found', 'Booking not found.');
            }
            if ($this->trips->pendingChangeFor($bookingId, $leg) !== null) {
                throw new HttpException(409, 'change_pending', 'A reschedule request for this leg is already pending.');
            }
            $quote = $this->evaluate($booking, $this->legOrFail($bookingId, $leg), $newFlightId);
            if (!$quote['eligible']) {
                throw new HttpException(409, 'not_reschedulable', $quote['reason']);
            }

            $id = $this->trips->insertChange([
                'booking_id' => $bookingId,
                'user_id' => $userId,
                'leg' => $leg,
                'from_flight_id' => $quote['from']['id'],
                'to_flight_id' => $newFlightId,
                'change_fee' => $quote['change_fee'],
                'fare_difference' => $quote['fare_difference'],
                'reason' => mb_substr($reason, 0, 200),
            ]);
            $this->notifications->insert($userId, 'reschedule_requested',
                'Reschedule requested for booking ' . $booking['booking_reference'],
                "Request for the {$leg} flight is awaiting review. Amount due if approved: INR " . number_format($quote['amount_due_now'], 2, '.', ',') . '.',
                $bookingId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->audit->record($userId, 'booking.reschedule_requested', 'booking_change_request', (string) $id, ['leg' => $leg], $ip);
        return ['id' => $id];
    }

    public function withdraw(int $userId, int $changeId, string $ip): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $change = $this->trips->findChangeOwned($userId, $changeId, true);
            if ($change === null) {
                throw new HttpException(404, 'not_found', 'Reschedule request not found.');
            }
            if ($change['status'] !== 'pending') {
                throw new HttpException(409, 'not_pending', 'Only pending requests can be withdrawn.');
            }
            $this->trips->setChangeStatus($changeId, 'withdrawn');
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $this->audit->record($userId, 'booking.reschedule_withdrawn', 'booking_change_request', (string) $changeId, [], $ip);
        return ['id' => $changeId, 'status' => 'withdrawn'];
    }

    private function legOrFail(int $bookingId, string $leg): array
    {
        foreach ($this->bookings->legs($bookingId) as $l) {
            if ($l['leg'] === $leg) {
                return $l;
            }
        }
        throw new HttpException(422, 'validation_failed', 'That leg does not exist on this booking.', ['fields' => ['leg' => 'Choose outbound or return.']]);
    }

    private function evaluate(array $booking, array $leg, int $newFlightId): array
    {
        $cutoff = (int) Config::get('reschedule.cutoff_minutes', 120);
        $legDeparture = new DateTimeImmutable($leg['departure_at']);
        $reason = null;

        if ($booking['status'] !== 'CONFIRMED') {
            $reason = 'Only confirmed bookings can be rescheduled.';
        } elseif (!(bool) \SkyRoute\Core\Database::toBool($leg['reschedule_allowed'])) {
            $reason = 'This fare does not allow rescheduling.';
        } elseif (($legDeparture->getTimestamp() - time()) / 60 <= $cutoff) {
            $reason = 'Rescheduling closes ' . ($cutoff / 60) . ' hours before departure.';
        }

        $new = $newFlightId === (int) $leg['flight_id'] ? null : $this->bookings->flightForBooking($newFlightId, $leg['cabin_class']);
        if ($reason === null) {
            if ($new === null) {
                $reason = $newFlightId === (int) $leg['flight_id']
                    ? 'Choose a different flight.'
                    : 'That flight is not available in this cabin.';
            } elseif ($new['origin_code'] !== $leg['origin_code'] || $new['dest_code'] !== $leg['dest_code']) {
                $reason = 'The new flight must use the same route.';
            } elseif ($new['status'] === 'cancelled' || strtotime($new['departure_at']) <= time() + $cutoff * 60) {
                $reason = 'That flight can no longer be selected.';
            }
        }

        $adults = (int) $booking['adults'];
        $children = (int) $booking['children'];
        $infants = (int) $booking['infants'];
        $oldFare = PricingService::breakdown(
            PricingService::toPaise($leg['base_per_adult']), PricingService::toPaise($leg['taxes_per_adult']),
            $adults, $children, $infants
        )['total'];
        $newFare = $new === null ? 0.0 : PricingService::breakdown(
            PricingService::toPaise($new['base_fare']), PricingService::toPaise($new['taxes_and_fees']),
            $adults, $children, $infants
        )['total'];

        $diffPaise = PricingService::toPaise($newFare) - PricingService::toPaise($oldFare);
        $feePaise = (int) round(PricingService::toPaise($oldFare) * (float) $leg['reschedule_fee_percent'] / 100);
        $dueNow = $feePaise + max(0, $diffPaise);

        if ($reason === null && $new !== null) {
            $seatsNeeded = $adults + $children;
            if ($this->trips->availableSeats($newFlightId, $leg['cabin_class']) < $seatsNeeded) {
                $reason = 'Not enough seats remain on that flight for your party.';
            }
        }

        return [
            'eligible' => $reason === null,
            'reason' => $reason,
            'leg' => $leg['leg'],
            'from' => ['id' => (int) $leg['flight_id'], 'flight_number' => $leg['airline_code'] . ' ' . $leg['flight_number'], 'departure_local' => (new DateTimeImmutable($leg['departure_at']))->setTimezone(new DateTimeZone($leg['origin_tz']))->format(DATE_ATOM)],
            'to' => $new === null ? null : [
                'id' => $newFlightId,
                'flight_number' => $new['airline_code'] . ' ' . $new['flight_number'],
                'departure_local' => (new DateTimeImmutable($new['departure_at']))->setTimezone(new DateTimeZone($new['origin_tz']))->format(DATE_ATOM),
            ],
            'change_fee' => PricingService::fromPaise($feePaise),
            'fare_difference' => PricingService::fromPaise($diffPaise),
            'amount_due_now' => PricingService::fromPaise($dueNow),
            'fee_percent' => (float) $leg['reschedule_fee_percent'],
            'note' => 'Demo rule: the change fee is a percentage of the original fare. A lower-priced flight does not create a refund. Staff review is required before anything changes.',
            'demo' => true,
        ];
    }
}
