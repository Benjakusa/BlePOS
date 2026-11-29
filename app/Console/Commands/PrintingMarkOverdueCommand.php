<?php

namespace App\Console\Commands;

use App\Models\PrintJob;
use App\Models\PrintJobNotification;
use App\Services\Printing\PrintNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PrintingMarkOverdueCommand extends Command
{
    protected $signature = 'printing:mark-overdue {--stale-hours=48 : Hours in_production before alerting}';

    protected $description = 'Scan overdue print jobs and queue overdue notifications plus stale production alerts.';

    public function handle(PrintNotificationService $notifications): int
    {
        $active = [
            PrintJob::STATUS_APPROVED,
            PrintJob::STATUS_IN_PRODUCTION,
            PrintJob::STATUS_FINISHING,
            PrintJob::STATUS_REWORK,
        ];

        $overdueJobs = PrintJob::withoutGlobalScopes()
            ->whereIn('status', $active)
            ->whereNotNull('deadline_at')
            ->where('deadline_at', '<', now())
            ->get();

        $notified = 0;
        foreach ($overdueJobs as $job) {
            $recent = PrintJobNotification::where('print_job_id', $job->id)
                ->where('template', 'overdue')
                ->where('created_at', '>=', now()->subHours(24))
                ->exists();

            if (! $recent) {
                $notifications->send($job, 'overdue', 'sms');
                $notified++;
            }
        }

        $staleHours = max(1, (int) $this->option('stale-hours'));
        $staleJobs = PrintJob::withoutGlobalScopes()
            ->where('status', PrintJob::STATUS_IN_PRODUCTION)
            ->where('production_started_at', '<=', now()->subHours($staleHours))
            ->get();

        foreach ($staleJobs as $stale) {
            Log::warning('print_job.stale_in_production', [
                'job_id' => $stale->id,
                'job_number' => $stale->job_number,
                'tenant_id' => $stale->tenant_id,
                'production_started_at' => $stale->production_started_at?->toIso8601String(),
            ]);
        }

        $this->info("Processed {$overdueJobs->count()} overdue jobs ({$notified} notified), {$staleJobs->count()} stale in_production.");

        return self::SUCCESS;
    }
}
