<?php

namespace App\Services\Printing;

use App\Models\MpesaTransaction;
use App\Models\CashierShift;
use App\Models\PrintJob;
use App\Models\PrintJobPayment;
use App\Models\TenantActivityLog;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\MpesaStkPushService;
use App\Services\Printing\Exceptions\PrintJobTransitionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PrintJobPaymentService
{
    public function __construct(
        private readonly MpesaStkPushService $stkPush,
        private readonly PrintFiscalizationService $fiscalization,
        private readonly ?AccountingService $accounting = null,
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
            $this->assertPaymentAllowed($lockedJob, $kind, $amountMinor);
            $shift = $kind === 'adjustment' ? null : $this->openCashierShift($lockedJob, $actor);
            $receiptNumber = $method === 'cash' ? ($actor?->name ?? 'Staff payment') : $receiptNumber;

            $payment = PrintJobPayment::create([
                'tenant_id' => $lockedJob->tenant_id,
                'print_job_id' => $lockedJob->id,
                'cashier_shift_id' => $shift?->id,
                'kind' => $kind,
                'method' => $method,
                'amount' => $amountMinor,
                'receipt_number' => $receiptNumber,
                'status' => $kind === 'refund' ? 'refunded' : 'paid',
                'paid_at' => now(),
                'recorded_by' => $actor?->id,
            ]);

            $this->setCustomerReceiptNumber($payment, $lockedJob);
            if (in_array($payment->status, ['paid', 'refunded'], true) && $shift) {
                if ($kind === 'refund' && $method === 'cash') {
                    $shift->cash_out = bcadd((string) $shift->cash_out, number_format(abs($amountMinor) / 100, 2, '.', ''), 2);
                    $shift->expected_cash = $shift->calculateExpectedCash();
                    $shift->save();
                } else {
                    $this->addPaymentToShift($shift, $method, $amountMinor);
                }
            }

            $this->recomputeJobTotals($lockedJob);
            $this->accounting()->recordPrintJobPaymentJournal($payment, $lockedJob, $actor);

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
        if (! in_array($kind, ['deposit', 'final', 'full'], true)) {
            throw new PrintJobTransitionException('invalid_payment_kind', 'M-Pesa STK Push supports deposit, full, or balance payments.', 422);
        }

        $dueMinor = $customAmountMinor ?? ($kind === 'deposit'
            ? max(0, (int) $job->deposit_required - (int) $job->deposit_paid)
            : max(0, (int) $job->balance_due));

        if ($dueMinor <= 0) {
            throw new PrintJobTransitionException('no_balance_due', 'No payment balance is due for this action.', 422);
        }
        if ($dueMinor % 100 !== 0) {
            throw new PrintJobTransitionException('mpesa_whole_shillings', 'M-Pesa payments must be whole shillings. Record the exact balance with cash or split the balance first.', 422);
        }

        $this->assertPaymentAllowed($job, $kind, $dueMinor);
        $shift = $this->openCashierShift($job, $actor);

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
                'cashier_shift_id' => $shift->id,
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

        $transitionedToPaid = $payment->wasRecentlyCreated && $payment->status === 'paid';
        if (! $payment->wasRecentlyCreated && $payment->status !== 'paid' && ($result['status'] ?? null) === 'confirmed') {
            $payment->update(['status' => 'paid', 'paid_at' => now()]);
            $transitionedToPaid = true;
        }
        $this->setCustomerReceiptNumber($payment, $job);

        if ($payment->status === 'paid') {
            $this->recomputeJobTotals($job);
            $this->accounting()->recordPrintJobPaymentJournal($payment, $job, $actor);
        }
        if ($transitionedToPaid) {
            $this->addPaymentToShift($shift, 'mpesa', (int) $payment->amount);
        }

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

            $this->setCustomerReceiptNumber($payment, PrintJob::withoutGlobalScopes()->findOrFail($payment->print_job_id));
            if ($payment->cashier_shift_id) {
                $shift = CashierShift::withoutGlobalScopes()->lockForUpdate()->find($payment->cashier_shift_id);
                if ($shift) {
                    $this->addPaymentToShift($shift, 'mpesa', (int) $payment->amount);
                }
            }

            $job = PrintJob::withoutGlobalScopes()->lockForUpdate()->findOrFail($payment->print_job_id);
            $this->recomputeJobTotals($job);
            $this->accounting()->recordPrintJobPaymentJournal($payment, $job);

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
        $fullPaid = (int) $payments->where('kind', 'full')->where('status', 'paid')->sum('amount');
        $finalPaid = (int) $payments->whereIn('kind', ['final', 'balance'])->where('status', 'paid')->sum('amount') + $fullPaid;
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

    private function assertPaymentAllowed(PrintJob $job, string $kind, int $amountMinor): void
    {
        if ($kind === 'refund' || $kind === 'adjustment') {
            return;
        }

        if (in_array($job->status, [PrintJob::STATUS_DRAFT, PrintJob::STATUS_QUOTED, PrintJob::STATUS_CANCELLED, PrintJob::STATUS_COMPLETED], true)) {
            throw new PrintJobTransitionException('payment_not_allowed', 'Payments can only be recorded for an approved, open print job.', 422);
        }

        $plan = $job->payment_plan ?: 'deposit';
        $kindAllowed = $plan === 'full'
            ? $kind === 'full'
            : ($kind === 'deposit' ? $job->deposit_paid < $job->deposit_required : in_array($kind, ['final', 'balance'], true) && $job->deposit_paid >= $job->deposit_required);
        if (! $kindAllowed) {
            throw new PrintJobTransitionException('payment_plan_mismatch', $plan === 'full'
                ? 'This approved quote requires full amount payments.'
                : 'This approved quote requires deposit first, then a balance payment.', 422);
        }

        $remaining = max(0, (int) $job->quoted_total - (int) $job->deposit_paid - (int) $job->final_paid);
        if ($amountMinor > $remaining) {
            throw new PrintJobTransitionException('payment_exceeds_balance', 'Payment amount cannot exceed the remaining job balance.', 422);
        }
        if ($kind === 'deposit' && $amountMinor > max(0, (int) $job->deposit_required - (int) $job->deposit_paid)) {
            throw new PrintJobTransitionException('payment_exceeds_deposit', 'Deposit payment cannot exceed the approved deposit amount.', 422);
        }
    }

    private function openCashierShift(PrintJob $job, ?User $actor): CashierShift
    {
        if (! $actor) {
            throw new PrintJobTransitionException('cashier_shift_required', 'A staff cashier shift is required to record this payment.', 422);
        }

        $shift = CashierShift::withoutGlobalScopes()
            ->where('tenant_id', $job->tenant_id)
            ->where('shop_id', $job->shop_id)
            ->where('user_id', $actor->id)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();

        if (! $shift) {
            throw new PrintJobTransitionException('cashier_shift_required', 'Open your cashier shift for this shop before recording a print-job payment.', 422);
        }

        return $shift;
    }

    private function addPaymentToShift(CashierShift $shift, string $method, int $amountMinor): void
    {
        $column = match ($method) {
            'cash' => 'cash_sales',
            'mpesa' => 'mpesa_sales',
            'card' => 'card_sales',
            'bank' => 'bank_sales',
            default => null,
        };
        if ($column === null) {
            return;
        }

        $amountKes = number_format($amountMinor / 100, 2, '.', '');
        $shift->{$column} = bcadd((string) $shift->{$column}, $amountKes, 2);
        $shift->expected_cash = $shift->calculateExpectedCash();
        $shift->save();
    }

    private function setCustomerReceiptNumber(PrintJobPayment $payment, PrintJob $job): void
    {
        if (! $payment->customer_receipt_number) {
            $payment->forceFill([
                'customer_receipt_number' => 'PPR-'.$job->job_number.'-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT),
            ])->save();
        }
    }

    private function accounting(): AccountingService
    {
        return $this->accounting ?? app(AccountingService::class);
    }
}
