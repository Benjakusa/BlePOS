<?php

namespace App\Services;

use App\Models\PlatformBackupRun;
use App\Models\PlatformHealthProbe;
use App\Models\PlatformRestoreRequest;
use App\Models\PlatformUser;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

class InfrastructureService
{
    /**
     * Run real-time probe against the active database.
     *
     * @return array{subsystem: string, status: string, latency_ms: float, details: array<string, mixed>}
     */
    public function probeDatabase(): array
    {
        $start = microtime(true);
        $status = 'healthy';
        $details = [];

        try {
            DB::select('SELECT 1');
            $latency = round((microtime(true) - $start) * 1000, 2);

            $connection = DB::getDefaultConnection();
            $driver = config("database.connections.{$connection}.driver");

            $details = [
                'driver' => $driver,
                'ping' => 'OK',
            ];

            if ($latency > 250) {
                $status = 'degraded';
            }
        } catch (\Throwable $e) {
            $latency = round((microtime(true) - $start) * 1000, 2);
            $status = 'unhealthy';
            $details = ['error' => 'database_query_failed'];
        }

        return [
            'subsystem' => 'database',
            'status' => $status,
            'latency_ms' => $latency,
            'details' => $details,
        ];
    }

    /**
     * Run real-time probe against the application cache.
     *
     * @return array{subsystem: string, status: string, latency_ms: float, details: array<string, mixed>}
     */
    public function probeCache(): array
    {
        $start = microtime(true);
        $status = 'healthy';
        $details = [];

        $probeKey = 'platform_probe_'.Str::random(24);
        $verified = false;
        try {
            Cache::put($probeKey, 'alive', 10);
            $verified = Cache::get($probeKey) === 'alive';
            $latency = round((microtime(true) - $start) * 1000, 2);
            $details = [
                'store' => config('cache.default'),
                'read_write' => $verified ? 'OK' : 'FAIL',
            ];

            if (! $verified) {
                $status = 'unhealthy';
            } elseif ($latency > 200) {
                $status = 'degraded';
            }
        } catch (\Throwable) {
            $latency = round((microtime(true) - $start) * 1000, 2);
            $status = 'unhealthy';
            $details = ['error' => 'cache_operation_failed'];
        } finally {
            try {
                Cache::forget($probeKey);
            } catch (\Throwable) {
                $status = 'unhealthy';
                $details['cleanup'] = 'failed';
            }
        }

        return [
            'subsystem' => 'cache',
            'status' => $status,
            'latency_ms' => $latency,
            'details' => $details,
        ];
    }

    /**
     * Run real-time probe on storage disk filesystem.
     *
     * @return array{subsystem: string, status: string, latency_ms: float, details: array<string, mixed>}
     */
    public function probeStorage(): array
    {
        $start = microtime(true);
        $status = 'healthy';
        $details = [];

        $diskName = (string) config('filesystems.default');
        $path = '.health-checks/'.Str::uuid().'.tmp';
        $disk = null;
        $writeAttempted = false;
        try {
            $disk = Storage::disk($diskName);
            $payload = Str::random(48);
            $writeAttempted = true;
            $written = $disk->put($path, $payload);
            $readBack = $written ? $disk->get($path) : null;
            if (! $written || ! is_string($readBack) || ! hash_equals($payload, $readBack)) {
                throw new \RuntimeException('Storage read/write verification failed.');
            }

            $diskConfig = config("filesystems.disks.{$diskName}", []);
            $root = ($diskConfig['driver'] ?? null) === 'local' ? ($diskConfig['root'] ?? null) : null;
            $freeSpaceBytes = $root && is_dir($root) ? (@disk_free_space($root) ?: 0) : 0;
            $totalSpaceBytes = $root && is_dir($root) ? (@disk_total_space($root) ?: 0) : 0;
            $latency = round((microtime(true) - $start) * 1000, 2);

            $details = [
                'disk' => $diskName,
                'read_write' => 'OK',
                'free_gb' => round($freeSpaceBytes / 1073741824, 2),
                'total_gb' => round($totalSpaceBytes / 1073741824, 2),
            ];

            if ($totalSpaceBytes > 0 && ($freeSpaceBytes / $totalSpaceBytes) < 0.05) {
                $status = 'degraded';
            }
        } catch (\Throwable) {
            $latency = round((microtime(true) - $start) * 1000, 2);
            $status = 'unhealthy';
            $details = ['error' => 'storage_operation_failed'];
        } finally {
            if ($writeAttempted && $disk !== null) {
                try {
                    if (! $disk->delete($path)) {
                        $status = 'unhealthy';
                        $details['cleanup'] = 'failed';
                    }
                } catch (\Throwable) {
                    $status = 'unhealthy';
                    $details['cleanup'] = 'failed';
                }
            }
        }

        return [
            'subsystem' => 'storage',
            'status' => $status,
            'latency_ms' => $latency,
            'details' => $details,
        ];
    }

    /**
     * Run real-time probe on queue subsystem.
     *
     * @return array{subsystem: string, status: string, latency_ms: float, details: array<string, mixed>}
     */
    public function probeQueues(): array
    {
        $start = microtime(true);
        $status = 'healthy';
        $details = [];

        try {
            $failedLimit = (int) config('health.failed_jobs_max', 25);
            $failedCount = DB::table('failed_jobs')->limit($failedLimit + 1)->get(['id'])->count();
            $pendingCount = Queue::size();
            $etimsPendingCount = Queue::size('etims');
            $queueConnection = Queue::connection();
            $etimsOldestCreatedAt = method_exists($queueConnection, 'creationTimeOfOldestPendingJob')
                ? $queueConnection->creationTimeOfOldestPendingJob('etims')
                : null;
            $etimsOldestAge = $etimsOldestCreatedAt ? max(0, now()->timestamp - (int) $etimsOldestCreatedAt) : 0;
            $connection = config('queue.default');

            $latency = round((microtime(true) - $start) * 1000, 2);

            $details = [
                'connection' => $connection,
                'failed_jobs_count' => $failedCount,
                'pending_jobs_count' => $pendingCount,
                'etims_queue' => [
                    'pending_jobs_count' => $etimsPendingCount,
                    'oldest_pending_age_seconds' => $etimsOldestAge,
                ],
            ];

            if ($connection === 'sync') {
                $details['worker_status'] = 'not_required';
            } else {
                $lastProcessedAt = Cache::get('health.queue.last_processed_at');
                $schedulerAt = Cache::get('health.scheduler.last_ran_at');
                $staleAfter = (int) config('health.worker_heartbeat_stale_after_seconds', 180);
                $workerAge = $lastProcessedAt ? now()->timestamp - (int) $lastProcessedAt : null;
                $details['worker_status'] = $workerAge !== null && $workerAge <= $staleAfter ? 'active' : 'stale';
                $details['worker_heartbeat_age_seconds'] = $workerAge;

                if ($workerAge !== null && $workerAge > $staleAfter) {
                    $status = 'unhealthy';
                } elseif ($workerAge === null && $schedulerAt && (now()->timestamp - (int) $schedulerAt) <= $staleAfter) {
                    $status = 'degraded';
                } elseif ($workerAge === null) {
                    $status = 'degraded';
                }
            }

            if ($status !== 'unhealthy' && ($failedCount > $failedLimit || $pendingCount > (int) config('health.queue_max_pending', 1000))) {
                $status = 'degraded';
            }
            if ($status !== 'unhealthy' && (
                $etimsPendingCount > (int) config('health.etims_queue_max_pending', 500)
                || $etimsOldestAge > (int) config('health.etims_queue_max_age_seconds', 300)
            )) {
                $status = 'degraded';
            }
        } catch (\Throwable) {
            $latency = round((microtime(true) - $start) * 1000, 2);
            $status = 'unhealthy';
            $details = ['error' => 'queue_probe_failed'];
        }

        return [
            'subsystem' => 'queues',
            'status' => $status,
            'latency_ms' => $latency,
            'details' => $details,
        ];
    }

    /** Check whether the Laravel scheduler heartbeat is recent. */
    public function probeScheduler(): array
    {
        $start = microtime(true);

        try {
            $lastRunAt = Cache::get('health.scheduler.last_ran_at');
            $age = $lastRunAt ? now()->timestamp - (int) $lastRunAt : null;
            $staleAfter = (int) config('health.scheduler_heartbeat_stale_after_seconds', 150);
            $status = $age !== null && $age <= $staleAfter ? 'healthy' : 'unhealthy';

            return [
                'subsystem' => 'scheduler',
                'status' => $status,
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'details' => [
                    'heartbeat_age_seconds' => $age,
                    'stale_after_seconds' => $staleAfter,
                ],
            ];
        } catch (\Throwable) {
            return [
                'subsystem' => 'scheduler',
                'status' => 'unhealthy',
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'details' => ['error' => 'scheduler_heartbeat_unavailable'],
            ];
        }
    }

    /** Check M-Pesa endpoint reachability without authenticating or creating a transaction. */
    public function probeMpesaEndpoint(): array
    {
        $start = microtime(true);
        if (! config('health.mpesa_probe_enabled', true)) {
            return [
                'subsystem' => 'mpesa_endpoint',
                'status' => 'not_configured',
                'latency_ms' => 0,
                'details' => ['probe' => 'disabled'],
            ];
        }

        $sandbox = (bool) config('services.mpesa.sandbox_mode', true);
        $url = (string) config($sandbox ? 'services.mpesa.sandbox_base_url' : 'services.mpesa.production_base_url', '');
        if ($url === '') {
            return [
                'subsystem' => 'mpesa_endpoint',
                'status' => 'not_configured',
                'latency_ms' => 0,
                'details' => ['probe' => 'no_endpoint_configured'],
            ];
        }

        try {
            $response = Http::timeout(3)->acceptJson()->get($url);
            $reachable = $response->status() < 500;

            return [
                'subsystem' => 'mpesa_endpoint',
                'status' => $reachable ? 'healthy' : 'degraded',
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'details' => [
                    'environment' => $sandbox ? 'sandbox' : 'production',
                    'http_status' => $response->status(),
                    'connectivity' => $reachable ? 'reachable' : 'server_error',
                ],
            ];
        } catch (\Throwable) {
            return [
                'subsystem' => 'mpesa_endpoint',
                'status' => 'degraded',
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'details' => ['connectivity' => 'unavailable'],
            ];
        }
    }

    /** Public readiness checks intentionally expose statuses only, never diagnostic details. */
    public function readinessChecks(): array
    {
        $checks = [
            'database' => $this->probeDatabase(),
            'cache' => $this->probeCache(),
            'storage' => $this->probeStorage(),
        ];

        if (config('health.queue_required', false)) {
            $checks['queues'] = $this->probeQueues();
        }

        return [
            'checks' => collect($checks)->map(fn (array $check): array => [
                'status' => $check['status'],
                'latency_ms' => $check['latency_ms'],
            ])->all(),
        ];
    }

    /** Alert when production backup artifacts or sandbox restore drills are stale. */
    public function probeRecoveryReadiness(): array
    {
        $start = microtime(true);
        try {
            $latestBackup = PlatformBackupRun::query()->where('status', 'verified')->latest('completed_at')->first();
            $latestRestore = PlatformRestoreRequest::query()->where('status', 'test_restored')->latest('executed_at')->first();
            $backupAgeHours = $latestBackup?->completed_at?->diffInHours(now());
            $restoreAgeDays = $latestRestore?->executed_at?->diffInDays(now());
            $status = 'healthy';
            $warnings = [];

            if ($backupAgeHours === null || $backupAgeHours > 24) {
                $status = 'degraded';
                $warnings[] = $latestBackup ? 'latest_backup_is_older_than_24_hours' : 'no_verified_backup_exists';
            }
            if ($restoreAgeDays === null || $restoreAgeDays > 30) {
                $status = 'degraded';
                $warnings[] = $latestRestore ? 'restore_drill_is_older_than_30_days' : 'no_successful_restore_drill_exists';
            }

            return [
                'subsystem' => 'backup_recovery',
                'status' => $status,
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'details' => [
                    'latest_backup_at' => $latestBackup?->completed_at?->toIso8601String(),
                    'backup_age_hours' => $backupAgeHours,
                    'latest_restore_drill_at' => $latestRestore?->executed_at?->toIso8601String(),
                    'restore_drill_age_days' => $restoreAgeDays,
                    'warnings' => $warnings,
                ],
            ];
        } catch (\Throwable) {
            return [
                'subsystem' => 'backup_recovery',
                'status' => 'unhealthy',
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'details' => ['error' => 'recovery_probe_failed'],
            ];
        }
    }

    /**
     * Run all subsystem probes, persist health records, and return overall summary.
     *
     * @return array{overall: string, probes: array<string, array{subsystem: string, status: string, latency_ms: float, details: array<string, mixed>}>}
     */
    public function runAllProbes(bool $includeExternal = false): array
    {
        $probes = [
            'database' => $this->probeDatabase(),
            'cache' => $this->probeCache(),
            'storage' => $this->probeStorage(),
            'queues' => $this->probeQueues(),
            'scheduler' => $this->probeScheduler(),
            'backup_recovery' => $this->probeRecoveryReadiness(),
        ];
        if ($includeExternal) {
            $probes['mpesa_endpoint'] = $this->probeMpesaEndpoint();
            $probes['digitax_endpoint'] = $this->probeDigitaxEndpoint();
        }

        $overall = 'healthy';
        $now = now();

        foreach ($probes as $probe) {
            if ($probe['status'] === 'unhealthy') {
                $overall = 'unhealthy';
            } elseif ($probe['status'] === 'degraded' && $overall !== 'unhealthy') {
                $overall = 'degraded';
            }

            try {
                PlatformHealthProbe::query()->create([
                    'subsystem' => $probe['subsystem'],
                    'status' => $probe['status'],
                    'latency_ms' => $probe['latency_ms'],
                    'details' => $probe['details'],
                    'probed_at' => $now,
                ]);
            } catch (\Throwable) {
                // Probe results remain available to the caller even if the history table is unavailable.
            }
        }

        $this->notifyHealthStatus($overall, $probes);

        return [
            'overall' => $overall,
            'probes' => $probes,
        ];
    }

    /**
     * Return the most recently recorded result for each subsystem without running
     * storage, cache, queue, or network checks during a page request.
     *
     * @return array{overall: string, probes: array<string, array{subsystem: string, status: string, latency_ms: float, details: array<string, mixed>}>}
     */
    public function latestProbeSummary(): array
    {
        $latestIds = PlatformHealthProbe::query()
            ->selectRaw('MAX(id)')
            ->groupBy('subsystem');
        $records = PlatformHealthProbe::query()
            ->whereIn('id', $latestIds)
            ->get()
            ->keyBy('subsystem');

        $subsystems = ['database', 'cache', 'storage', 'queues', 'scheduler', 'backup_recovery'];
        $probes = [];
        $overall = 'healthy';

        foreach ($subsystems as $subsystem) {
            $record = $records->get($subsystem);
            $status = $record?->status ?? 'degraded';
            $details = $record?->details ?? ['message' => 'No health probe has been recorded yet.'];
            $staleAfterSeconds = max(60, (int) config('health.dashboard_probe_stale_after_seconds', 120));
            if ($record && $record->probed_at?->lt(now()->subSeconds($staleAfterSeconds))) {
                $status = 'degraded';
                $details = [
                    'last_recorded_status' => $record->status,
                    'last_probed_at' => $record->probed_at?->toIso8601String(),
                    'reason' => 'health_probe_result_is_stale',
                ];
            }
            $probes[$subsystem] = [
                'subsystem' => $subsystem,
                'status' => $status,
                'latency_ms' => (float) ($record?->latency_ms ?? 0),
                'details' => $details,
            ];

            if ($status === 'unhealthy') {
                $overall = 'unhealthy';
            } elseif ($status === 'degraded' && $overall !== 'unhealthy') {
                $overall = 'degraded';
            }
        }

        return ['overall' => $overall, 'probes' => $probes];
    }

    /** Check DigiTax endpoint reachability without credentials or a transaction. */
    public function probeDigitaxEndpoint(): array
    {
        $start = microtime(true);
        if (! config('health.digitax_probe_enabled', true)) {
            return ['subsystem' => 'digitax_endpoint', 'status' => 'not_configured', 'latency_ms' => 0, 'details' => ['probe' => 'disabled']];
        }

        $url = rtrim((string) config('digitax.base_url', ''), '/');
        if ($url === '') {
            return ['subsystem' => 'digitax_endpoint', 'status' => 'not_configured', 'latency_ms' => 0, 'details' => ['probe' => 'no_endpoint_configured']];
        }

        try {
            $response = Http::timeout(3)->acceptJson()->get($url);
            $reachable = $response->status() < 500;

            return [
                'subsystem' => 'digitax_endpoint',
                'status' => $reachable ? 'healthy' : 'degraded',
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'details' => ['http_status' => $response->status(), 'connectivity' => $reachable ? 'reachable' : 'server_error'],
            ];
        } catch (\Throwable) {
            return [
                'subsystem' => 'digitax_endpoint',
                'status' => 'degraded',
                'latency_ms' => round((microtime(true) - $start) * 1000, 2),
                'details' => ['connectivity' => 'unavailable'],
            ];
        }
    }

    /** Send rate-limited alerts through the configured Laravel log channel. */
    private function notifyHealthStatus(string $overall, array $probes): void
    {
        if ($overall === 'healthy') {
            return;
        }

        $affected = collect($probes)
            ->filter(fn (array $probe): bool => in_array($probe['status'], ['degraded', 'unhealthy'], true))
            ->keys()
            ->sort()
            ->values()
            ->all();
        $dedupeKey = 'health.alert.'.hash('sha256', $overall.'|'.implode('|', $affected));
        try {
            if (! Cache::add($dedupeKey, true, now()->addMinutes(5))) {
                return;
            }
        } catch (\Throwable) {
            // Logging still records the event if the cache is unavailable.
        }

        $message = 'BlePOS health status is '.$overall.'.';
        $context = ['status' => $overall, 'affected_checks' => $affected];
        $level = $overall === 'unhealthy' ? 'critical' : 'warning';

        try {
            Log::channel((string) config('health.alert_channel', 'slack'))->log($level, $message, $context);
        } catch (\Throwable) {
            Log::log($level, $message, $context);
        }
    }

    /**
     * Inspect migration status across the application.
     *
     * @return array{total_ran: int, last_batch: int, ran_migrations: array<int, string>, pending_migrations: array<int, string>}
     */
    public function getMigrationStatus(): array
    {
        $ran = DB::table('migrations')->orderBy('batch')->pluck('migration')->all();
        $lastBatch = (int) (DB::table('migrations')->max('batch') ?? 0);

        $migrationFiles = glob(database_path('migrations/*.php')) ?: [];
        $allFiles = array_map(fn ($path) => basename($path, '.php'), $migrationFiles);

        $pending = array_values(array_diff($allFiles, $ran));

        return [
            'total_ran' => count($ran),
            'last_batch' => $lastBatch,
            'ran_migrations' => $ran,
            'pending_migrations' => $pending,
        ];
    }

    /**
     * Trigger a platform or tenant backup.
     */
    public function triggerBackup(string $type, ?Tenant $tenant = null, ?PlatformUser $actor = null): PlatformBackupRun
    {
        $startedAt = now();
        if ($type !== 'database' || $tenant !== null) {
            throw ValidationException::withMessages(['backup_type' => 'Only full database snapshots are currently supported; tenant-only and file backups are not available.']);
        }
        $filename = 'backups/backup_platform_'.$startedAt->format('Ymd_His').'_'.Str::random(8).'.enc';
        $disk = (string) config('platform.backup_disk', 'local');
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite') {
            $source = $connection->getDatabaseName();
            if ($source === ':memory:' || ! is_file($source)) {
                throw ValidationException::withMessages(['backup' => 'A file-backed SQLite database is required to create a durable backup.']);
            }
            $snapshotPath = storage_path('app/private/'.Str::uuid().'.sqlite');
            if (! is_dir(dirname($snapshotPath))) {
                mkdir(dirname($snapshotPath), 0700, true);
            }
            $sqlite = new \PDO('sqlite:'.$source);
            $quotedSnapshotPath = str_replace("'", "''", $snapshotPath);
            $sqlite->exec("VACUUM INTO '{$quotedSnapshotPath}'");
            $plain = file_get_contents($snapshotPath);
            @unlink($snapshotPath);
        } elseif ($driver === 'mysql') {
            $config = $connection->getConfig();
            $process = new Process([
                'mysqldump', '--single-transaction', '--routines', '--triggers', '--databases',
                (string) $connection->getDatabaseName(), '-h', (string) $config['host'], '-P', (string) ($config['port'] ?? 3306), '-u', (string) $config['username'],
            ], null, ['MYSQL_PWD' => (string) ($config['password'] ?? '')]);
            $process->run();
            if (! $process->isSuccessful()) {
                throw ValidationException::withMessages(['backup' => 'mysqldump failed: '.Str::limit($process->getErrorOutput(), 500)]);
            }
            $plain = $process->getOutput();
        } elseif ($driver === 'pgsql') {
            $config = $connection->getConfig();
            $process = new Process([
                'pg_dump', '--format=plain', '--no-owner', '--host', (string) $config['host'], '--port', (string) ($config['port'] ?? 5432), '--username', (string) $config['username'], (string) $connection->getDatabaseName(),
            ], null, ['PGPASSWORD' => (string) ($config['password'] ?? '')]);
            $process->run();
            if (! $process->isSuccessful()) {
                throw ValidationException::withMessages(['backup' => 'pg_dump failed: '.Str::limit($process->getErrorOutput(), 500)]);
            }
            $plain = $process->getOutput();
        } else {
            throw ValidationException::withMessages(['backup' => "Database driver {$driver} does not have a configured snapshot implementation."]);
        }
        if ($plain === false || $plain === '') {
            throw ValidationException::withMessages(['backup' => 'Database snapshot was empty.']);
        }
        $artifact = Crypt::encryptString(base64_encode($plain));
        if (! Storage::disk($disk)->put($filename, $artifact)) {
            throw ValidationException::withMessages(['backup' => 'The backup artifact could not be written to the configured backup disk.']);
        }
        $stored = Storage::disk($disk)->get($filename);
        $checksum = hash('sha256', $artifact);
        if (! is_string($stored) || ! hash_equals($checksum, hash('sha256', $stored))) {
            Storage::disk($disk)->delete($filename);
            throw ValidationException::withMessages(['backup' => 'Backup artifact checksum verification failed.']);
        }

        return PlatformBackupRun::query()->create([
            'backup_type' => $type,
            'tenant_id' => null,
            'status' => 'verified',
            'filename' => $filename,
            'destination' => $disk,
            'size_bytes' => strlen($stored),
            'duration_seconds' => now()->diffInSeconds($startedAt),
            'checksum' => $checksum,
            'is_encrypted' => true,
            'verified_at' => now(),
            'started_at' => $startedAt,
            'completed_at' => now(),
        ]);
    }

    /** Remove expired backup bytes while keeping the run metadata for audit history. */
    public function pruneExpiredBackups(?int $retentionDays = null): array
    {
        $retentionDays = max(1, $retentionDays ?? (int) config('platform.backup_retention_days', 30));
        $cutoff = now()->subDays($retentionDays);
        $expired = 0;
        $failed = 0;

        PlatformBackupRun::query()
            ->where('status', 'verified')
            ->whereNotNull('completed_at')
            ->where('completed_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($backups) use (&$expired, &$failed, $retentionDays): void {
                foreach ($backups as $backup) {
                    try {
                        $disk = Storage::disk($backup->destination);
                        if ($disk->exists($backup->filename) && ! $disk->delete($backup->filename)) {
                            $failed++;

                            continue;
                        }

                        $backup->forceFill([
                            'status' => 'expired',
                            'error_message' => "Backup artifact expired under the {$retentionDays}-day retention policy.",
                        ])->save();
                        $expired++;
                    } catch (\Throwable $exception) {
                        report($exception);
                        $failed++;
                    }
                }
            });

        return ['expired' => $expired, 'failed' => $failed, 'retention_days' => $retentionDays];
    }

    /**
     * Request a tenant restore into an isolated sandbox environment.
     */
    public function requestTenantRestore(
        Tenant $tenant,
        PlatformBackupRun $backup,
        string $reason,
        PlatformUser $requester
    ): PlatformRestoreRequest {
        return PlatformRestoreRequest::query()->create([
            'tenant_id' => $tenant->id,
            'platform_backup_run_id' => $backup->id,
            'requested_by' => $requester->id,
            'status' => 'requested',
            'target_environment' => 'isolated_sandbox',
            'reason' => $reason,
        ]);
    }

    /**
     * Approve and execute production recovery for a tenant restore.
     * Enforces the Two-Person Rule (Annex A 31): approver must be different from requester.
     */
    public function approveAndExecuteRestore(
        PlatformRestoreRequest $restore,
        PlatformUser $approver,
        ?string $verificationNotes = null
    ): PlatformRestoreRequest {
        if ($restore->requested_by === $approver->id) {
            throw ValidationException::withMessages([
                'approver' => 'Two-Person Rule violation: The requesting administrator cannot approve their own tenant restore request.',
            ]);
        }

        $backup = $restore->backupRun;
        if (! $backup || ! Storage::disk($backup->destination)->exists($backup->filename)) {
            throw ValidationException::withMessages(['backup' => 'The referenced backup artifact is missing.']);
        }
        $artifact = Storage::disk($backup->destination)->get($backup->filename);
        if (! hash_equals((string) $backup->checksum, hash('sha256', $artifact))) {
            throw ValidationException::withMessages(['backup' => 'Backup checksum does not match the stored bytes.']);
        }
        try {
            $plain = base64_decode(Crypt::decryptString($artifact), true);
        } catch (\Throwable $exception) {
            throw ValidationException::withMessages(['backup' => 'Backup decryption failed.']);
        }
        if ($plain === false) {
            throw ValidationException::withMessages(['backup' => 'Backup payload is invalid.']);
        }
        if (DB::connection()->getDriverName() !== 'sqlite' || substr($plain, 0, 15) !== 'SQLite format 3') {
            throw ValidationException::withMessages(['backup' => 'Backup is not a valid SQLite database snapshot.']);
        }
        $sandbox = storage_path('app/private/restore-sandboxes/tenant_'.$restore->tenant_id.'_request_'.$restore->id.'.sqlite');
        if (! is_dir(dirname($sandbox))) {
            mkdir(dirname($sandbox), 0700, true);
        }
        file_put_contents($sandbox, $plain, LOCK_EX);
        chmod($sandbox, 0600);
        $pdo = new \PDO('sqlite:'.$sandbox);
        $integrity = $pdo->query('PRAGMA integrity_check')->fetchColumn();
        if ($integrity !== 'ok') {
            throw ValidationException::withMessages(['backup' => 'The isolated SQLite restore failed its integrity check.']);
        }

        $restore->update([
            'approved_by' => $approver->id,
            'status' => 'test_restored',
            'target_environment' => 'isolated_sandbox',
            'verification_notes' => $verificationNotes ?? 'Encrypted backup was restored into an isolated SQLite sandbox and passed integrity_check. Production data was not changed.',
            'executed_at' => now(),
        ]);

        return $restore;
    }
}
