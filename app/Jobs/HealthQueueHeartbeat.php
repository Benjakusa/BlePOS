<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class HealthQueueHeartbeat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly string $token) {}

    public function handle(): void
    {
        Cache::put('health.queue.last_processed_at', now()->timestamp, now()->addMinutes(5));

        if (Cache::get('health.queue.pending_token') === $this->token) {
            Cache::forget('health.queue.pending_token');
        }
    }

    public function failed(?\Throwable $exception): void
    {
        if (Cache::get('health.queue.pending_token') === $this->token) {
            Cache::forget('health.queue.pending_token');
        }
    }
}
