<?php

namespace App\Services\Printing;

use App\Models\MpesaTransaction;
use App\Models\PrintJob;
use App\Models\PrintJobPayment;
use App\Models\PrintJobStatusHistory;
use App\Models\TenantActivityLog;
use App\Models\User;
use App\Services\MpesaStkPushService;
use App\Services\Printing\Exceptions\PrintJobTransitionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PrintJobPaymentService
{
    public function __construct(
        private readonly MpesaStkPushService $stkPush,
        private readonly PrintFiscalizationService $fiscalization,
    ) {}

    /**
     * Record an offline payment (cash, card, bank) in integer minor units.
     */
    public function recordOfflinePayment(
        PrintJob $job,
        string $kind,
        string $method,
        int $amountMinor,
        ?User $actor = null,
        ?string $receiptNumber = null,
    ): PrintJobPayment {
        if ($amountMinor <= 0 && $kind !== 'refund') {
            throw new PrintJobTransitionException('invalid_payment_amount', 'Payment amount must be positive.', 422);
        }

        return DB::transaction(function () use ($job, $kind, $method, $amountMinor, $actor, $receiptNumber): PrintJobPayment {
            $lockedJob = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($job->id);

            $payment = PrintJobPayment::create([
                'tenant_id' => $lockedJob->tenant_id,
                'print_job_id' => $lockedJob->id,
                'kind' => $kind,
                'method' => $method,
                'amount' => $amountMinor,
                'receipt_number' => $receiptNumber,
                'status' => $kind === 'refund' ? 'refunded' : 'paid',
                'paid_at' => now(),
                'recorded_by' => $actor?->id,
            ]);

            $this->recomputeJobTotals($lockedJob);

            TenantActivityLog::withoutGlobalScopes()->create([
                'tenant_id' => $lockedJob->tenant_id,
                'shop_id' => $lockedJob->shop_id,
                'user_id' => $actor?->id,
                'action' => 'print_job.payment.recorded',
                'description' => "Recorded {$method} {$kind} of {$amountMinor} minor units on {$lockedJob->job_number}",
                'occurred_at' => now(),
                'context' => [
                    'print_job_id' => $lockedJob->id,
                    'payment_id' => $payment->id,
                    'kind' => $kind,
                    'method' => $method,
                    'amount' => $amountMinor,
                ],
            ]);

            return $payment;
        });
    }

    /**
     * Initiate an M-Pesa STK Push for a print job deposit or final balance.
     *
     * @return array{payment: PrintJobPayment, stk: array}
     */
    public function initiateMpesaPayment(
        PrintJob $job,
        string $kind,
        string $phoneNumber,
        ?User $actor = null,
        ?int $customAmountMinor = null,
        ?string $idempotencyKey = null,
    ): array {
        if (! in_array($kind, ['deposit', 'final'], true)) {
            throw new PrintJobTransitionException('invalid_payment_kind', 'M-Pesa STK Push is only supported for deposit or final payments.', 422);
        }

        $dueMinor = $customAmountMinor ?? ($kind === 'deposit'
            ? max(0, (int) $job->deposit_required - (int) $job->deposit_paid)
            : max(0, (int) $job->balance_due));

        if ($dueMinor <= 0) {
            throw new PrintJobTransitionException('no_balance_due', 'No payment balance is due for this action.', 422);
        }

        $amountKes = (float) ceil($dueMinor / 100);
        $operationType = $kind === 'deposit' ? 'print_job_deposit' : 'print_job_final';
        $fingerprint = hash('sha256', "pj:{$job->id}:{$kind}");

        $result = $this->stkPush->initiate(
            tenantId: (int) $job->tenant_id,
            branchId: (int) $job->shop_id,
            phoneNumber: $phoneNumber,
            amount: $amountKes,
            accountReference: (string) $job->job_number,
            description: 'Print job',
            operationType: $operationType,
            operationFingerprint: $fingerprint,
            idempotencyKey: $idempotencyKey ?? "print-job:{$job->id}:{$kind}:{$dueMinor}",
        );

        $payment = PrintJobPayment::query()->firstOrCreate(
            ['mpesa_transaction_id' => $result['transaction_id'] ?? null],
            [
                'tenant_id' => $job->tenant_id,
                'print_job_id' => $job->id,
                'kind' => $kind,
                'method' => 'mpesa',
                'amount' => (int) ($amountKes * 100),
                'status' => match ($result['status'] ?? '') {
                    'initiated', 'unknown' => 'pending',
                    'confirmed' => 'paid',
                    default => 'failed',
                },
                'recorded_by' => $actor?->id,
            ]
        );

        return [
            'payment' => $payment,
            'stk' => $result,
        ];
    }

    /**
     * Confirm a verified M-Pesa callback for a print job payment idempotently.
     */
    public function confirm(MpesaTransaction $tx, string $receipt): void
    {
        DB::transaction(function () use ($tx, $receipt): void {
            $payment = PrintJobPayment::withoutGlobalScopes()
                ->where('mpesa_transaction_id', $tx->id)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                Log::warning('print_job.mpesa.payment_not_found', ['mpesa_transaction_id' => $tx->id]);

                return;
            }

            if ($payment->status === 'paid') {
                return;
            }

            $payment->update([
                'status' => 'paid',
                'paid_at' => now(),
                'receipt_number' => $receipt,
            ]);

            $job = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($payment->print_job_id);
            $this->recomputeJobTotals($job);

            // Out-of-order guard: if already cancelled, keep cancelled and log for refund review
            if ($job->status === PrintJob::STATUS_CANCELLED) {
                Log::warning('print_job.mpesa.late_callback_after_cancel', [
                    'job_id' => $job->id,
                    'payment_id' => $payment->id,
                    'receipt' => $receipt,
                ]);
                $tx->forceFill(['operation_completed_at' => now()])->save();

                return;
            }

            // Auto-move approved -> in_production once deposit threshold is satisfied
            if (
                $job->status === PrintJob::STATUS_APPROVED
                && $job->deposit_paid >= $job->deposit_required
                && $job->production_started_at === null
            ) {
                $from = $job->status;
                $job->update([
                    'status' => PrintJob::STATUS_IN_PRODUCTION,
                    'production_started_at' => now(),
                ]);

                PrintJobStatusHistory::create([
                    'print_job_id' => $job->id,
                    'from_status' => $from,
                    'to_status' => PrintJob::STATUS_IN_PRODUCTION,
                    'changed_by' => null,
                    'reason' => 'Deposit confirmed via M-Pesa ('.$receipt.')',
                    'metadata' => ['mpesa_transaction_id' => $tx->id, 'receipt' => $receipt],
                    'created_at' => now(),
                ]);
            }

            // If collected and balance now 0, ensure eTIMS dispatch or completion readiness
            if ($job->status === PrintJob::STATUS_COLLECTED && $job->balance_due === 0) {
                $this->fiscalization->dispatchSubmission($job);
            }

            $tx->forceFill(['operation_completed_at' => now()])->save();
        });
    }

    public function recomputeJobTotals(PrintJob $job): void
    {
        $payments = PrintJobPayment::withoutGlobalScopes()
            ->where('print_job_id', $job->id)
            ->get();

        $depositPaid = (int) $payments->where('kind', 'deposit')->where('status', 'paid')->sum('amount');
        $finalPaid = (int) $payments->where('kind', 'final')->where('status', 'paid')->sum('amount');
        $adjustments = (int) $payments->where('kind', 'adjustment')->where('status', 'paid')->sum('amount');
        $refunds = (int) $payments->where('kind', 'refund')->whereIn('status', ['paid', 'refunded'])->sum('amount');

        $netPaid = $depositPaid + $finalPaid + $adjustments + ($refunds < 0 ? $refunds : -$refunds);
        $balanceDue = max(0, (int) $job->quoted_total - $netPaid);

        $job->update([
            'deposit_paid' => $depositPaid,
            'final_paid' => $finalPaid,
            'balance_due' => $balanceDue,
            'deposit_paid_at' => $depositPaid > 0 ? ($job->deposit_paid_at ?? now()) : null,
            'deposit_amount' => round($depositPaid / 100, 2),
            'total_amount' => round(((int) $job->quoted_total) / 100, 2),
        ]);
    }
}
