<?php
declare(strict_types=1);

// Runs the unit tests in backend/tests/Unit. No database or network is needed.
//   php bin/test.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../tests/Unit/TestCase.php';
foreach (glob(__DIR__ . '/../tests/Unit/*Test.php') ?: [] as $file) {
    require_once $file;
}

$passed = 0;
$failed = 0;
foreach (get_declared_classes() as $class) {
    if (!is_subclass_of($class, \SkyRoute\Tests\Unit\TestCase::class)) {
        continue;
    }
    $instance = new $class();
    foreach (get_class_methods($instance) as $method) {
        if (!str_starts_with($method, 'test')) {
            continue;
        }
        try {
            $instance->$method();
            $passed++;
            echo "PASS {$class}::{$method}\n";
        } catch (\Throwable $e) {
            $failed++;
            echo "FAIL {$class}::{$method}: " . $e->getMessage() . "\n";
        }
    }
}
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
