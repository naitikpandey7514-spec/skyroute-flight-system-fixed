<?php
declare(strict_types=1);

namespace SkyRoute\Core;

use PDO;

/** Single shared PDO connection to PostgreSQL. All queries must use prepared statements. */
final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
                Env::get('DB_HOST', '127.0.0.1'),
                Env::get('DB_PORT', '5432'),
                Env::get('DB_DATABASE', 'skyroute'),
                Env::get('DB_SSLMODE', 'prefer')
            );
            self::$pdo = new PDO($dsn, Env::get('DB_USERNAME', '') ?? '', Env::get('DB_PASSWORD', '') ?? '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            self::$pdo->exec("SET TIME ZONE 'UTC'");
        }
        return self::$pdo;
    }

    /**
     * PDO pgsql returns PostgreSQL booleans as 't' / 'f' strings.
     * Always convert them with this helper; never rely on PHP truthiness.
     */
    public static function toBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
