<?php

namespace App\Console\Commands;

use App\Jobs\HealthQueueHeartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RecordHealthHeartbeat extends Command
{
    protected $signature = 'health:heartbeat';

    protected $description = 'Record scheduler activity and enqueue a worker heartbeat when queues are enabled.';

    public function handle(): int
    {
        Cache::put('health.scheduler.last_ran_at', now()->timestamp, now()->addMinutes(10));

        if (config('queue.default') === 'sync') {
            return self::SUCCESS;
        }

        $token = (string) Str::uuid();
        if (! Cache::add('health.queue.pending_token', $token, now()->addMinutes(3))) {
            return self::SUCCESS;
        }

        try {
            HealthQueueHeartbeat::dispatch($token);
        } catch (\Throwable $exception) {
            Cache::forget('health.queue.pending_token');
            Log::warning('Could not enqueue the health worker heartbeat.', [
                'exception' => $exception::class,
            ]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
