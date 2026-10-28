<?php
declare(strict_types=1);

namespace SkyRoute\Core;

final class Response
{
    /** Send a JSON success envelope: { "data": ... } and terminate. */
    public static function json(mixed $data, int $status = 200, array $meta = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        $payload = ['data' => $data];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }

    /** Send a JSON error envelope: { "error": { "code", "message", "details" } } and terminate. */
    public static function error(string $code, string $message, int $status, array $details = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(
            ['error' => ['code' => $code, 'message' => $message, 'details' => $details]],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        exit;
    }

    /** Send a binary file as an attachment and terminate. */
    public static function binary(string $body, string $contentType, string $filename): never
    {
        http_response_code(200);
        header('Content-Type: ' . $contentType);
        header('Content-Length: ' . strlen($body));
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $body;
        exit;
    }
}
