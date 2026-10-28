<?php
declare(strict_types=1);

namespace SkyRoute\Tests\Unit;

final class AssertionFailed extends \RuntimeException
{
}

/** Minimal assertion helpers so the suite runs without Composer or PHPUnit. */
abstract class TestCase
{
    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed($message ?: 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    protected function assertNear(float $expected, float $actual, float $tolerance, string $message = ''): void
    {
        if (abs($expected - $actual) > $tolerance) {
            throw new AssertionFailed($message ?: "Expected about {$expected}, got {$actual}");
        }
    }

    protected function assertTrue(bool $value, string $message = ''): void
    {
        if (!$value) {
            throw new AssertionFailed($message ?: 'Expected true');
        }
    }

    protected function assertFalse(bool $value, string $message = ''): void
    {
        if ($value) {
            throw new AssertionFailed($message ?: 'Expected false');
        }
    }

    /** @param class-string<\Throwable> $class */
    protected function assertThrows(string $class, callable $fn, string $message = ''): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($e instanceof $class) {
                return;
            }
            throw new AssertionFailed("Expected {$class}, got " . $e::class . ': ' . $e->getMessage());
        }
        throw new AssertionFailed($message ?: "Expected {$class}, nothing was thrown");
    }
}
