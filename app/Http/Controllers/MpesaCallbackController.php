<?php

namespace App\Http\Controllers;

use App\Models\MpesaCredential;
use App\Models\MpesaTransaction;
use App\Models\PlatformPayment;
use App\Models\PlatformUser;
use App\Models\Sale;
use App\Models\UnmatchedMpesaCallback;
use App\Models\User;
use App\Notifications\WorkspaceAlert;
use App\Services\PlatformBillingService;
use App\Services\Printing\PrintJobPaymentService;
use App\Services\SaleService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MpesaCallbackController extends Controller
{
    public function handle(Request $request, string $token, PlatformBillingService $billing, SaleService $sales, bool $internalReplay = false): JsonResponse
    {
        $allowedIps = (array) config('services.mpesa.callback_allowed_ips', []);
        if (! $internalReplay && $allowedIps !== [] && ! $this->ipAllowed((string) $request->ip(), $allowedIps)) {
            Log::warning('M-Pesa callback rejected: source IP is not allowlisted.', [
                'ip' => $request->ip(),
                'token_hash' => hash('sha256', $token),
            ]);

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Callback source rejected.'], 403);
        }

        $credential = MpesaCredential::withoutGlobalScopes()
            ->where(function ($query) use ($token): void {
                $tokenHash = hash('sha256', $token);
                $query->where('callback_token_hash', $tokenHash)
                    ->orWhere('legacy_callback_token_hash', $tokenHash);
            })
            ->first();

        if ($credential === null) {
            Log::warning('M-Pesa callback rejected: invalid or inactive token.', [
                'ip' => $request->ip(),
                'token_hash' => hash('sha256', $token),
            ]);

            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Invalid or inactive callback token.'], 403);
        }

        $callback = $request->input('Body.stkCallback');
        if (! is_array($callback)) {
            return $this->storeUnmatched($request, $credential, 'invalid_payload', null);
        }

        $checkoutId = $callback['CheckoutRequestID'] ?? null;
        $merchantId = $callback['MerchantRequestID'] ?? null;
        $resultCode = $callback['ResultCode'] ?? null;
        if (! is_scalar($checkoutId) || ! is_scalar($merchantId) || ! is_numeric($resultCode)) {
            return $this->storeUnmatched($request, $credential, 'missing_callback_fields', is_scalar($resultCode) ? (string) $resultCode : null);
        }

        $transaction = MpesaTransaction::query()
            ->where('mpesa_credential_id', $credential->id)
            ->where('checkout_request_id', (string) $checkoutId)
            ->where('merchant_request_id', (string) $merchantId)
            ->first();
        if (! $transaction) {
            return $this->storeUnmatched($request, $credential, 'no_matching_pending_transaction', (string) $resultCode);
        }
        $platformPayment = $transaction->platform_payment_id
            ? PlatformPayment::query()->find($transaction->platform_payment_id)
            : null;
        $credentialMatchesTransaction = $credential->owner_type === 'platform'
            ? $platformPayment !== null
                && ($transaction->tenant_id === null || (int) $platformPayment->tenant_id === (int) $transaction->tenant_id)
                && $transaction->shop_id === null
                && $transaction->sale_id === null
                && $transaction->operation_type === null
            : $credential->owner_type !== 'platform'
                && $transaction->tenant_id !== null
                && (int) $transaction->tenant_id === (int) $credential->tenant_id
                && ($credential->owner_type !== 'branch' || (int) $transaction->shop_id === (int) $credential->branch_id);
        if (! $credentialMatchesTransaction) {
            return $this->storeUnmatched($request, $credential, 'credential_scope_mismatch', (string) $resultCode);
        }

        if (in_array($transaction->status, [MpesaTransaction::STATUS_CONFIRMED, MpesaTransaction::STATUS_REFUND_REQUIRED, 'refunded'], true)) {
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Duplicate callback acknowledged.']);
        }
        if (! in_array($transaction->status, MpesaTransaction::CALLBACK_SETTLEABLE_STATUSES, true)) {
            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Transaction is not pending.'], 409);
        }

        if ((string) $resultCode !== '0') {
            $callbackDescription = isset($callback['ResultDesc']) && is_scalar($callback['ResultDesc'])
                ? (string) $callback['ResultDesc']
                : null;
            $sales->markMpesaAttemptFailed($transaction->id, (string) $resultCode, $callbackDescription);

            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Failed payment recorded.']);
        }

        $metadata = collect(data_get($callback, 'CallbackMetadata.Item', []))
            ->filter(fn ($item) => is_array($item) && isset($item['Name']))
            ->mapWithKeys(fn ($item) => [(string) $item['Name'] => $item['Value'] ?? null]);
        $amount = $metadata->get('Amount');
        // STK callbacks use MpesaReceiptNumber and TransactionDate. TransID/TransTime
        // are accepted only as legacy aliases from normalized callback sources.
        $receipt = $metadata->get('MpesaReceiptNumber', $metadata->get('TransID'));
        $transactionAt = $this->parseProviderTransactionAt($metadata->get('TransactionDate', $metadata->get('TransTime')));
        $receivedCheckoutId = $metadata->get('CheckoutRequestID', $checkoutId);
        $receivedMerchantId = $metadata->get('MerchantRequestID', $merchantId);

        if (! is_numeric($amount) || ! is_string($receipt) || trim($receipt) === ''
            || (string) $receivedCheckoutId !== (string) $checkoutId
            || (string) $receivedMerchantId !== (string) $merchantId) {
            return $this->storeUnmatched($request, $credential, 'invalid_success_metadata', (string) $resultCode);
        }

        $receivedAmount = number_format((float) $amount, 2, '.', '');
        $expectedAmount = (string) $transaction->amount;
        $tolerance = $transaction->sale_id !== null
            ? '0.00'
            : number_format((float) config('services.mpesa.callback_amount_tolerance', 0), 2, '.', '');
        $difference = bccomp($receivedAmount, $expectedAmount, 2) >= 0
            ? bcsub($receivedAmount, $expectedAmount, 2)
            : bcsub($expectedAmount, $receivedAmount, 2);
        if (bccomp($difference, $tolerance, 2) > 0) {
            return $this->storeUnmatched($request, $credential, 'amount_mismatch', (string) $resultCode);
        }

        $receiptHash = hash('sha256', strtoupper(trim((string) $receipt)));

        try {
            $outcome = DB::transaction(function () use ($transaction, $credential, $receipt, $receiptHash, $resultCode, $callback, $transactionAt, $billing, $sales): string {
                $locked = MpesaTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
                if (in_array($locked->status, [
                    MpesaTransaction::STATUS_CONFIRMED,
                    MpesaTransaction::STATUS_REFUND_REQUIRED,
                    'refunded',
                ], true)) {
                    return 'already_handled';
                }
                if (! in_array($locked->status, MpesaTransaction::CALLBACK_SETTLEABLE_STATUSES, true)
                    || (int) $locked->mpesa_credential_id !== (int) $credential->id) {
                    return 'ineligible';
                }

                $duplicateReceipt = MpesaTransaction::query()
                    ->where('receipt_hash', $receiptHash)
                    ->where('id', '!=', $locked->id)
                    ->exists();
                if ($duplicateReceipt) {
                    return 'duplicate_receipt';
                }

                if ($locked->status === MpesaTransaction::STATUS_FAILED) {
                    $locked->forceFill([
                        'status' => MpesaTransaction::STATUS_REFUND_REQUIRED,
                        'provider_receipt' => $receipt,
                        'result_code' => (string) $resultCode,
                        'result_description' => isset($callback['ResultDesc']) && is_scalar($callback['ResultDesc'])
                            ? substr((string) $callback['ResultDesc'], 0, 5000)
                            : 'A receipt arrived after Daraja reconciliation had marked this attempt failed.',
                        'provider_transaction_at' => $transactionAt,
                        'confirmed_at' => now(),
                    ])->save();

                    return 'new_refund_required';
                }

                $locked->forceFill([
                    'status' => MpesaTransaction::STATUS_CONFIRMED,
                    'provider_receipt' => $receipt,
                    'result_code' => (string) $resultCode,
                    'result_description' => isset($callback['ResultDesc']) && is_scalar($callback['ResultDesc'])
                        ? substr((string) $callback['ResultDesc'], 0, 5000)
                        : null,
                    'provider_transaction_at' => $transactionAt,
                    'confirmed_at' => now(),
                ])->save();

                if ($locked->platform_payment_id) {
                    $payment = PlatformPayment::query()->findOrFail($locked->platform_payment_id);
                    $billing->confirmVerifiedProviderPayment($payment, $locked, $receipt);
                } elseif ($locked->sale_id) {
                    $sales->finalizeVerifiedMpesaSale($locked);
                } elseif (is_string($locked->operation_type) && str_starts_with($locked->operation_type, 'print_job_')) {
                    app(PrintJobPaymentService::class)->confirm($locked, (string) $receipt);
                }

                return 'confirmed';
            });
        } catch (\Throwable $exception) {
            if ($exception instanceof QueryException && MpesaTransaction::query()
                ->where('receipt_hash', $receiptHash)
                ->where('id', '!=', $transaction->id)
                ->exists()) {
                return $this->storeUnmatched($request, $credential, 'duplicate_provider_receipt', (string) $resultCode);
            }

            Log::warning('M-Pesa callback settlement rejected.', [
                'credential_id' => $credential->id,
                'transaction_id' => $transaction->id,
                'error_class' => $exception::class,
                'failure_reason' => $exception instanceof HttpExceptionInterface
                    ? substr($exception->getMessage(), 0, 300)
                    : null,
            ]);

            try {
                $sale = $transaction->sale_id ? Sale::withoutGlobalScopes()->find($transaction->sale_id) : null;
                $flagged = DB::transaction(function () use ($transaction, $receipt, $receiptHash, $transactionAt, $sales, $sale): string {
                    $locked = MpesaTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
                    if (in_array($locked->status, [
                        MpesaTransaction::STATUS_CONFIRMED,
                        MpesaTransaction::STATUS_REFUND_REQUIRED,
                        'refunded',
                    ], true)) {
                        return 'already_handled';
                    }
                    if (! in_array($locked->status, MpesaTransaction::CALLBACK_SETTLEABLE_STATUSES, true)) {
                        throw new \DomainException('Paid callback cannot be assigned to refund review from the current transaction state.');
                    }
                    if (MpesaTransaction::query()->where('receipt_hash', $receiptHash)->where('id', '!=', $locked->id)->exists()) {
                        return 'duplicate_receipt';
                    }
                    $otherAttemptPending = $sale !== null && MpesaTransaction::query()
                        ->where('sale_id', $sale->id)
                        ->where('id', '!=', $locked->id)
                        ->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)
                        ->exists();
                    if ($sale && $sale->status === 'pending_payment' && ! $otherAttemptPending) {
                        $sales->releasePendingMpesaStock($sale);
                    }
                    $locked->forceFill([
                        'status' => MpesaTransaction::STATUS_REFUND_REQUIRED,
                        'provider_receipt' => $receipt,
                        'result_code' => 'settlement_failed',
                        'result_description' => 'Callback confirmed payment, but POS settlement failed.',
                        'provider_transaction_at' => $transactionAt,
                    ])->save();

                    return 'refund_required';
                });
                if ($flagged === 'already_handled') {
                    return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Duplicate callback acknowledged.']);
                }
                if ($flagged === 'duplicate_receipt') {
                    return $this->storeUnmatched($request, $credential, 'duplicate_provider_receipt', (string) $resultCode);
                }
                $this->notifyRefundRequired($transaction, $sale, $receipt);

                return response()->json([
                    'ResultCode' => 0,
                    'ResultDesc' => 'Payment received; settlement requires refund review.',
                ]);
            } catch (\Throwable $flagException) {
                Log::critical('Paid M-Pesa callback could not be flagged for refund review.', [
                    'transaction_id' => $transaction->id,
                    'error_class' => $flagException::class,
                ]);
            }

            return $this->storeUnmatched($request, $credential, 'settlement_failed', (string) $resultCode);
        }

        if ($outcome === 'already_handled') {
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Duplicate callback acknowledged.']);
        }
        if ($outcome === 'duplicate_receipt') {
            return $this->storeUnmatched($request, $credential, 'duplicate_provider_receipt', (string) $resultCode);
        }
        if ($outcome === 'ineligible') {
            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Transaction is no longer eligible for settlement.'], 409);
        }
        if ($outcome === 'new_refund_required') {
            $this->notifyRefundRequired(
                $transaction->fresh(),
                $transaction->sale_id ? Sale::withoutGlobalScopes()->find($transaction->sale_id) : null,
                $receipt,
            );

            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Payment arrived after reconciliation failure; refund review is required.']);
        }

        Log::info('M-Pesa callback settlement confirmed.', [
            'credential_id' => $credential->id,
            'transaction_id' => $transaction->id,
            'tenant_id' => $transaction->tenant_id,
            'shop_id' => $transaction->shop_id,
        ]);

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Payment confirmed.']);
    }

    private function notifyRefundRequired(MpesaTransaction $transaction, ?Sale $sale, string $receipt): void
    {
        $message = sprintf(
            'M-Pesa payment %s (%s) was received but could not complete sale %s. Refund or settlement review is required.',
            $receipt,
            number_format((float) $transaction->amount, 2),
            $sale?->sale_number ?? 'unknown'
        );
        if ($sale) {
            $cashier = User::withoutGlobalScopes()->find($sale->user_id);
            $cashier?->notify(new WorkspaceAlert([
                'title' => 'Paid M-Pesa checkout needs review',
                'message' => $message,
                'url' => route('tenant.pos.sales'),
                'kind' => 'payment',
            ]));
        }
        PlatformUser::query()->where('status', 'active')->get()
            ->filter(fn (PlatformUser $user): bool => $user->hasPermission('platform.billing.subscriptions.manage'))
            ->each(fn (PlatformUser $user) => $user->notify(new WorkspaceAlert([
                'title' => 'M-Pesa settlement requires refund review',
                'message' => $message,
                'url' => route('platform.mpesa.refunds.index'),
                'kind' => 'payment',
            ])));
    }

    private function parseProviderTransactionAt(mixed $value): ?Carbon
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = (string) $value;
        if (! preg_match('/^\d{14}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!YmdHis', $value) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param list<string> $allowedIps */
    private function ipAllowed(string $ip, array $allowedIps): bool
    {
        $address = inet_pton($ip);
        if ($address === false) {
            return false;
        }

        foreach ($allowedIps as $rule) {
            if (! is_string($rule) || $rule === '') {
                continue;
            }
            [$network, $prefix] = array_pad(explode('/', $rule, 2), 2, null);
            $packedNetwork = inet_pton($network);
            if ($packedNetwork === false || strlen($packedNetwork) !== strlen($address)) {
                continue;
            }
            $bits = $prefix === null ? strlen($address) * 8 : filter_var($prefix, FILTER_VALIDATE_INT);
            if ($bits === false || $bits < 0 || $bits > strlen($address) * 8) {
                continue;
            }

            $wholeBytes = intdiv($bits, 8);
            $remainingBits = $bits % 8;
            if (substr($address, 0, $wholeBytes) !== substr($packedNetwork, 0, $wholeBytes)) {
                continue;
            }
            if ($remainingBits === 0 || $wholeBytes >= strlen($address)) {
                return true;
            }
            $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
            if ((ord($address[$wholeBytes]) & $mask) === (ord($packedNetwork[$wholeBytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    private function storeUnmatched(
        Request $request,
        MpesaCredential $credential,
        string $reason,
        ?string $resultCode
    ): JsonResponse {
        $bodyHash = hash('sha256', $request->getContent());
        $callbackHash = hash('sha256', $credential->id.'|'.$bodyHash);
        try {
            UnmatchedMpesaCallback::query()->firstOrCreate(
                ['callback_hash' => $callbackHash],
                [
                    'mpesa_credential_id' => $credential->id,
                    'reason' => $reason,
                    'result_code' => $resultCode,
                    'received_at' => now(),
                    'payload_ciphertext' => Crypt::encryptString($request->getContent()),
                ]
            );
        } catch (QueryException $exception) {
            if (! UnmatchedMpesaCallback::query()->where('callback_hash', $callbackHash)->exists()) {
                throw $exception;
            }
        }
        Log::warning('Unmatched M-Pesa callback stored for operations review.', [
            'credential_id' => $credential->id,
            'reason' => $reason,
        ]);

        return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Callback stored for review.'], 202);
    }
}
