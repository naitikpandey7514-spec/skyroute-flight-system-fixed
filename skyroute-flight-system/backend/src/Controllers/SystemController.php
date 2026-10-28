<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use Throwable;

final class SystemController
{
    /** GET /api/health : confirms the API and the PostgreSQL connection are working. */
    public function health(Request $request, array $params): array
    {
        try {
            Database::connection()->query('SELECT 1');
        } catch (Throwable $e) {
            error_log('[health] ' . $e->getMessage());
            throw new HttpException(503, 'database_unavailable', 'The database is not reachable.');
        }

        return [
            'status' => 'ok',
            'database' => 'ok',
            'time' => gmdate('c'),
        ];
    }
}
