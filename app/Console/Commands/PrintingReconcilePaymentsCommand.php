<?php

namespace App\Console\Commands;

use App\Models\PrintJobPayment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PrintingReconcilePaymentsCommand extends Command
{
    protected $signature = 'printing:reconcile-payments';

    protected $description = 'Compare print_job_payments (M-Pesa) against mpesa_transactions for mismatches.';

    public function handle(): int
    {
        $payments = PrintJobPayment::withoutGlobalScopes()
            ->with('mpesaTransaction')
            ->where('method', 'mpesa')
            ->whereNotNull('mpesa_transaction_id')
            ->get();

        $mismatches = 0;
        foreach ($payments as $p) {
            $tx = $p->mpesaTransaction;
            if (! $tx) {
                $mismatches++;
                Log::warning('print_job.reconcile.missing_mpesa_tx', ['payment_id' => $p->id]);

                continue;
            }
            if ($tx->status === 'confirmed' && $p->status !== 'paid') {
                $mismatches++;
                Log::warning('print_job.reconcile.unapplied_confirmed_tx', [
                    'payment_id' => $p->id,
                    'mpesa_transaction_id' => $tx->id,
                ]);
            }
        }

        $this->info("Checked {$payments->count()} M-Pesa print job payments; found {$mismatches} mismatch(es).");

        return self::SUCCESS;
    }
}
