<?php
declare(strict_types=1);

namespace SkyRoute\Core;

use RuntimeException;

/** Expected, client-safe error. Messages here are shown to the caller. */
final class HttpException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = []
    ) {
        parent::__construct($message);
    }

    /** Throws a 422 response listing field-level errors. */
    public static function validation(array $fields): never
    {
        throw new self(422, 'validation_failed', 'Please correct the highlighted fields.', ['fields' => $fields]);
    }
}
