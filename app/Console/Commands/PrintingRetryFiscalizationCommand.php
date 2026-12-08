<?php

namespace App\Console\Commands;

use App\Jobs\SubmitPrintJobFiscalizationJob;
use App\Models\PrintJob;
use Illuminate\Console\Command;

class PrintingRetryFiscalizationCommand extends Command
{
    protected $signature = 'printing:retry-fiscalization';

    protected $description = 'Retry failed eTIMS fiscalization submissions for print jobs.';

    public function handle(): int
    {
        $jobs = PrintJob::withoutGlobalScopes()
            ->whereIn('fiscal_status', ['failed', 'pending'])
            ->whereIn('status', [PrintJob::STATUS_COLLECTED, PrintJob::STATUS_COMPLETED])
            ->get();

        foreach ($jobs as $job) {
            SubmitPrintJobFiscalizationJob::dispatch($job->tenant_id, $job->id);
        }

        $this->info("Dispatched fiscalization retry for {$jobs->count()} job(s).");

        return self::SUCCESS;
    }
}
