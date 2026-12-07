<?php

use App\Services\Etims\TenantDigitaxCredentialResolver;

return [
    'base_url' => env('DIGITAX_BASE_URL', 'https://api.digitax.tech/ke/v2'),
    'base_urls' => [
        'test' => env('DIGITAX_TEST_BASE_URL'),
        'live' => env('DIGITAX_LIVE_BASE_URL'),
    ],
    'offline_url' => env('DIGITAX_OFFLINE_URL', 'https://receipt.dg.tax/r'),
    'timeout' => (int) env('DIGITAX_TIMEOUT', 20),
    'connect_timeout' => (int) env('DIGITAX_CONNECT_TIMEOUT', 5),
    'retries' => (int) env('DIGITAX_RETRIES', 2),
    'retry_sleep_ms' => (int) env('DIGITAX_RETRY_SLEEP_MS', 500),
    'max_per_min' => max(1, (int) env('DIGITAX_MAX_PER_MIN', 60)),
    'replay_max_attempts' => max(1, (int) env('DIGITAX_REPLAY_MAX_ATTEMPTS', 5)),
    'replay_interval_minutes' => max(1, (int) env('DIGITAX_REPLAY_INTERVAL_MINUTES', 15)),
    'log_channel' => env('DIGITAX_LOG_CHANNEL'),
    'log_failed_payloads' => (bool) env('DIGITAX_LOG_FAILED_PAYLOADS', false),
    'resolver' => TenantDigitaxCredentialResolver::class,
    // This app reads encrypted credentials from tenants directly and has no RabbitMQ config mirror.
    'run_migrations' => false,
];
