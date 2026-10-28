<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use SkyRoute\Core\Database;

final class TicketRepository
{
    /** Creates one ticket per passenger. Runs inside the caller's transaction. */
    public function issue(int $bookingId, array $passengerIds): array
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO tickets (booking_id, booking_passenger_id, ticket_number) VALUES (:b, :p, :n)
        ');
        $numbers = [];
        foreach ($passengerIds as $passengerId) {
            $number = 'DEMO' . str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);
            $stmt->execute([':b' => $bookingId, ':p' => $passengerId, ':n' => $number]);
            $numbers[$passengerId] = $number;
        }
        return $numbers;
    }

    /** @return array<int,string> ticket numbers keyed by booking_passenger_id */
    public function forBooking(int $bookingId): array
    {
        $stmt = Database::connection()->prepare('SELECT booking_passenger_id, ticket_number FROM tickets WHERE booking_id = :b');
        $stmt->execute([':b' => $bookingId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['booking_passenger_id']] = $row['ticket_number'];
        }
        return $out;
    }
}
