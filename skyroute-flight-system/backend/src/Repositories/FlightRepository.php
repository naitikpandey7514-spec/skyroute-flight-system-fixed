<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use PDO;
use SkyRoute\Core\Database;

final class FlightRepository
{
    /**
     * All non-cancelled flights on a route whose local departure date matches, with the fare for one cabin.
     * Seat counts exclude held seats that are still within their hold window.
     */
    public function searchCandidates(string $origin, string $destination, string $date, string $cabin): array
    {
        $stmt = Database::connection()->prepare('
            SELECT f.id, f.flight_number, f.departure_at, f.arrival_at, f.stops, f.status,
                   al.code AS airline_code, al.name AS airline_name,
                   o.iata_code AS origin_code, o.city AS origin_city, o.name AS origin_name, o.time_zone AS origin_tz,
                   d.iata_code AS dest_code, d.city AS dest_city, d.name AS dest_name, d.time_zone AS dest_tz,
                   ac.model AS aircraft_model,
                   ff.base_fare, ff.taxes_and_fees, ff.currency,
                   fc.baggage_kg, fc.cabin_bag_kg, fc.cancellation_fee_percent,
                   fc.reschedule_allowed, fc.reschedule_fee_percent,
                   (SELECT COUNT(*)
                      FROM flight_seats fs
                      JOIN aircraft_seats s ON s.id = fs.aircraft_seat_id
                     WHERE fs.flight_id = f.id
                       AND s.cabin_class = :cabin1
                       AND (fs.status = \'available\' OR (fs.status = \'held\' AND fs.held_until < now()))
                   ) AS seats_available
            FROM flights f
            JOIN airlines al ON al.id = f.airline_id
            JOIN airports o ON o.id = f.origin_airport_id
            JOIN airports d ON d.id = f.destination_airport_id
            JOIN aircraft ac ON ac.id = f.aircraft_id
            JOIN flight_fares ff ON ff.flight_id = f.id AND ff.cabin_class = :cabin2 AND ff.is_active
            JOIN fare_classes fc ON fc.id = ff.fare_class_id
            WHERE o.iata_code = :origin
              AND d.iata_code = :destination
              AND (f.departure_at AT TIME ZONE o.time_zone)::date = CAST(:date AS date)
              AND f.status <> \'cancelled\'
            ORDER BY f.departure_at, f.id
        ');
        $stmt->execute([
            ':cabin1' => $cabin,
            ':cabin2' => $cabin,
            ':origin' => $origin,
            ':destination' => $destination,
            ':date' => $date,
        ]);
        return $stmt->fetchAll();
    }

    public function findDetail(int $id): ?array
    {
        $stmt = Database::connection()->prepare('
            SELECT f.id, f.flight_number, f.departure_at, f.arrival_at, f.stops, f.status,
                   al.code AS airline_code, al.name AS airline_name,
                   o.iata_code AS origin_code, o.name AS origin_name, o.city AS origin_city,
                   o.state AS origin_state, o.country AS origin_country, o.time_zone AS origin_tz,
                   o.latitude AS origin_lat, o.longitude AS origin_lon,
                   d.iata_code AS dest_code, d.name AS dest_name, d.city AS dest_city,
                   d.state AS dest_state, d.country AS dest_country, d.time_zone AS dest_tz,
                   d.latitude AS dest_lat, d.longitude AS dest_lon,
                   ac.model AS aircraft_model, ac.manufacturer AS aircraft_manufacturer
            FROM flights f
            JOIN airlines al ON al.id = f.airline_id
            JOIN airports o ON o.id = f.origin_airport_id
            JOIN airports d ON d.id = f.destination_airport_id
            JOIN aircraft ac ON ac.id = f.aircraft_id
            WHERE f.id = :id
        ');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetch() ?: null;
    }

    /** Every cabin offered on a flight, with its fare, fare rules, and remaining seats. */
    public function fareMatrix(int $flightId): array
    {
        $stmt = Database::connection()->prepare('
            SELECT ff.cabin_class, ff.base_fare, ff.taxes_and_fees, ff.currency, ff.seat_capacity,
                   fc.code AS fare_code, fc.name AS fare_name, fc.baggage_kg, fc.cabin_bag_kg,
                   fc.cancellation_fee_percent, fc.reschedule_allowed, fc.reschedule_fee_percent,
                   (SELECT COUNT(*)
                      FROM flight_seats fs
                      JOIN aircraft_seats s ON s.id = fs.aircraft_seat_id
                     WHERE fs.flight_id = ff.flight_id
                       AND s.cabin_class = ff.cabin_class
                       AND (fs.status = \'available\' OR (fs.status = \'held\' AND fs.held_until < now()))
                   ) AS seats_available
            FROM flight_fares ff
            JOIN fare_classes fc ON fc.id = ff.fare_class_id
            WHERE ff.flight_id = :flight AND ff.is_active
            ORDER BY fc.id
        ');
        $stmt->bindValue(':flight', $flightId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
