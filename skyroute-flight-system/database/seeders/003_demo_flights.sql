-- Seed: 15 recurring demo flight templates x 7 days = 105 flights (all is_demo = TRUE).
-- Times are LOCAL departure times at the origin, converted to UTC with the airport's time zone.
-- Durations are approximate demo values, not real operating schedules.
-- Each route has its own aircraft, so no aircraft is double-booked in this dataset.
WITH templates (flight_number, airline_code, aircraft_reg, origin, destination, dep_local, duration_min, stops) AS (VALUES
    ('101', 'X1', 'VT-DM01', 'DEL', 'BOM', TIME '06:10', 115, 0),
    ('102', 'X1', 'VT-DM02', 'BOM', 'DEL', TIME '08:00', 120, 0),
    ('201', 'X1', 'VT-DM03', 'DEL', 'BLR', TIME '07:30', 165, 0),
    ('301', 'X2', 'VT-DM04', 'BLR', 'MAA', TIME '09:15',  65, 0),
    ('302', 'X2', 'VT-DM05', 'HYD', 'CCU', TIME '10:40', 115, 0),
    ('401', 'X2', 'VT-DM06', 'AMD', 'DEL', TIME '11:20', 125, 0),
    ('402', 'X2', 'VT-DM07', 'COK', 'BOM', TIME '13:05', 105, 0),
    ('501', 'X3', 'VT-DM08', 'GOI', 'DEL', TIME '14:30', 165, 0),
    ('502', 'X3', 'VT-DM10', 'JAI', 'BOM', TIME '16:40', 110, 0),
    ('601', 'X3', 'VT-DM11', 'PNQ', 'DEL', TIME '17:55', 155, 0),
    ('701', 'X1', 'VT-DM12', 'DEL', 'DXB', TIME '09:30', 190, 0),
    ('801', 'X3', 'VT-DM13', 'BOM', 'SIN', TIME '22:30', 330, 0),
    ('901', 'X2', 'VT-DM09', 'DEL', 'LHR', TIME '01:30', 690, 1),
    ('1001','X1', 'VT-DM14', 'IXZ', 'MAA', TIME '08:15', 135, 0),
    -- Second evening DEL to BOM flight on VT-DM01 (no overlap with the morning flight). Gives reschedule options.
    ('103', 'X1', 'VT-DM01', 'DEL', 'BOM', TIME '18:00', 120, 0)
),
days AS (
    SELECT generate_series(DATE '2026-10-26', DATE '2026-11-01', INTERVAL '1 day')::date AS d
)
INSERT INTO flights (airline_id, flight_number, origin_airport_id, destination_airport_id, aircraft_id,
                     departure_at, arrival_at, stops, status, is_demo)
SELECT al.id, t.flight_number, o.id, de.id, ac.id,
       (d.d + t.dep_local) AT TIME ZONE o.time_zone,
       ((d.d + t.dep_local) AT TIME ZONE o.time_zone) + make_interval(mins => t.duration_min),
       t.stops, 'scheduled', TRUE
FROM templates t
CROSS JOIN days d
JOIN airlines al ON al.code = t.airline_code
JOIN airports o ON o.iata_code = t.origin
JOIN airports de ON de.iata_code = t.destination
JOIN aircraft ac ON ac.registration = t.aircraft_reg
ON CONFLICT (airline_id, flight_number, departure_at) DO NOTHING;
