<?php
declare(strict_types=1);

// Releases seat holds for expired bookings. Schedule every minute, for example with cron:
//   * * * * * cd /path/to/backend && php bin/release_expired_holds.php >> storage/logs/holds.log 2>&1
// Requests also run this sweep, so the schedule is a safety net, not the only mechanism.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require __DIR__ . '/../src/bootstrap.php';

use SkyRoute\Services\SeatService;

$released = SeatService::releaseExpired();
echo '[' . gmdate('c') . "] released {$released} seat hold(s)\n";
