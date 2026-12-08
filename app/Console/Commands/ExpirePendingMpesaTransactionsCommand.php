<?php

namespace App\Console\Commands;

use App\Jobs\ReconcileMpesaTransactionJob;
use App\Models\MpesaTransaction;
use App\Models\Sale;
use App\Models\User;
use App\Notifications\WorkspaceAlert;
use App\Services\SaleService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('mpesa:expire-pending-transactions')]
#[Description('Mark unconfirmed M-Pesa attempts as timed out and notify their cashiers.')]
class ExpirePendingMpesaTransactionsCommand extends Command
{
    public function handle(SaleService $sales): int
    {
        $reconciliationCount = 0;
        MpesaTransaction::query()
            ->where('status', MpesaTransaction::STATUS_PENDING)
            ->where('created_at', '<=', now()->subMinutes(10))
            ->orderBy('id')
            ->chunkById(100, function ($transactions) use (&$reconciliationCount): void {
                foreach ($transactions as $transaction) {
                    $becameUnknown = DB::transaction(function () use ($transaction): bool {
                        $locked = MpesaTransaction::query()->lockForUpdate()->find($transaction->id);
                        if (! $locked || $locked->status !== MpesaTransaction::STATUS_PENDING) {
                            return false;
                        }
                        $locked->forceFill([
                            'status' => MpesaTransaction::STATUS_UNKNOWN,
                            'result_code' => 'timeout',
                            'result_description' => 'No callback arrived within 10 minutes; checking Daraja before allowing retry.',
                        ])->save();

                        return true;
                    });
                    if (! $becameUnknown) {
                        continue;
                    }
                    ReconcileMpesaTransactionJob::dispatch($transaction->id, $transaction->tenant_id)->afterCommit();
                    $reconciliationCount++;

                    if ($transaction->sale_id) {
                        $sale = Sale::withoutGlobalScopes()->find($transaction->sale_id);
                        $cashier = $sale ? User::withoutGlobalScopes()->find($sale->user_id) : null;
                        $cashier?->notify(new WorkspaceAlert([
                            'title' => 'M-Pesa payment status is being checked',
                            'message' => "No callback arrived for sale {$sale->sale_number}. Stock remains reserved while Daraja is checked; do not retry this checkout yet.",
                            'url' => route('tenant.pos.checkout'),
                            'kind' => 'payment',
                        ]));
                    }
                }
            });

        $reviewAfter = max(10, (int) config('services.mpesa.manual_review_after_minutes', 30));
        MpesaTransaction::query()
            ->where('status', MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT)
            ->whereNotNull('reconciled_at')
            ->where('reconciled_at', '<=', now()->subMinutes($reviewAfter))
            ->orderBy('id')
            ->chunkById(100, function ($transactions) use ($sales): void {
                foreach ($transactions as $transaction) {
                    // Escalation only changes the transaction state and alerts staff; it deliberately keeps the sale's stock reservation held.
                    $sales->flagMpesaManualReview(
                        $transaction->id,
                        "Daraja reported success, but no callback receipt arrived within {$this->manualReviewMinutes()} minutes."
                    );
                }
            });

        $this->components->info("Queued {$reconciliationCount} M-Pesa transaction(s) for status reconciliation.");

        return self::SUCCESS;
    }

    private function manualReviewMinutes(): int
    {
        return max(10, (int) config('services.mpesa.manual_review_after_minutes', 30));
    }
}
