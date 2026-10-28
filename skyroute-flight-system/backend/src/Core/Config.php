<?php
declare(strict_types=1);

namespace SkyRoute\Core;

final class Config
{
    private static ?array $items = null;

    /** Read a dotted key such as "session.idle_minutes". */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$items === null) {
            self::$items = require SKYROUTE_ROOT . '/config/app.php';
        }
        $value = self::$items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }
}
