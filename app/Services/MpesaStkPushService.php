<?php

namespace App\Services;

use App\Jobs\ReconcileMpesaTransactionJob;
use App\Models\MpesaCredential;
use App\Models\MpesaTransaction;
use App\Models\PlatformPayment;
use App\Models\Sale;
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
        ?string $operationFingerprint = null
    ): array {
        if ($paymentAttempt === null && $saleId === null && ($operationType === null || $operationFingerprint === null)) {
            throw new RuntimeException('M-Pesa initiation requires a server-created payment attempt or sale.');
        }
        $env = $environment ?? (config('services.mpesa.sandbox_mode', true) ? 'sandbox' : 'production');
        $cred = $this->resolver->resolve($tenantId, $branchId, $env);
        $formattedPhone = $this->normalizePhone($phoneNumber);
        $transaction = DB::transaction(function () use ($tenantId, $branchId, $cred, $paymentAttempt, $saleId, $operationType, $operationFingerprint, $accountReference, $formattedPhone, $amount): MpesaTransaction {
            if ($saleId !== null) {
                $sale = Sale::withoutGlobalScopes()->lockForUpdate()->findOrFail($saleId);
                abort_unless((int) $sale->tenant_id === (int) $tenantId && (int) $sale->shop_id === (int) $branchId
                    && $sale->status === 'pending_payment', 409, 'This POS checkout is no longer awaiting payment.');
                abort_if(MpesaTransaction::query()->where('sale_id', $sale->id)->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)->exists(), 409, 'An M-Pesa attempt is still being checked for this checkout.');
            }

            return MpesaTransaction::query()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $branchId,
                'mpesa_credential_id' => $cred['credential_id'],
                'platform_payment_id' => $paymentAttempt?->id,
                'sale_id' => $saleId,
                'operation_type' => $operationType,
                'operation_fingerprint' => $operationFingerprint,
                'account_reference' => substr($accountReference, 0, 64),
                'phone_hash' => hash_hmac('sha256', $formattedPhone, (string) config('app.key')),
                // Daraja STK Push accepts whole shillings; persist the exact provider amount
                // so callback amount validation compares against what Safaricom was asked to charge.
                'amount' => number_format((float) ceil($amount), 2, '.', ''),
                'status' => 'pending',
            ]);
        });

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

        $timestamp = now()->format('YmdHis');
        $password = base64_encode($cred['shortcode'].$cred['passkey'].$timestamp);
        $callbackPath = route('mpesa.callback', ['token' => $cred['callback_token']], false);
        $callbackBaseUrl = trim((string) config('services.mpesa.callback_base_url', ''));
        $callbackUrl = $callbackBaseUrl === ''
            ? route('mpesa.callback', ['token' => $cred['callback_token']])
            : rtrim($callbackBaseUrl, '/').'/'.ltrim($callbackPath, '/');
        $payload = [
            'BusinessShortCode' => $cred['shortcode'],
            'Password' => $password,
            'Timestamp' => $timestamp,
            'TransactionType' => 'CustomerPayBillOnline',
            'Amount' => (int) ceil($amount),
            'PartyA' => $formattedPhone,
            'PartyB' => $cred['shortcode'],
            'PhoneNumber' => $formattedPhone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => substr($accountReference, 0, 12),
            'TransactionDesc' => substr($description, 0, 13),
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
            'amount' => (int) ceil($amount),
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
            'checkout_request_id' => $checkoutRequestId,
            'merchant_request_id' => $merchantRequestId,
            'customer_message' => $data['CustomerMessage'] ?? $data['errorMessage'] ?? ($accepted ? 'STK request status is being checked. Do not retry yet.' : 'STK Push request failed.'),
        ];
    }

    /** Query a transaction using the exact credential which initiated it. */
    public function queryTransaction(MpesaTransaction $transaction): array
    {
        if (! $transaction->checkout_request_id) {
            throw new RuntimeException('M-Pesa transaction has no CheckoutRequestID for reconciliation.');
        }

        $credential = MpesaCredential::withoutGlobalScopes()->findOrFail($transaction->mpesa_credential_id);
        $cred = $this->resolver->resolveCredential($credential);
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
            (string) $cred['environment'],
            (string) $cred['consumer_key'],
            (string) $cred['shortcode'],
        ]));

        return 'mpesa:oauth-token:'.$fingerprint;
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '0')) {
            return '254'.substr($digits, 1);
        }
        if (str_starts_with($digits, '7') || str_starts_with($digits, '1')) {
            return '254'.$digits;
        }

        return $digits;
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
