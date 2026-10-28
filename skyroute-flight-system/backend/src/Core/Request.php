<?php
declare(strict_types=1);

namespace SkyRoute\Core;

final class Request
{
    private const MAX_BODY_BYTES = 65536;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly string $ip,
        private readonly string $rawBody,
        private readonly array $headers,
        private readonly array $cookies
    ) {
    }

    public static function capture(): self
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        // Support deployments under a sub-path: keep everything from the first "/api" segment.
        $apiPos = strpos($uri, '/api');
        if ($apiPos !== false) {
            $uri = substr($uri, $apiPos);
        }
        if ($uri !== '/' && str_ends_with($uri, '/')) {
            $uri = rtrim($uri, '/');
        }

        $body = file_get_contents('php://input') ?: '';
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'payload_too_large', 'Request body is too large.');
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $uri,
            $_GET,
            (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            $body,
            $headers,
            $_COOKIE
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function cookie(string $name): ?string
    {
        $value = $this->cookies[$name] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Decoded JSON body as an associative array. Empty body returns []. */
    public function json(): array
    {
        if (trim($this->rawBody) === '') {
            return [];
        }
        $data = json_decode($this->rawBody, true);
        if (!is_array($data)) {
            throw new HttpException(400, 'invalid_json', 'Request body must be a valid JSON object.');
        }
        return $data;
    }
}
