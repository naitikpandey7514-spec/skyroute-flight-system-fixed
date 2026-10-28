<?php
declare(strict_types=1);

namespace SkyRoute\Core;

use DateTimeImmutable;

/** Collects field-level validation errors and throws a 422 response when any are found. */
final class Validator
{
    private array $errors = [];

    public function __construct(private readonly array $input)
    {
    }

    /** Raw scalar value, untrimmed. Use for passwords. */
    public function raw(string $field): string
    {
        $value = $this->input[$field] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }

    public function text(string $field, int $min, int $max, bool $required = true, string $label = ''): string
    {
        $value = trim($this->raw($field));
        $label = $label !== '' ? $label : ucfirst(str_replace('_', ' ', $field));
        if ($value === '') {
            if ($required) {
                $this->fail($field, "{$label} is required.");
            }
            return '';
        }
        $length = mb_strlen($value);
        if ($length < $min) {
            $this->fail($field, "{$label} must be at least {$min} characters.");
        }
        if ($length > $max) {
            $this->fail($field, "{$label} must be at most {$max} characters.");
        }
        return $value;
    }

    public function pattern(string $field, string $value, string $regex, string $message): void
    {
        if ($value !== '' && preg_match($regex, $value) !== 1) {
            $this->fail($field, $message);
        }
    }

    public function email(string $field): string
    {
        $value = mb_strtolower(trim($this->raw($field)));
        if ($value === '') {
            $this->fail($field, 'Email address is required.');
            return '';
        }
        if (mb_strlen($value) > 190 || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->fail($field, 'Enter a valid email address.');
        }
        return $value;
    }

    /** Returns a YYYY-MM-DD string or null. */
    public function date(string $field, bool $required = true): ?string
    {
        $value = trim($this->raw($field));
        if ($value === '') {
            if ($required) {
                $this->fail($field, 'Date is required.');
            }
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $this->fail($field, 'Enter a valid date (YYYY-MM-DD).');
            return null;
        }
        return $value;
    }

    public function choice(string $field, array $allowed, ?string $default = null, bool $required = false): ?string
    {
        $value = trim($this->raw($field));
        if ($value === '') {
            if ($required) {
                $this->fail($field, 'Please select an option.');
            }
            return $default;
        }
        if (!in_array($value, $allowed, true)) {
            $this->fail($field, 'Please select a valid option.');
            return $default;
        }
        return $value;
    }

    public function bool(string $field): bool
    {
        return in_array(strtolower(trim($this->raw($field))), ['1', 'true', 'on', 'yes'], true)
            || ($this->input[$field] ?? null) === true;
    }

    public function fail(string $field, string $message): void
    {
        $this->errors[$field] ??= $message;
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function passes(): bool
    {
        return $this->errors === [];
    }

    public function validate(): void
    {
        if (!$this->passes()) {
            throw new HttpException(422, 'validation_failed', 'Please correct the highlighted fields.', [
                'fields' => $this->errors,
            ]);
        }
    }
}
