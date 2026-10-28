<?php
declare(strict_types=1);

// Front controller: every API request enters here.
require __DIR__ . '/../src/bootstrap.php';

use SkyRoute\Core\Config;
use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;

ini_set('display_errors', Config::get('debug') ? '1' : '0');
error_reporting(E_ALL);

header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
if (Config::get('session.secure')) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$allowed = (array) Config::get('cors_origins', []);
$originAllowed = $origin !== '' && in_array($origin, $allowed, true);

// CORS: only configured frontend origins, with credentials for cookie sessions.
if ($originAllowed) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Accept, X-Requested-With, X-CSRF-Token');
    header('Vary: Origin');
}
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
// Defence in depth against cross-site requests: unsafe methods from an unknown origin are rejected.
if ($origin !== '' && !$originAllowed && !in_array($method, ['GET', 'HEAD'], true)) {
    Response::error('origin_not_allowed', 'Request origin is not allowed.', 403);
}

try {
    $request = Request::capture();
    $router = require SKYROUTE_ROOT . '/routes/api.php';
    $router->dispatch($request);
} catch (HttpException $e) {
    Response::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
} catch (Throwable $e) {
    error_log('[api] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    Response::error('server_error', Config::get('debug') ? $e->getMessage() : 'An unexpected error occurred.', 500);
}
