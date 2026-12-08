<?php

namespace App\Jobs;

use App\Models\PrintJob;
use App\Services\Printing\PrintFiscalizationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SubmitPrintJobFiscalizationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(public readonly int $tenantId, public readonly int $printJobId) {}

    public function handle(PrintFiscalizationService $fiscalization): void
    {
        $job = PrintJob::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantId)
            ->find($this->printJobId);
        if (! $job) {
            return;
        }

        $fiscalization->submit($job);
    }
}
