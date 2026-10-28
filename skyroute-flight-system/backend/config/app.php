<?php
declare(strict_types=1);

use SkyRoute\Core\Env;

// Central application configuration. Values come from environment variables only.
$origins = array_values(array_filter(array_map('trim', explode(',', (string) Env::get('CORS_ALLOWED_ORIGINS', '')))));

return [
    'env'          => Env::get('APP_ENV', 'production'),
    'debug'        => Env::bool('APP_DEBUG', false),
    'url'          => Env::get('APP_URL', 'http://localhost:8000'),
    'frontend_url' => Env::get('FRONTEND_URL', 'http://localhost:5173'),
    'cors_origins' => $origins,
    // Used to derive verification codes for e-tickets (HMAC). Must be long and secret in production.
    'app_key'      => Env::get('APP_KEY', ''),

    'session' => [
        'cookie'         => 'skyroute_session',
        // Must be true in production (HTTPS). Local HTTP development sets SESSION_SECURE=false.
        'secure'         => Env::bool('SESSION_SECURE', true),
        // Use "None" only when the frontend and API are on different sites (requires secure=true).
        'samesite'       => Env::get('SESSION_SAMESITE', 'Lax'),
        'idle_minutes'   => (int) Env::get('SESSION_IDLE_MINUTES', '120'),
        'absolute_days'  => (int) Env::get('SESSION_ABSOLUTE_DAYS', '7'),
    ],

    'booking' => [
        // Minutes a pending booking keeps its seats before automatic release.
        'hold_minutes' => (int) Env::get('BOOKING_HOLD_MINUTES', '15'),
        'max_passengers' => 9,
    ],

    'payment' => [
        'mode' => 'demo',
        'max_attempts' => 5,
    ],

    'cancellation' => [
        // No cancellation within this many minutes of the first departure.
        'cutoff_minutes' => 120,
        // Inside this many hours of departure, fares are non-refundable (demo rule). Seat charges are still refunded.
        'full_fee_within_hours' => 24,
        // Simulated refunds complete after this delay.
        'refund_delay_seconds' => (int) Env::get('REFUND_DELAY_SECONDS', '60'),
    ],

    'crew' => [
        'min_rest_hours' => 10,
        'max_duty_hours' => 13,
        'pre_duty_minutes' => 60,
        'post_duty_minutes' => 30,
    ],

    'reschedule' => [
        'cutoff_minutes' => 120,
    ],

    'ai' => [
        // none: rules-based assistant only. anthropic: requires AI_API_KEY (server-side only, never sent to the browser).
        'provider' => Env::get('AI_PROVIDER', 'none'),
        'api_key' => Env::get('AI_API_KEY', ''),
        'model' => Env::get('AI_MODEL', 'claude-haiku-5-5'),
        'timeout_seconds' => 20,
    ],

    'support' => [
        'sla_hours' => 24,
        'max_attachment_bytes' => 2097152,
        'max_attachments_per_ticket' => 5,
    ],

    'auth' => [
        'reset_token_minutes' => 30,
        'max_saved_passengers' => 9,
        'min_account_age' => 18,
    ],
];
