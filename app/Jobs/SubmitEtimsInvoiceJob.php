<?php

namespace App\Jobs;

use App\Models\Sale;
use App\Services\Etims\EtimsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

class SubmitEtimsInvoiceJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $tenantId, public readonly int $saleId)
    {
        $this->onQueue('etims');
        $this->afterCommit();
    }

    /** Exponential delay with jitter for retryable failures without Retry-After. */
    public function backoff(): array
    {
        return [30 + random_int(0, 15), 120 + random_int(0, 60)];
    }

    public function uniqueId(): string
    {
        return "etims:{$this->tenantId}:{$this->saleId}";
    }

    public function handle(EtimsService $etims): void
    {
        $sale = Sale::withoutGlobalScopes()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->saleId)
            ->where('status', 'completed')
            ->first();

        if (! $sale || ! $etims->isEnabled($this->tenantId)) {
            return;
        }

        $result = $etims->issueInvoice($this->tenantId, $sale);
        if ($result?->retryable) {
            if ($result->retryAfterSeconds !== null) {
                $this->release(max(1, $result->retryAfterSeconds));

                return;
            }

            throw new RuntimeException($result->error ?: 'Temporary DigiTax failure.');
        }
    }
}
