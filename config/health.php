<?php

return [
    'queue_required' => (bool) env('HEALTH_REQUIRE_QUEUE', false),
    'queue_max_pending' => (int) env('HEALTH_QUEUE_MAX_PENDING', 1000),
    'etims_queue_max_pending' => (int) env('HEALTH_ETIMS_QUEUE_MAX_PENDING', 500),
    'etims_queue_max_age_seconds' => (int) env('HEALTH_ETIMS_QUEUE_MAX_AGE_SECONDS', 300),
    'failed_jobs_max' => (int) env('HEALTH_FAILED_JOBS_MAX', 25),
    'worker_heartbeat_stale_after_seconds' => (int) env('HEALTH_WORKER_STALE_AFTER_SECONDS', 180),
    'scheduler_heartbeat_stale_after_seconds' => (int) env('HEALTH_SCHEDULER_STALE_AFTER_SECONDS', 150),
    'mpesa_probe_enabled' => (bool) env('HEALTH_PROBE_MPESA', true),
    'digitax_probe_enabled' => (bool) env('HEALTH_PROBE_DIGITAX', true),
    'alert_channel' => env('HEALTH_ALERT_CHANNEL', 'slack'),
];
