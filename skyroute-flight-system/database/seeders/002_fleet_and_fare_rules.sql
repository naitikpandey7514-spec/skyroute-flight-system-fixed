-- Seed: demo airlines, aircraft, cabin layouts, seat maps, and fare classes.
-- Airline names and aircraft registrations are FICTIONAL DEMO RECORDS. They must not be
-- presented as real carriers or real airframes. Codes X1-X3 and VT-DM01..14 are placeholders.
INSERT INTO airlines (code, name, is_demo) VALUES
    ('X1', 'Demo Air Bharat', TRUE),
    ('X2', 'Demo Skyline Airways', TRUE),
    ('X3', 'Demo Global Wings', TRUE)
ON CONFLICT (code) DO NOTHING;

-- total_seats must equal the sum of cabin seat_count values; scripts/verify_seed.php checks this.
INSERT INTO aircraft (registration, manufacturer, model, total_seats, status, last_maintenance_on, next_maintenance_due) VALUES
    ('VT-DM01', 'Airbus',  'A320neo',    154, 'active', '2026-08-10', '2027-02-10'),
    ('VT-DM02', 'Airbus',  'A320neo',    154, 'active', '2026-07-22', '2027-01-22'),
    ('VT-DM03', 'Airbus',  'A320neo',    154, 'active', '2026-09-01', '2027-03-01'),
    ('VT-DM04', 'Airbus',  'A320neo',    154, 'active', '2026-06-15', '2026-12-15'),
    ('VT-DM05', 'Airbus',  'A321neo',    178, 'active', '2026-08-30', '2027-02-28'),
    ('VT-DM06', 'Airbus',  'A321neo',    178, 'active', '2026-09-12', '2027-03-12'),
    ('VT-DM07', 'Airbus',  'A321neo',    178, 'active', '2026-07-05', '2027-01-05'),
    ('VT-DM08', 'Airbus',  'A321neo',    178, 'active', '2026-10-01', '2027-04-01'),
    ('VT-DM09', 'Airbus',  'A321neo',    178, 'active', '2026-08-18', '2027-02-18'),
    ('VT-DM10', 'Boeing',  'B737-800',   138, 'active', '2026-09-20', '2027-03-20'),
    ('VT-DM11', 'Boeing',  'B737-800',   138, 'active', '2026-06-28', '2026-12-28'),
    ('VT-DM12', 'Boeing',  'B737-800',   138, 'active', '2026-10-05', '2027-01-05'),
    ('VT-DM13', 'Boeing',  'B737-800',   138, 'active', '2026-08-02', '2027-02-02'),
    ('VT-DM14', 'ATR',     'ATR 72-600',  72, 'active', '2026-09-08', '2027-03-08'),
    -- Spare aircraft in a maintenance block. It has no assigned flights, so it demonstrates the Phase 8 conflict rule.
    ('VT-DM15', 'Boeing',  'B737-800',   138, 'maintenance', '2026-10-05', '2026-11-05')
ON CONFLICT (registration) DO NOTHING;

-- Cabin layouts per model. Seat rows and letters follow the layout string.
WITH layouts (model, cabin_class, first_row, last_row, seat_layout, exit_rows) AS (VALUES
    ('A320neo',    'business',  1, 4, 'AB CD',  '{}'::smallint[]),
    ('A320neo',    'economy',  10, 32, 'ABC DEF', ARRAY[12, 13]::smallint[]),
    ('A321neo',    'business',  1, 4, 'AB CD',  '{}'::smallint[]),
    ('A321neo',    'economy',  10, 36, 'ABC DEF', ARRAY[12, 13]::smallint[]),
    ('B737-800',   'business',  1, 3, 'AB CD',  '{}'::smallint[]),
    ('B737-800',   'economy',  10, 30, 'ABC DEF', ARRAY[12, 13]::smallint[]),
    ('ATR 72-600', 'economy',   1, 18, 'AB CD',  ARRAY[9]::smallint[])
)
INSERT INTO aircraft_cabins (aircraft_id, cabin_class, first_row, last_row, seat_layout, exit_rows)
SELECT a.id, l.cabin_class, l.first_row, l.last_row, l.seat_layout, l.exit_rows
FROM aircraft a
JOIN layouts l ON l.model = a.model
ON CONFLICT (aircraft_id, cabin_class) DO NOTHING;

-- Individual seats generated from each cabin layout.
-- Seat type: first and last letters are window, letters beside the aisle gap are aisle, others middle.
-- Exit rows carry an economy seat surcharge; other economy window and aisle seats carry a smaller one.
INSERT INTO aircraft_seats (aircraft_id, cabin_class, seat_row, seat_letter, seat_number, seat_type,
                            is_exit_row, is_extra_legroom, seat_surcharge)
SELECT x.aircraft_id, x.cabin_class, x.rn, x.letter, x.rn::text || x.letter, x.seat_type,
       x.is_exit, x.is_exit,
       CASE
           WHEN x.cabin_class = 'economy' AND x.is_exit THEN 650.00
           WHEN x.cabin_class = 'economy' AND x.seat_type <> 'middle' THEN 150.00
           ELSE 0.00
       END
FROM (
    SELECT c.aircraft_id, c.cabin_class, r.rn, SUBSTR(c.seat_layout, g.i, 1) AS letter,
           CASE
               WHEN g.i = 1 OR g.i = LENGTH(c.seat_layout) THEN 'window'
               WHEN (g.i < LENGTH(c.seat_layout) AND SUBSTR(c.seat_layout, g.i + 1, 1) = ' ')
                 OR (g.i > 1 AND SUBSTR(c.seat_layout, g.i - 1, 1) = ' ') THEN 'aisle'
               ELSE 'middle'
           END AS seat_type,
           (r.rn = ANY (c.exit_rows)) AS is_exit
    FROM aircraft_cabins c
    CROSS JOIN LATERAL generate_series(c.first_row::integer, c.last_row::integer) AS r(rn)
    CROSS JOIN LATERAL generate_series(1::integer, LENGTH(c.seat_layout)::integer) AS g(i)
    WHERE SUBSTR(c.seat_layout, g.i, 1) <> ' '
) x
ON CONFLICT (aircraft_id, seat_number) DO NOTHING;

-- Fare classes: one per cabin in this demo. Fee percentages are demo rules, not airline policy.
INSERT INTO fare_classes (code, cabin_class, name, baggage_kg, cabin_bag_kg, cancellation_fee_percent) VALUES
    ('ECONOMY',         'economy',         'Economy',         15, 7,  50.00),
    ('PREMIUM_ECONOMY', 'premium_economy', 'Premium Economy', 20, 7,  30.00),
    ('BUSINESS',        'business',        'Business',        30, 10, 15.00),
    ('FIRST',           'first',           'First Class',     40, 14,  0.00)
ON CONFLICT (cabin_class) DO NOTHING;

