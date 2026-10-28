<?php
declare(strict_types=1);

// Verifies the seeded dataset against business rules. Exit code 0 = all checks pass.
// Usage (from /backend): php bin/verify_seed.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require __DIR__ . '/../src/bootstrap.php';

use SkyRoute\Core\Database;

$pdo = Database::connection();
$failures = 0;

$check = function (string $label, bool $ok, string $detail = '') use (&$failures): void {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . ($detail !== '' ? " — {$detail}" : '') . "\n";
    if (!$ok) {
        $failures++;
    }
};

$scalar = fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();

// 1. Reference data volume
$airports = $scalar("SELECT COUNT(*) FROM airports WHERE is_active");
$check('At least 25 active airports', $airports >= 25, "found {$airports}");

$demoFlights = $scalar("SELECT COUNT(*) FROM flights WHERE is_demo");
$check('At least 30 demo flights', $demoFlights >= 30, "found {$demoFlights}");

$nonDemo = $scalar("SELECT COUNT(*) FROM flights WHERE NOT is_demo");
$check('All seeded flights are labelled demo', $nonDemo === 0, "non-demo rows: {$nonDemo}");

// 2. Aircraft capacity matches the cabin layouts
$mismatch = $scalar("
    SELECT COUNT(*) FROM aircraft a
    WHERE a.total_seats <> COALESCE((SELECT SUM(c.seat_count) FROM aircraft_cabins c WHERE c.aircraft_id = a.id), 0)
");
$check('Aircraft total_seats equals sum of cabin seat counts', $mismatch === 0, "mismatched aircraft: {$mismatch}");

$seatRows = $scalar("SELECT COUNT(*) FROM aircraft_seats");
$cabinSeats = $scalar("SELECT COALESCE(SUM(seat_count), 0) FROM aircraft_cabins");
$check('Generated seat rows match cabin seat counts', $seatRows === $cabinSeats, "seats {$seatRows} vs cabins {$cabinSeats}");

// 3. Every flight is on an active aircraft (maintenance blocks must not carry flights)
$maintenanceFlights = $scalar("
    SELECT COUNT(*) FROM flights f JOIN aircraft a ON a.id = f.aircraft_id
    WHERE a.status <> 'active'
");
$check('No flights assigned to aircraft in maintenance or retired', $maintenanceFlights === 0,
    "conflicting flights: {$maintenanceFlights}");

// 4. No overlapping flights on the same aircraft
$overlaps = $scalar("
    SELECT COUNT(*) FROM flights f1
    JOIN flights f2 ON f1.aircraft_id = f2.aircraft_id AND f1.id < f2.id
     AND f1.departure_at < f2.arrival_at AND f2.departure_at < f1.arrival_at
    WHERE f1.aircraft_id IS NOT NULL
");
$check('No aircraft is double-assigned to overlapping flights', $overlaps === 0, "overlaps: {$overlaps}");

// 5. Every cabin on an aircraft has one fare per flight, with matching capacity
$missingFares = $scalar("
    SELECT COUNT(*) FROM flights f
    JOIN aircraft_cabins c ON c.aircraft_id = f.aircraft_id
    WHERE f.is_demo AND NOT EXISTS (
        SELECT 1 FROM flight_fares ff WHERE ff.flight_id = f.id AND ff.cabin_class = c.cabin_class
    )
");
$check('Every demo flight has a fare for every cabin on its aircraft', $missingFares === 0,
    "missing fares: {$missingFares}");

$capacityMismatch = $scalar("
    SELECT COUNT(*) FROM flight_fares ff
    JOIN flights f ON f.id = ff.flight_id
    JOIN aircraft_cabins c ON c.aircraft_id = f.aircraft_id AND c.cabin_class = ff.cabin_class
    WHERE ff.seat_capacity <> c.seat_count
");
$check('Fare seat capacity equals cabin seat count', $capacityMismatch === 0,
    "mismatched fares: {$capacityMismatch}");

// 6. Seat inventory exists for every demo flight and matches the aircraft seat map
$seatInventoryMismatch = $scalar("
    SELECT COUNT(*) FROM flights f
    WHERE f.is_demo AND f.aircraft_id IS NOT NULL AND
          (SELECT COUNT(*) FROM flight_seats fs WHERE fs.flight_id = f.id)
          <> (SELECT COUNT(*) FROM aircraft_seats s WHERE s.aircraft_id = f.aircraft_id)
");
$check('Each demo flight has one inventory row per aircraft seat', $seatInventoryMismatch === 0,
    "flights with mismatched inventory: {$seatInventoryMismatch}");

// 7. Prices are positive and stored in INR
$badPrice = $scalar("SELECT COUNT(*) FROM flight_fares WHERE base_fare <= 0 OR currency <> 'INR'");
$check('All fares are positive and in INR', $badPrice === 0, "invalid fares: {$badPrice}");

// 8. Sample route output for manual review
echo "\nSample demo flights (first 5 by departure):\n";
$rows = $pdo->query("
    SELECT al.code || ' ' || f.flight_number AS flight,
           o.iata_code AS origin, d.iata_code AS dest,
           to_char(f.departure_at AT TIME ZONE o.time_zone, 'YYYY-MM-DD HH24:MI') AS local_departure,
           f.status
    FROM flights f
    JOIN airlines al ON al.id = f.airline_id
    JOIN airports o ON o.id = f.origin_airport_id
    JOIN airports d ON d.id = f.destination_airport_id
    ORDER BY f.departure_at LIMIT 5
")->fetchAll();
foreach ($rows as $r) {
    echo sprintf("  %-10s %s -> %s  %s  [%s]\n", $r['flight'], $r['origin'], $r['dest'], $r['local_departure'], $r['status']);
}

echo "\n" . ($failures === 0 ? 'All checks passed.' : "{$failures} check(s) failed.") . "\n";
exit($failures === 0 ? 0 : 1);
