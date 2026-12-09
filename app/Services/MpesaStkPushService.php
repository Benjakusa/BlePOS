<?php

namespace App\Services;

use App\Jobs\ReconcileMpesaTransactionJob;
use App\Models\MpesaCredential;
use App\Models\MpesaTransaction;
use App\Models\PlatformPayment;
use App\Models\Sale;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MpesaStkPushService
{
    public function __construct(private readonly MpesaCredentialResolver $resolver) {}

    /**
     * Initiate an M-Pesa Express (STK Push) payment request using the resolved credential.
     *
     * @return array{
     *     status: string,
     *     transaction_id: int,
     *     credential_id: int,
     *     resolved_via: string,
     *     shortcode: string,
     *     checkout_request_id: ?string,
     *     merchant_request_id: ?string,
     *     customer_message: string
     * }
     */
    public function initiate(
        ?int $tenantId,
        ?int $branchId,
        string $phoneNumber,
        float $amount,
        string $accountReference,
        string $description = 'POS Payment',
        ?string $environment = null,
        ?PlatformPayment $paymentAttempt = null,
        ?int $saleId = null,
        ?string $operationType = null,
        ?string $operationFingerprint = null,
        ?string $idempotencyKey = null
    ): array {
        if ($paymentAttempt === null && $saleId === null && ($operationType === null || $operationFingerprint === null)) {
            throw new RuntimeException('M-Pesa initiation requires a server-created payment attempt or sale.');
        }
        abort_if(! is_finite($amount) || $amount <= 0 || abs($amount - round($amount)) > 0.00001, 422, 'M-Pesa STK amount must be a positive whole number of shillings.');
        if ($paymentAttempt !== null) {
            abort_unless($tenantId === null && $branchId === null && $saleId === null && $operationType === null, 422, 'Platform invoice payments must use platform M-Pesa credentials only.');
            abort_unless($paymentAttempt->status === 'pending'
                && bccomp((string) $paymentAttempt->amount, number_format($amount, 2, '.', ''), 2) === 0,
                409,
                'M-Pesa amount does not match the pending platform invoice payment.');
        }
        if ($saleId !== null) {
            abort_unless($tenantId !== null && $branchId !== null && $paymentAttempt === null && $operationType === null, 422, 'POS sale M-Pesa payments require tenant and branch scope.');
        }
        if ($operationType !== null) {
            abort_unless($tenantId !== null && $branchId !== null && $paymentAttempt === null && $saleId === null, 422, 'Tenant operation M-Pesa payments require tenant and branch scope.');
        }

        $env = $environment ?? (config('services.mpesa.sandbox_mode', true) ? 'sandbox' : 'production');
        $cred = $this->resolver->resolve($tenantId, $branchId, $env);
        $formattedPhone = $this->normalizePhone($phoneNumber);
        $idempotencyKey ??= $paymentAttempt !== null
            ? 'platform-payment-'.$paymentAttempt->id
            : ($saleId !== null
                ? 'pos-sale-'.$saleId
                : 'operation-'.($operationType ?? 'unknown').'-'.($operationFingerprint ?? 'missing'));
        abort_if(trim($idempotencyKey) === '' || strlen($idempotencyKey) > 200, 422, 'A valid M-Pesa idempotency key is required.');

        $scope = $tenantId === null
            ? 'platform'
            : 'tenant:'.$tenantId.':branch:'.($branchId ?? 'none');
        $idempotencyHash = hash('sha256', json_encode([$scope, $idempotencyKey], JSON_THROW_ON_ERROR));
        $phoneHash = hash_hmac('sha256', $formattedPhone, (string) config('app.key'));
        $requestFingerprint = hash('sha256', json_encode([
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'credential_id' => $cred['credential_id'],
            'environment' => $cred['environment'],
            'platform_payment_id' => $paymentAttempt?->id,
            'sale_id' => $saleId,
            'operation_type' => $operationType,
            'operation_fingerprint' => $operationFingerprint,
            'account_reference' => substr($accountReference, 0, 64),
            'phone_hash' => $phoneHash,
            'amount' => number_format($amount, 2, '.', ''),
        ], JSON_THROW_ON_ERROR));

        try {
            [$transaction, $created] = DB::transaction(function () use ($tenantId, $branchId, $cred, $paymentAttempt, $saleId, $operationType, $operationFingerprint, $accountReference, $phoneHash, $amount, $idempotencyHash, $requestFingerprint): array {
                // Acquire existing-row locks on the parent entity FIRST (PK record locks, no gap locks)
                // before any non-locking SELECT so concurrent MySQL InnoDB workers neither gap-lock
                // deadlock on an empty unique index nor read a stale REPEATABLE READ snapshot.
                $lockedPayment = $paymentAttempt !== null
                    ? PlatformPayment::query()->lockForUpdate()->findOrFail($paymentAttempt->id)
                    : null;
                $sale = $saleId !== null
                    ? Sale::withoutGlobalScopes()->lockForUpdate()->findOrFail($saleId)
                    : null;
                if ($operationType !== null) {
                    // Serialize attempts using the selected account so two workers cannot both
                    // pass the active-operation check and submit separate STK prompts.
                    MpesaCredential::query()->lockForUpdate()->findOrFail($cred['credential_id']);
                }

                $existing = MpesaTransaction::query()->where('idempotency_key_hash', $idempotencyHash)->first();
                if ($existing) {
                    $existing = MpesaTransaction::query()->lockForUpdate()->findOrFail($existing->id);
                    abort_unless(hash_equals((string) $existing->request_fingerprint, $requestFingerprint), 409, 'This M-Pesa idempotency key was already used for a different request.');

                    return [$existing, false];
                }

                if ($lockedPayment !== null) {
                    abort_unless($lockedPayment->status === 'pending'
                        && bccomp((string) $lockedPayment->amount, number_format($amount, 2, '.', ''), 2) === 0,
                        409,
                        'M-Pesa payment attempt is no longer available.');
                    abort_if(MpesaTransaction::query()->where('platform_payment_id', $lockedPayment->id)->exists(), 409, 'This platform payment already has an M-Pesa transaction.');
                }

                if ($sale !== null) {
                    abort_unless((int) $sale->tenant_id === (int) $tenantId && (int) $sale->shop_id === (int) $branchId
                        && $sale->status === 'pending_payment', 409, 'This POS checkout is no longer awaiting payment.');
                    $mpesaPayment = collect(data_get($sale->pending_checkout_data, 'payments', []))->firstWhere('method', 'mpesa');
                    abort_unless(is_array($mpesaPayment)
                        && bccomp((string) $mpesaPayment['amount'], number_format($amount, 2, '.', ''), 2) === 0,
                        409,
                        'M-Pesa amount does not match the pending POS balance.');
                    abort_if(MpesaTransaction::query()->where('sale_id', $sale->id)->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)->exists(), 409, 'An M-Pesa attempt is still being checked for this checkout.');
                }

                if ($operationType !== null) {
                    abort_if(MpesaTransaction::query()
                        ->where('tenant_id', $tenantId)
                        ->where('shop_id', $branchId)
                        ->where('operation_type', $operationType)
                        ->where('operation_fingerprint', $operationFingerprint)
                        ->whereNull('operation_completed_at')
                        ->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)
                        ->exists(), 409, 'An M-Pesa prompt is already active for this operation.');
                }

                $createdTransaction = MpesaTransaction::query()->create([
                    'tenant_id' => $tenantId,
                    'shop_id' => $branchId,
                    'mpesa_credential_id' => $cred['credential_id'],
                    'platform_payment_id' => $paymentAttempt?->id,
                    'sale_id' => $saleId,
                    'operation_type' => $operationType,
                    'operation_fingerprint' => $operationFingerprint,
                    'idempotency_key_hash' => $idempotencyHash,
                    'request_fingerprint' => $requestFingerprint,
                    'account_reference' => substr($accountReference, 0, 64),
                    'phone_hash' => $phoneHash,
                    // Daraja STK Push accepts whole shillings; persist the exact provider amount
                    // so callback amount validation compares against what Safaricom was asked to charge.
                    'amount' => number_format($amount, 2, '.', ''),
                    'status' => 'pending',
                ]);

                return [$createdTransaction, true];
            });
        } catch (QueryException $exception) {
            // The unique idempotency index is the final guard for concurrent first requests.
            $existing = MpesaTransaction::query()->where('idempotency_key_hash', $idempotencyHash)->first();
            if (! $existing) {
                throw $exception;
            }
            abort_unless(hash_equals((string) $existing->request_fingerprint, $requestFingerprint), 409, 'This M-Pesa idempotency key was already used for a different request.');
            $transaction = $existing;
            $created = false;
        }

        if (! $created) {
            return $this->initiationResult($transaction, $cred);
        }

        $baseUrl = $cred['environment'] === 'sandbox'
            ? config('services.mpesa.sandbox_base_url')
            : config('services.mpesa.production_base_url');

        try {
            $accessToken = $this->accessToken($cred);
        } catch (\Throwable $exception) {
            // OAuth fails before a payment request is sent, so no charge can be in flight.
            $transaction->forceFill(['status' => MpesaTransaction::STATUS_FAILED, 'result_description' => substr($exception->getMessage(), 0, 500)])->save();
            Log::warning('M-Pesa OAuth token request failed before STK submission.', [
                'credential_id' => $cred['credential_id'],
                'resolved_via' => $cred['resolved_via'],
                'environment' => $cred['environment'],
                'transaction_id' => $transaction->id,
                'error_class' => $exception::class,
                'error_message' => substr($exception->getMessage(), 0, 180),
            ]);
            throw $exception;
        }

        $shortcode = trim((string) $cred['shortcode']);
        $passkey = trim((string) $cred['passkey']);
        $transactionType = (string) ($cred['transaction_type'] ?: 'CustomerPayBillOnline');
        if ($cred['environment'] === 'sandbox' && $shortcode === '174379' && $transactionType !== 'CustomerPayBillOnline') {
            Log::warning('Normalizing Daraja sandbox shortcode 174379 transaction type to CustomerPayBillOnline.', [
                'credential_id' => $cred['credential_id'],
                'configured_transaction_type' => $transactionType,
            ]);
            $transactionType = 'CustomerPayBillOnline';
        }

        $timestamp = now()->format('YmdHis');
        $password = base64_encode($shortcode.$passkey.$timestamp);
        $callbackPath = route('mpesa.callback', ['token' => $cred['callback_token']], false);
        $callbackBaseUrl = trim((string) config('services.mpesa.callback_base_url', ''));
        $callbackUrl = $callbackBaseUrl === ''
            ? route('mpesa.callback', ['token' => $cred['callback_token']])
            : rtrim($callbackBaseUrl, '/').'/'.ltrim($callbackPath, '/');
        $sanitizedReference = substr(preg_replace('/[^A-Za-z0-9_-]/', '', $accountReference) ?: 'POS', 0, 12);
        $sanitizedDescription = substr(trim($description) !== '' ? trim($description) : 'Payment', 0, 13);
        $payload = [
            'BusinessShortCode' => $shortcode,
            'Password' => $password,
            'Timestamp' => $timestamp,
            'TransactionType' => $transactionType,
            'Amount' => (int) round($amount),
            'PartyA' => $formattedPhone,
            'PartyB' => $shortcode,
            'PhoneNumber' => $formattedPhone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => $sanitizedReference,
            'TransactionDesc' => $sanitizedDescription,
        ];

        try {
            $stkResponse = $this->postWithTokenRefresh(
                $cred,
                "{$baseUrl}/mpesa/stkpush/v1/processrequest",
                $payload,
                (int) config('services.mpesa.stk_timeout', 20),
            );
        } catch (\Throwable $exception) {
            return $this->markUnknownAfterAmbiguousRequest($transaction, $cred, $exception);
        }

        if ($stkResponse->serverError()) {
            return $this->markUnknownAfterAmbiguousRequest(
                $transaction,
                $cred,
                new RuntimeException('Daraja STK endpoint returned HTTP '.$stkResponse->status().'.')
            );
        }

        $data = $stkResponse->json() ?? [];
        $accepted = $stkResponse->successful() && (string) ($data['ResponseCode'] ?? '') === '0';
        $checkoutRequestId = isset($data['CheckoutRequestID']) ? (string) $data['CheckoutRequestID'] : null;
        $merchantRequestId = isset($data['MerchantRequestID']) ? (string) $data['MerchantRequestID'] : null;
        $hasProviderIds = $checkoutRequestId !== null && $checkoutRequestId !== '' && $merchantRequestId !== null && $merchantRequestId !== '';

        if ($accepted && $hasProviderIds) {
            $transaction->forceFill([
                'checkout_request_id' => $checkoutRequestId,
                'merchant_request_id' => $merchantRequestId,
                'status' => MpesaTransaction::STATUS_PENDING,
                'result_code' => (string) $data['ResponseCode'],
                'result_description' => $this->safeProviderMessage($data),
            ])->save();
        } elseif ($accepted) {
            $transaction->forceFill([
                'status' => MpesaTransaction::STATUS_UNKNOWN,
                'result_code' => (string) $data['ResponseCode'],
                'result_description' => 'Daraja accepted STK submission but returned no complete request identifiers.',
            ])->save();
            ReconcileMpesaTransactionJob::dispatch($transaction->id, $transaction->tenant_id)->afterCommit();
        } else {
            $transaction->forceFill([
                'status' => MpesaTransaction::STATUS_FAILED,
                'checkout_request_id' => $checkoutRequestId,
                'merchant_request_id' => $merchantRequestId,
                'result_code' => isset($data['ResponseCode']) ? (string) $data['ResponseCode'] : (isset($data['errorCode']) ? (string) $data['errorCode'] : null),
                'result_description' => $this->safeProviderMessage($data),
            ])->save();
        }

        Log::log($transaction->status === MpesaTransaction::STATUS_PENDING ? 'info' : 'warning', 'M-Pesa STK Push request processed', [
            'credential_id' => $cred['credential_id'],
            'resolved_via' => $cred['resolved_via'],
            'environment' => $cred['environment'],
            'amount' => (int) round($amount),
            'status' => $transaction->status,
            'transaction_id' => $transaction->id,
            'http_status' => $stkResponse->status(),
            'response_code' => $data['ResponseCode'] ?? $data['errorCode'] ?? null,
            'provider_message' => $this->safeProviderMessage($data),
        ]);

        return [
            'status' => match ($transaction->status) {
                MpesaTransaction::STATUS_PENDING => 'initiated',
                MpesaTransaction::STATUS_UNKNOWN => 'unknown',
                default => 'failed',
            },
            'transaction_id' => $transaction->id,
            'credential_id' => $cred['credential_id'],
            'resolved_via' => $cred['resolved_via'],
            'shortcode' => $cred['shortcode'],
            'checkout_request_id' => $checkoutRequestId,
            'merchant_request_id' => $merchantRequestId,
            'customer_message' => $data['CustomerMessage'] ?? $data['errorMessage'] ?? ($accepted ? 'STK request status is being checked. Do not retry yet.' : 'STK Push request failed.'),
        ];
    }

    private function initiationResult(MpesaTransaction $transaction, array $credential): array
    {
        $status = match ($transaction->status) {
            MpesaTransaction::STATUS_PENDING => 'initiated',
            MpesaTransaction::STATUS_UNKNOWN,
            MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT,
            MpesaTransaction::STATUS_MANUAL_REVIEW,
            MpesaTransaction::STATUS_TIMED_OUT => 'unknown',
            MpesaTransaction::STATUS_CONFIRMED => 'confirmed',
            MpesaTransaction::STATUS_REFUND_REQUIRED => 'refund_required',
            default => 'failed',
        };

        return [
            'status' => $status,
            'transaction_id' => $transaction->id,
            'credential_id' => $credential['credential_id'],
            'resolved_via' => $credential['resolved_via'],
            'shortcode' => $credential['shortcode'],
            'checkout_request_id' => $transaction->checkout_request_id,
            'merchant_request_id' => $transaction->merchant_request_id,
            'customer_message' => match ($status) {
                'initiated' => 'An M-Pesa prompt is already active for this request.',
                'unknown' => 'This request is still being reconciled. Do not send another prompt.',
                'confirmed' => 'This M-Pesa request is already confirmed.',
                'refund_required' => 'This payment is already recorded for refund review.',
                default => 'This idempotent M-Pesa request has already failed.',
            },
        ];
    }

    /** Query a transaction using the exact credential which initiated it. */
    public function queryTransaction(MpesaTransaction $transaction): array
    {
        if (! $transaction->checkout_request_id) {
            throw new RuntimeException('M-Pesa transaction has no CheckoutRequestID for reconciliation.');
        }

        $credential = MpesaCredential::withoutGlobalScopes()->findOrFail($transaction->mpesa_credential_id);
        $this->assertCredentialMatchesTransaction($credential, $transaction);
        $cred = $this->resolver->resolveCredential($credential, allowInactiveForExistingTransaction: true);
        $baseUrl = $cred['environment'] === 'sandbox'
            ? config('services.mpesa.sandbox_base_url')
            : config('services.mpesa.production_base_url');
        $timestamp = now()->format('YmdHis');
        $password = base64_encode($cred['shortcode'].$cred['passkey'].$timestamp);
        $response = $this->postWithTokenRefresh($cred, "{$baseUrl}/mpesa/stkpushquery/v1/query", [
            'BusinessShortCode' => $cred['shortcode'],
            'Password' => $password,
            'Timestamp' => $timestamp,
            'CheckoutRequestID' => $transaction->checkout_request_id,
        ], (int) config('services.mpesa.stk_timeout', 20));

        if (! $response->successful()) {
            throw new RuntimeException('M-Pesa STK Query returned HTTP '.$response->status().'.');
        }

        return $response->json() ?? [];
    }

    /**
     * Perform a single on-demand Daraja STK Query and update transient/failure states safely.
     */
    public function reconcileLiveStatus(MpesaTransaction $transaction, SaleService $sales): string
    {
        if (! $transaction->checkout_request_id) {
            return 'Safaricom did not return a CheckoutRequestID for this attempt; manual reconciliation is required.';
        }

        try {
            $result = $this->queryTransaction($transaction);
            $resultCode = $result['ResultCode'] ?? null;
            $checkoutId = $result['CheckoutRequestID'] ?? null;
            $merchantId = $result['MerchantRequestID'] ?? null;
            $desc = isset($result['ResultDesc']) && is_scalar($result['ResultDesc'])
                ? substr((string) $result['ResultDesc'], 0, 500)
                : null;
            $descLower = strtolower((string) $desc);

            if (! is_scalar($resultCode) || ! is_numeric($resultCode)
                || (string) $checkoutId !== (string) $transaction->checkout_request_id
                || (string) $merchantId !== (string) $transaction->merchant_request_id) {
                return 'Daraja status query returned an incomplete response. Try fetching again shortly.';
            }

            if ((string) $resultCode === '4999'
                || str_contains($descLower, 'still under processing')
                || str_contains($descLower, 'still being processed')) {
                return 'Customer STK prompt is still awaiting PIN entry on their phone.';
            }

            if ((string) $resultCode !== '0') {
                $sales->markMpesaAttemptFailed($transaction->id, (string) $resultCode, $desc);

                return $desc
                    ? "Payment failed ({$desc}). You can resend the STK prompt."
                    : 'Payment failed or was cancelled by the customer. You can resend the STK prompt.';
            }

            DB::transaction(function () use ($transaction, $resultCode, $desc): void {
                $locked = MpesaTransaction::withoutGlobalScopes()
                    ->where('tenant_id', $transaction->tenant_id)
                    ->lockForUpdate()
                    ->findOrFail($transaction->id);
                if (in_array($locked->status, [
                    MpesaTransaction::STATUS_PENDING,
                    MpesaTransaction::STATUS_UNKNOWN,
                    MpesaTransaction::STATUS_TIMED_OUT,
                ], true)) {
                    $locked->forceFill([
                        'status' => MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT,
                        'result_code' => (string) $resultCode,
                        'result_description' => $desc ?? 'Daraja STK Query reported payment success; awaiting receipt callback.',
                    ])->save();
                }
            });

            return 'Safaricom confirms payment succeeded; awaiting the receipt callback before completing checkout.';
        } catch (\Throwable) {
            return 'Could not reach Safaricom STK Query right now. Wait a moment and click Fetch Status again.';
        }
    }

    private function markUnknownAfterAmbiguousRequest(MpesaTransaction $transaction, array $cred, \Throwable $exception): array
    {
        $transaction->forceFill([
            'status' => MpesaTransaction::STATUS_UNKNOWN,
            'result_description' => 'STK submission response was ambiguous; reconciliation is required.',
        ])->save();
        ReconcileMpesaTransactionJob::dispatch($transaction->id, $transaction->tenant_id)->afterCommit();
        Log::warning('M-Pesa STK request outcome is unknown.', [
            'credential_id' => $cred['credential_id'],
            'transaction_id' => $transaction->id,
            'error_class' => $exception::class,
            'error_message' => substr($exception->getMessage(), 0, 180),
        ]);

        return [
            'status' => 'unknown',
            'transaction_id' => $transaction->id,
            'credential_id' => $cred['credential_id'],
            'resolved_via' => $cred['resolved_via'],
            'shortcode' => $cred['shortcode'],
            'checkout_request_id' => null,
            'merchant_request_id' => null,
            'customer_message' => 'Safaricom has not confirmed the request result. Check status before retrying.',
        ];
    }

    private function accessToken(array $cred, bool $refresh = false): string
    {
        $cacheKey = $this->tokenCacheKey($cred);
        if ($refresh) {
            Cache::forget($cacheKey);
        }

        $token = Cache::remember($cacheKey, now()->addSeconds(3300), function () use ($cred): string {
            $baseUrl = $cred['environment'] === 'sandbox'
                ? config('services.mpesa.sandbox_base_url')
                : config('services.mpesa.production_base_url');
            $response = Http::withBasicAuth($cred['consumer_key'], $cred['consumer_secret'])
                ->connectTimeout((int) config('services.mpesa.connect_timeout', 5))
                ->timeout((int) config('services.mpesa.oauth_timeout', 15))
                ->get("{$baseUrl}/oauth/v1/generate", ['grant_type' => 'client_credentials']);
            $accessToken = $response->json('access_token');
            if (! $response->successful() || ! is_string($accessToken) || $accessToken === '') {
                throw new RuntimeException('Unable to obtain M-Pesa OAuth access token.');
            }

            return $accessToken;
        });

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Unable to obtain M-Pesa OAuth access token.');
        }

        return $token;
    }

    private function postWithTokenRefresh(array $cred, string $url, array $payload, int $timeout): Response
    {
        $send = fn (string $token): Response => Http::withToken($token)
            ->connectTimeout((int) config('services.mpesa.connect_timeout', 5))
            ->timeout($timeout)
            ->post($url, $payload);
        $response = $send($this->accessToken($cred));
        if ($response->status() !== 401) {
            return $response;
        }

        return $send($this->accessToken($cred, refresh: true));
    }

    private function tokenCacheKey(array $cred): string
    {
        $fingerprint = hash('sha256', implode("\0", [
            (string) $cred['credential_id'],
            (string) $cred['environment'],
            (string) $cred['consumer_key'],
            (string) $cred['consumer_secret'],
            (string) $cred['shortcode'],
        ]));

        return 'mpesa:oauth-token:'.$fingerprint;
    }

    private function normalizePhone(string $phone): string
    {
        $phone = trim($phone);
        abort_unless(preg_match('/^\+?[0-9\s().-]+$/', $phone) === 1, 422, 'Enter a valid Kenyan M-Pesa phone number.');
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $normalized = str_starts_with($digits, '0')
            ? '254'.substr($digits, 1)
            : ((str_starts_with($digits, '7') || str_starts_with($digits, '1')) ? '254'.$digits : $digits);
        abort_unless(preg_match('/^254[71]\d{8}$/', $normalized) === 1, 422, 'Enter a valid Kenyan M-Pesa phone number.');

        return $normalized;
    }

    private function assertCredentialMatchesTransaction(MpesaCredential $credential, MpesaTransaction $transaction): void
    {
        if ($credential->owner_type === 'platform') {
            $payment = $transaction->platform_payment_id
                ? PlatformPayment::query()->find($transaction->platform_payment_id)
                : null;
            abort_unless($payment !== null
                && ($transaction->tenant_id === null || (int) $payment->tenant_id === (int) $transaction->tenant_id)
                && $transaction->shop_id === null
                && $transaction->sale_id === null
                && $transaction->operation_type === null,
                409,
                'Platform M-Pesa credential does not match this transaction.');

            return;
        }

        abort_unless($credential->tenant_id !== null
            && (int) $credential->tenant_id === (int) $transaction->tenant_id
            && $transaction->tenant_id !== null
            && $transaction->shop_id !== null
            && ($credential->owner_type !== 'branch' || (int) $credential->branch_id === (int) $transaction->shop_id),
            409,
            'Tenant or branch M-Pesa credential does not match this transaction.');
    }

    private function safeProviderMessage(array $data): ?string
    {
        $message = $data['errorMessage'] ?? $data['ResponseDescription'] ?? null;
        if (! is_scalar($message)) {
            return null;
        }

        $message = preg_replace('/(?<!\d)(?:\+?254|0)\d{8,}(?!\d)/', '[phone]', (string) $message) ?? '';

        return substr($message, 0, 180);
    }
}
