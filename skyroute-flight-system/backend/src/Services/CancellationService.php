<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\BookingRepository;
use SkyRoute\Repositories\NotificationRepository;
use SkyRoute\Repositories\PaymentRepository;
use SkyRoute\Repositories\TripRepository;

/**
 * Cancellation quotes and execution.
 *
 * Demo policy (configured in config/app.php):
 *  - Only confirmed bookings can be cancelled, and not within `cutoff_minutes` of the first departure.
 *  - Each leg's fare is refunded less that leg's cancellation fee percentage.
 *  - Inside `full_fee_within_hours`, fares are non-refundable.
 *  - Seat charges are always refunded in full.
 * Quotes and cancellations use the same calculation, so the amount shown is the amount recorded.
 */
final class CancellationService
{
    private BookingRepository $bookings;
    private TripRepository $trips;
    private PaymentRepository $payments;
    private NotificationRepository $notifications;
    private AuditLogger $audit;

    public function __construct()
    {
        $this->bookings = new BookingRepository();
        $this->trips = new TripRepository();
        $this->payments = new PaymentRepository();
        $this->notifications = new NotificationRepository();
        $this->audit = new AuditLogger();
    }

    public function quote(int $userId, int $bookingId): array
    {
        $booking = $this->bookings->findOwned($userId, $bookingId);
        if ($booking === null) {
            throw new HttpException(404, 'not_found', 'Booking not found.');
        }
        return $this->evaluate($booking);
    }

    public function cancel(int $userId, int $bookingId, string $reason, string $ip): array
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $booking = $this->bookings->findOwned($userId, $bookingId, true);
            if ($booking === null) {
                throw new HttpException(404, 'not_found', 'Booking not found.');
            }

            $existing = $this->trips->cancellationFor($bookingId);
            if ($existing !== null) {
                // Cancelling twice is harmless: the first cancellation stands.
                $pdo->commit();
                return ['replayed' => true, 'cancellation' => self::present($existing)];
            }

            $quote = $this->evaluate($booking);
            if (!$quote['eligible']) {
                throw new HttpException(409, 'not_cancellable', $quote['reason']);
            }

            $cancellationId = $this->trips->insertCancellation([
                'booking_id' => $bookingId,
                'user_id' => $userId,
                'reason' => $reason,
                'fare_total' => $quote['fare_total'],
                'fee_amount' => $quote['fee_amount'],
                'seat_charges_refund' => $quote['seat_refund'],
                'refund_amount' => $quote['refund_amount'],
                'policy_rule' => mb_substr($quote['policy'], 0, 200),
            ]);

            // Releases seats and sets the booking to CANCELLED. Uses the same helper as seat releases.
            $this->bookings->releaseBooking($bookingId, 'CANCELLED', 'Cancelled by passenger');

            $payment = $this->payments->successfulForBooking($bookingId);
            if ($quote['refund_amount'] > 0 && $payment !== null) {
                $delay = (int) Config::get('cancellation.refund_delay_seconds', 60);
                $reference = 'RFN' . strtoupper(bin2hex(random_bytes(5)));
                $this->trips->insertRefund([
                    'reference' => $reference,
                    'booking_id' => $bookingId,
                    'payment_id' => (int) $payment['id'],
                    'cancellation_id' => $cancellationId,
                    'amount' => $quote['refund_amount'],
                    'complete_after' => (new DateTimeImmutable("+{$delay} seconds"))->format('Y-m-d H:i:sP'),
                ]);
                $this->notifications->insert($userId, 'refund_processing',
                    'Refund started for booking ' . $booking['booking_reference'],
                    'A simulated refund of INR ' . number_format($quote['refund_amount'], 2, '.', ',') . ' is processing (reference ' . $reference . ').',
                    $bookingId);
            }

            $this->notifications->insert($userId, 'booking_cancelled',
                'Booking ' . $booking['booking_reference'] . ' cancelled',
                'Your seats have been released. ' . ($quote['refund_amount'] > 0
                    ? 'A refund is being processed.' : 'No refund is due under this fare.'),
                $bookingId);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->audit->record($userId, 'booking.cancelled', 'booking', (string) $bookingId, ['refund' => $quote['refund_amount']], $ip);
        return ['replayed' => false, 'cancellation' => self::present($this->trips->cancellationFor($bookingId))];
    }

    /** The calculation shared by quotes and cancellations. */
    public function evaluate(array $b): array
    {
        $bookingId = (int) $b['id'];
        $legs = $this->bookings->legs($bookingId);
        $adults = (int) $b['adults'];
        $children = (int) $b['children'];
        $infants = (int) $b['infants'];

        $departure = new DateTimeImmutable($legs[0]['departure_at']);
        $hours = ($departure->getTimestamp() - time()) / 3600;
        $cutoffMinutes = (int) Config::get('cancellation.cutoff_minutes', 120);
        $fullFeeHours = (float) Config::get('cancellation.full_fee_within_hours', 24);
        $withinFullFee = $hours < $fullFeeHours;

        $reason = null;
        if ($b['status'] !== 'CONFIRMED') {
            $reason = 'Only confirmed bookings can be cancelled.';
        } elseif ($hours * 60 <= $cutoffMinutes) {
            $reason = 'Cancellation closes ' . ($cutoffMinutes / 60) . ' hours before departure.';
        }

        $fareTotal = 0;
        $fee = 0;
        $seats = 0;
        $legRows = [];
        foreach ($legs as $leg) {
            $breakdown = PricingService::breakdown(
                PricingService::toPaise($leg['base_per_adult']),
                PricingService::toPaise($leg['taxes_per_adult']),
                $adults,
                $children,
                $infants
            );
            $fare = PricingService::toPaise($breakdown['total']);
            $pct = $withinFullFee ? 100.0 : (float) $leg['cancellation_fee_percent'];
            $legFee = (int) round($fare * $pct / 100);
            $seatPaise = PricingService::toPaise($leg['seat_charges_total']);
            $fareTotal += $fare;
            $fee += $legFee;
            $seats += $seatPaise;
            $legRows[] = [
                'leg' => $leg['leg'],
                'flight_number' => $leg['airline_code'] . ' ' . $leg['flight_number'],
                'fare' => PricingService::fromPaise($fare),
                'fee_percent' => $pct,
                'fee' => PricingService::fromPaise($legFee),
                'seat_charges' => PricingService::fromPaise($seatPaise),
            ];
        }
        $refund = $fareTotal - $fee + $seats;

        $policy = $withinFullFee
            ? "Within {$fullFeeHours} hours of departure, fares are non-refundable (demo rule). Seat charges are refunded in full."
            : 'Refund equals each leg\'s fare less its cancellation fee (demo rule). Seat charges are refunded in full.';

        $payment = $this->payments->successfulForBooking($bookingId);

        return [
            'eligible' => $reason === null,
            'reason' => $reason,
            'hours_to_departure' => round(max(0.0, $hours), 1),
            'policy' => $policy,
            'legs' => $legRows,
            'fare_total' => PricingService::fromPaise($fareTotal),
            'fee_amount' => PricingService::fromPaise($fee),
            'seat_refund' => PricingService::fromPaise($seats),
            'refund_amount' => PricingService::fromPaise($refund),
            'total_paid' => (float) $b['total_amount'],
            'refund_method' => $payment['masked_instrument'] ?? null,
            'refund_note' => $refund > 0
                ? 'Refunds are simulated and complete after a short demo delay. Nothing is returned to a real account.'
                : 'No refund is due under this fare.',
            'demo' => true,
        ];
    }

    public static function present(?array $c): ?array
    {
        if ($c === null) {
            return null;
        }
        return [
            'reason' => $c['reason'],
            'fare_total' => (float) $c['fare_total'],
            'fee_amount' => (float) $c['fee_amount'],
            'seat_refund' => (float) $c['seat_charges_refund'],
            'refund_amount' => (float) $c['refund_amount'],
            'policy' => $c['policy_rule'],
            'cancelled_at' => (new DateTimeImmutable($c['created_at']))->format(DATE_ATOM),
        ];
    }
}
