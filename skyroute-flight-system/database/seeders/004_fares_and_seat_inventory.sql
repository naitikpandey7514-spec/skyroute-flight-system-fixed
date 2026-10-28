-- Seed: per-flight fares for every cabin on the assigned aircraft, and seat inventory for each demo flight.
-- Fare formula (demo only): distance (haversine, from airport coordinates) x per-km rate + 1200 base,
-- scaled by a deterministic factor between 0.90 and 1.09 so flights differ. Taxes and fees = 5% + 550.
-- The backend recalculates prices at booking time; these stored values are the demo catalogue.
INSERT INTO flight_fares (flight_id, cabin_class, fare_class_id, base_fare, taxes_and_fees, currency, seat_capacity)
SELECT x.flight_id, x.cabin_class, fc.id, x.base_fare,
       CAST(x.base_fare * 0.05 + 550 AS NUMERIC(12,2)), 'INR', x.capacity
FROM (
    SELECT f.id AS flight_id, c.cabin_class,
           CAST(
               (6371 * 2 * ASIN(SQRT(
                   POWER(SIN(RADIANS(d.latitude - o.latitude) / 2), 2)
                 + COS(RADIANS(o.latitude)) * COS(RADIANS(d.latitude))
                   * POWER(SIN(RADIANS(d.longitude - o.longitude) / 2), 2)
               ))
               * CASE c.cabin_class
                     WHEN 'economy' THEN 3.8
                     WHEN 'premium_economy' THEN 6.5
                     WHEN 'business' THEN 11.0
                     ELSE 16.0
                 END + 1200)
               * (0.90 + (ABS(hashtext(f.id::text || c.cabin_class)) % 20) / 100.0)
           AS NUMERIC(12,2)) AS base_fare,
           (SELECT COUNT(*) FROM aircraft_seats s
             WHERE s.aircraft_id = f.aircraft_id AND s.cabin_class = c.cabin_class) AS capacity
    FROM flights f
    JOIN airports o ON o.id = f.origin_airport_id
    JOIN airports d ON d.id = f.destination_airport_id
    JOIN aircraft_cabins c ON c.aircraft_id = f.aircraft_id
    WHERE f.is_demo = TRUE
) x
JOIN fare_classes fc ON fc.cabin_class = x.cabin_class
ON CONFLICT (flight_id, cabin_class) DO NOTHING;

-- Seat inventory: every seat on the assigned aircraft starts AVAILABLE for each demo flight.
INSERT INTO flight_seats (flight_id, aircraft_seat_id, status)
SELECT f.id, s.id, 'available'
FROM flights f
JOIN aircraft_seats s ON s.aircraft_id = f.aircraft_id
WHERE f.is_demo = TRUE
ON CONFLICT (flight_id, aircraft_seat_id) DO NOTHING;
