# Demo Data Policy and Seed Reference

## Policy

Every flight, fare, seat map, airline, and aircraft in this database is **simulated demonstration data**.

- Airports are public reference data (IATA code, name, city, state, country). Coordinates are approximate and must be checked against an authoritative source before production use.
- Airlines `X1`, `X2`, and `X3` are **fictional** and carry `is_demo = TRUE`. They are not real carriers.
- Aircraft registrations `VT-DM01` to `VT-DM15` are **fictional** and do not correspond to real airframes.
- Flight times and durations are approximate demo values. They are not real operating schedules.
- Fares are generated from distance and are not real airline prices.
- No seat is ever held or booked by real people in seeded data. All seats start `available`.

## Seed files

| File | Contents |
|---|---|
| `database/seeders/001_airports.sql` | 25 airports (20 in India, 5 international) |
| `database/seeders/002_fleet_and_fare_rules.sql` | 3 demo airlines, 15 aircraft, cabin layouts, individual seats, 4 fare classes |
| `database/seeders/003_demo_flights.sql` | 15 recurring flight templates × 7 days = 105 demo flights, 26 Oct to 1 Nov 2026. Includes a second evening DEL to BOM flight (103) for reschedule demos. |
| `database/seeders/004_fares_and_seat_inventory.sql` | Per-cabin fares and per-flight seat inventory |

## Demo routes

| Flight | Route | Aircraft | Stops |
|---|---|---|---|
| X1 101 | DEL → BOM | A320neo | Non-stop |
| X1 102 | BOM → DEL | A320neo | Non-stop |
| X1 201 | DEL → BLR | A320neo | Non-stop |
| X2 301 | BLR → MAA | A320neo | Non-stop |
| X2 302 | HYD → CCU | A321neo | Non-stop |
| X2 401 | AMD → DEL | A321neo | Non-stop |
| X2 402 | COK → BOM | A321neo | Non-stop |
| X3 501 | GOI → DEL | A321neo | Non-stop |
| X3 502 | JAI → BOM | B737-800 | Non-stop |
| X3 601 | PNQ → DEL | B737-800 | Non-stop |
| X1 701 | DEL → DXB | B737-800 | Non-stop |
| X3 801 | BOM → SIN | B737-800 | Non-stop |
| X2 901 | DEL → LHR | A321neo | 1 stop (demo) |
| X1 1001 | IXZ → MAA | ATR 72-600 | Non-stop |

Each route has its own aircraft, so the dataset contains no overlapping assignments. Aircraft `VT-DM15` is in maintenance and carries no flights, to demonstrate the conflict rule added in Phase 8.

## Pricing model (demo)

- Base fare = great-circle distance × per-km rate + ₹1,200, scaled between 0.90 and 1.09 per flight and cabin.
- Per-km rates: Economy ₹3.80, Premium Economy ₹6.50, Business ₹11.00, First ₹16.00.
- Taxes and fees = 5% of base + ₹550. These are demo values and not statutory rates.

## Resetting demo data

Development only. This drops all data:

```bash
cd backend
psql "$DATABASE_URL" -c "DROP SCHEMA public CASCADE; CREATE SCHEMA public;"
php bin/migrate.php --seed
php bin/verify_seed.php
```

Never run a reset against a production database.
