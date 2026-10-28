<?php
declare(strict_types=1);

// Production configuration check. Run on the server before going live:
//   php bin/check_config.php
// Exit code 1 means a blocking problem was found.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require __DIR__ . '/../src/bootstrap.php';

use SkyRoute\Core\Config;
use SkyRoute\Core\Env;

$results = [];
$add = function (string $level, string $label, string $detail = '') use (&$results) {
    $results[] = [$level, $label, $detail];
};

$env = Env::get('APP_ENV', 'production');
$key = (string) Config::get('app_key', '');
$dbPass = (string) Env::get('DB_PASSWORD', '');
$frontend = (string) Config::get('frontend_url', '');
$origins = (array) Config::get('cors_origins', []);

if ($env === 'production') {
    $add(Config::get('debug') ? 'FAIL' : 'PASS', 'APP_DEBUG is off', 'Debug output leaks internal details.');
    $add(Config::get('session.secure') ? 'PASS' : 'FAIL', 'Session cookies are Secure', 'Requires HTTPS.');
    $add(str_starts_with($frontend, 'https://') ? 'PASS' : 'FAIL', 'FRONTEND_URL uses HTTPS', $frontend);
    $add(strlen($dbPass) >= 16 && $dbPass !== 'change-me' ? 'PASS' : 'FAIL', 'Database password is set and strong', 'Use at least 16 characters.');
}
$add(strlen($key) >= 32 && !str_contains($key, 'change-me') ? 'PASS' : 'FAIL', 'APP_KEY is a long random secret', 'Generate with: openssl rand -hex 32');
$add(in_array('*', $origins, true) ? 'FAIL' : 'PASS', 'CORS is an allowlist (no wildcard)');
$add($origins === [] ? 'WARN' : 'PASS', 'CORS origins configured', implode(', ', $origins) ?: 'none');
$add(Env::get('DB_SSLMODE', 'prefer') === 'require' || Env::get('DB_SSLMODE') === 'verify-full' ? 'PASS' : 'WARN', 'Database connection uses TLS', 'Set DB_SSLMODE=require for managed PostgreSQL.');
$add(Config::get('payment.mode') === 'demo' ? 'WARN' : 'PASS', 'Payment mode', 'Demo payments only. No real gateway is configured.');
$add(Env::get('AI_API_KEY') && Env::get('AI_PROVIDER') === 'none' ? 'WARN' : 'PASS', 'AI key matches provider setting');

// Secrets must never be exposed to the browser build.
$frontendEnv = SKYROUTE_ROOT . '/../frontend';
foreach (['.env', '.env.local', '.env.production'] as $file) {
    $path = $frontendEnv . '/' . $file;
    if (is_file($path)) {
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^VITE_\w*(KEY|SECRET|PASSWORD|TOKEN)\w*=/i', trim($line))) {
                $add('FAIL', 'Frontend env exposes a secret', "{$file}: " . explode('=', $line)[0]);
            }
        }
    }
}

$fail = 0;
foreach ($results as [$level, $label, $detail]) {
    if ($level === 'FAIL') {
        $fail++;
    }
    echo str_pad("[{$level}]", 7) . $label . ($detail !== '' ? " — {$detail}" : '') . "\n";
}
echo "\n" . ($fail === 0 ? 'No blocking problems found.' : "{$fail} blocking problem(s). Fix before going live.") . "\n";
exit($fail === 0 ? 0 : 1);
