<?php

namespace App\Jobs;

use App\Models\MpesaTransaction;
use App\Services\MpesaStkPushService;
use App\Services\SaleService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ReconcileMpesaTransactionJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public array $backoff = [30, 60, 120, 300];

    public function __construct(public readonly int $transactionId, public readonly ?int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->transactionId;
    }

    public function handle(MpesaStkPushService $stkPush, SaleService $sales): void
    {
        $transaction = MpesaTransaction::withoutGlobalScopes()
            ->whereKey($this->transactionId)
            ->where('tenant_id', $this->tenantId)
            ->first();
        if (! $transaction || ! in_array($transaction->status, [
            MpesaTransaction::STATUS_PENDING,
            MpesaTransaction::STATUS_UNKNOWN,
            MpesaTransaction::STATUS_TIMED_OUT,
        ], true)) {
            return;
        }

        if (! $transaction->checkout_request_id) {
            $sales->flagMpesaManualReview($transaction->id, 'No CheckoutRequestID was received, so Daraja status cannot be queried.');

            return;
        }

        $result = $stkPush->queryTransaction($transaction);
        $resultCode = $result['ResultCode'] ?? null;
        if (! is_scalar($resultCode) || ! is_numeric($resultCode)) {
            throw new RuntimeException('Daraja STK Query did not return a final ResultCode.');
        }

        $checkoutRequestId = $result['CheckoutRequestID'] ?? null;
        $merchantRequestId = $result['MerchantRequestID'] ?? null;
        if ((string) $checkoutRequestId !== (string) $transaction->checkout_request_id
            || (string) $merchantRequestId !== (string) $transaction->merchant_request_id) {
            throw new RuntimeException('Daraja STK Query returned request identifiers that do not match the stored attempt.');
        }

        $resultDescription = strtolower(is_scalar($result['ResultDesc'] ?? null) ? (string) $result['ResultDesc'] : '');
        if ((string) $resultCode === '4999'
            || str_contains($resultDescription, 'still under processing')
            || str_contains($resultDescription, 'still being processed')) {
            throw new RuntimeException('Daraja STK Query still reports an in-progress payment.');
        }

        $description = isset($result['ResultDesc']) && is_scalar($result['ResultDesc'])
            ? substr((string) $result['ResultDesc'], 0, 5000)
            : null;

        if ((string) $resultCode !== '0') {
            $sales->markMpesaAttemptFailed($transaction->id, (string) $resultCode, $description);

            return;
        }

        DB::transaction(function () use ($transaction, $resultCode, $description, $checkoutRequestId, $merchantRequestId): void {
            $locked = MpesaTransaction::withoutGlobalScopes()
                ->where('tenant_id', $this->tenantId)
                ->lockForUpdate()
                ->findOrFail($transaction->id);
            if ($locked->status === MpesaTransaction::STATUS_CONFIRMED
                || ! in_array($locked->status, [
                    MpesaTransaction::STATUS_PENDING,
                    MpesaTransaction::STATUS_UNKNOWN,
                    MpesaTransaction::STATUS_TIMED_OUT,
                ], true)) {
                return;
            }
            if ((string) $checkoutRequestId !== (string) $locked->checkout_request_id
                || (string) $merchantRequestId !== (string) $locked->merchant_request_id) {
                throw new RuntimeException('Daraja STK Query identifiers changed while reconciliation was running.');
            }

            $locked->forceFill([
                'status' => MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT,
                'result_code' => (string) $resultCode,
                'result_description' => $description,
                'reconciled_at' => $locked->reconciled_at ?? now(),
            ])->save();
        });

        Log::info('M-Pesa STK Query found success; waiting for callback receipt before settling POS sale.', [
            'transaction_id' => $transaction->id,
            'checkout_request_id' => $checkoutRequestId,
            'merchant_request_id' => $merchantRequestId,
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        $transaction = MpesaTransaction::withoutGlobalScopes()
            ->whereKey($this->transactionId)
            ->where('tenant_id', $this->tenantId)
            ->first();
        if (! $transaction || ! in_array($transaction->status, [
            MpesaTransaction::STATUS_PENDING,
            MpesaTransaction::STATUS_UNKNOWN,
            MpesaTransaction::STATUS_TIMED_OUT,
        ], true)) {
            return;
        }

        Log::warning('M-Pesa reconciliation retries exhausted; escalating transaction.', [
            'transaction_id' => $transaction->id,
            'error_class' => $exception::class,
        ]);
        app(SaleService::class)->flagMpesaManualReview(
            $transaction->id,
            'Daraja could not confirm the STK attempt after repeated reconciliation checks.'
        );
    }
}
