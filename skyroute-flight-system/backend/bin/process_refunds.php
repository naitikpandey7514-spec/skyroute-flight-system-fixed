<?php
declare(strict_types=1);

// Completes simulated refunds whose demo processing time has passed. Schedule every minute:
//   * * * * * cd /path/to/backend && php bin/process_refunds.php >> storage/logs/refunds.log 2>&1
// Reads also run this sweep, so the schedule keeps statuses fresh when nobody is browsing.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require __DIR__ . '/../src/bootstrap.php';

use SkyRoute\Services\RefundService;

$completed = RefundService::completeDue();
echo '[' . gmdate('c') . "] completed {$completed} simulated refund(s)\n";
