<?php
declare(strict_types=1);

namespace SkyRoute\Services;

/** Password strength rules and hashing. Passwords are never stored or logged in plaintext. */
final class PasswordPolicy
{
    private const COMMON = [
        'password', 'password123', 'password1', '12345678', '123456789', 'qwerty123',
        'letmein123', 'welcome123', 'skyroute123', 'iloveyou', 'admin12345',
    ];

    public static function errors(string $password, string $email = ''): array
    {
        $errors = [];
        $length = strlen($password);
        if ($length < 10) {
            $errors[] = 'Password must be at least 10 characters.';
        }
        if ($length > 128) {
            $errors[] = 'Password must be at most 128 characters.';
        }
        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = 'Password must include a lowercase letter.';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Password must include an uppercase letter.';
        }
        if (!preg_match('/[0-9]/', $password)) {
            $errors[] = 'Password must include a number.';
        }
        $lower = strtolower($password);
        foreach (self::COMMON as $common) {
            if (str_contains($lower, $common)) {
                $errors[] = 'Password is too common. Choose something less predictable.';
                break;
            }
        }
        if ($email !== '') {
            $local = strtolower(strstr($email, '@', true) ?: '');
            if (strlen($local) >= 4 && str_contains($lower, $local)) {
                $errors[] = 'Password must not contain your email name.';
            }
        }
        return $errors;
    }

    public static function algorithm(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, self::algorithm());
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm());
    }

    /** Used to keep login timing similar when the email does not exist. */
    public static function dummyHash(): string
    {
        static $hash = null;
        $hash ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
        return $hash;
    }
}
