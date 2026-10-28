<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;

/** Seat map for a flight cabin, plus automatic release of expired seat holds. */
final class SeatService
{
    /**
     * Releases holds whose booking expired. Safe to run often. Each step is idempotent, and the
     * whole sweep runs in one transaction so partial releases cannot leave seats in an inconsistent state.
     */
    public static function releaseExpired(): int
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $pdo->exec("UPDATE bookings SET status = 'EXPIRED', updated_at = now()
                        WHERE status = 'PENDING_PAYMENT' AND expires_at < now()");
            $pdo->exec("UPDATE booking_seats bs SET is_active = FALSE
                        FROM bookings b
                        WHERE bs.booking_id = b.id AND b.status = 'EXPIRED' AND bs.is_active");
            $released = $pdo->exec("UPDATE flight_seats SET status = 'available', held_until = NULL, booking_id = NULL
                                    WHERE status = 'held' AND held_until < now()");
            $pdo->commit();
            return (int) $released;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[seats] expiry sweep failed: ' . $e->getMessage());
            return 0;
        }
    }

    /** Seat map for one flight cabin. Held seats are shown as held without revealing who holds them. */
    public static function map(int $flightId, string $cabin): array
    {
        self::releaseExpired();
        $pdo = Database::connection();

        $cabinStmt = $pdo->prepare('
            SELECT c.seat_layout, c.first_row, c.last_row
            FROM flights f
            JOIN aircraft_cabins c ON c.aircraft_id = f.aircraft_id AND c.cabin_class = :cabin
            WHERE f.id = :flight
        ');
        $cabinStmt->execute([':cabin' => $cabin, ':flight' => $flightId]);
        $cabinRow = $cabinStmt->fetch();
        if (!$cabinRow) {
            throw new HttpException(422, 'cabin_unavailable', 'This cabin is not offered on this flight.');
        }

        $seatStmt = $pdo->prepare('
            SELECT s.seat_row, s.seat_letter, s.seat_number, s.seat_type, s.is_exit_row, s.is_extra_legroom,
                   s.seat_surcharge,
                   CASE
                       WHEN fs.status = \'held\' AND fs.held_until < now() THEN \'available\'
                       WHEN fs.status IS NULL THEN \'blocked\'
                       ELSE fs.status
                   END AS status
            FROM aircraft_seats s
            JOIN flights f ON f.aircraft_id = s.aircraft_id AND f.id = :flight_a
            LEFT JOIN flight_seats fs ON fs.aircraft_seat_id = s.id AND fs.flight_id = :flight_b
            WHERE s.cabin_class = :cabin
            ORDER BY s.seat_row, s.seat_letter
        ');
        $seatStmt->execute([':flight_a' => $flightId, ':flight_b' => $flightId, ':cabin' => $cabin]);
        $seats = $seatStmt->fetchAll();

        $byRow = [];
        $counts = ['available' => 0, 'held' => 0, 'booked' => 0, 'blocked' => 0];
        foreach ($seats as $s) {
            $status = $s['status'];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $byRow[(int) $s['seat_row']][$s['seat_letter']] = [
                'seat_number' => $s['seat_number'],
                'letter' => $s['seat_letter'],
                'seat_type' => $s['seat_type'],
                'is_exit_row' => (bool) \SkyRoute\Core\Database::toBool($s['is_exit_row']),
                'is_extra_legroom' => (bool) \SkyRoute\Core\Database::toBool($s['is_extra_legroom']),
                'surcharge' => PricingService::fromPaise(PricingService::toPaise($s['seat_surcharge'])),
                'status' => $status,
            ];
        }

        // Each row lists one cell per layout column. Aisle columns are null so the UI can draw the gap.
        $layout = str_split($cabinRow['seat_layout']);
        $rows = [];
        for ($r = (int) $cabinRow['first_row']; $r <= (int) $cabinRow['last_row']; $r++) {
            $cells = [];
            foreach ($layout as $letter) {
                $cells[] = $letter === ' ' ? null : ($byRow[$r][$letter] ?? null);
            }
            $rows[] = ['row' => $r, 'cells' => $cells];
        }

        return [
            'flight_id' => $flightId,
            'cabin' => $cabin,
            'layout_columns' => $layout,
            'rows' => $rows,
            'counts' => $counts + ['total' => array_sum($counts)],
            'hold_minutes' => (int) Config::get('booking.hold_minutes', 15),
        ];
    }
}
