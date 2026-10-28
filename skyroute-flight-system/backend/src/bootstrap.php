<?php
declare(strict_types=1);

if (!defined('SKYROUTE_ROOT')) {
    define('SKYROUTE_ROOT', dirname(__DIR__));
}

// Prefer Composer's autoloader when installed; otherwise fall back to a minimal PSR-4 loader.
if (is_file(SKYROUTE_ROOT . '/vendor/autoload.php')) {
    require SKYROUTE_ROOT . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'SkyRoute\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
}

SkyRoute\Core\Env::load(SKYROUTE_ROOT . '/.env');
