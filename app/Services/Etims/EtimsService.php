<?php

namespace App\Services\Etims;

use App\Models\Sale;
use App\Models\Tenant;
use Illuminate\Support\Facades\Log;
use Throwable;
use Uzapoint\Digitax\Callbacks\DigitaxCallback;
use Uzapoint\Digitax\Codes\InvoiceStatus;
use Uzapoint\Digitax\Codes\Module;
use Uzapoint\Digitax\Codes\PaymentType;
use Uzapoint\Digitax\Codes\TaxType;
use Uzapoint\Digitax\DigitaxManager;
use Uzapoint\Digitax\Exceptions\DigitaxApiException;
use Uzapoint\Digitax\Exceptions\DigitaxConnectionException;
use Uzapoint\Digitax\Exceptions\EtimsDisabledException;
use Uzapoint\Digitax\Support\SaleResult;

class EtimsService
{
    public function __construct(
        private readonly DigitaxManager $digitax,
        private readonly DigitaxRetryAfterState $retryAfterState,
    ) {}

    public function isEnabled(int $tenantId): bool
    {
        $settings = $this->getSettings($tenantId);

        return (bool) ($settings?->etims_enabled && $settings?->etims_api_key && $settings?->etims_digitax_business_id);
    }

    public function getSettings(int $tenantId): ?object
    {
        return Tenant::query()->find($tenantId);
    }

    public function verifyApiKey(string $apiKey, string $mode = 'sandbox'): bool
    {
        return $this->verifyApiKeyDetails($apiKey, $mode)['success'];
    }

    /** @return array{success: bool, business: array<string, mixed>, message: ?string} */
    public function verifyApiKeyDetails(string $apiKey, string $mode = 'sandbox'): array
    {
        try {
            $business = $this->digitax->withApiKey($apiKey, $mode === 'production' ? 'live' : 'test')
                ->business()->etimsInfo();

            return ['success' => true, 'business' => $business, 'message' => null];
        } catch (DigitaxApiException|DigitaxConnectionException $exception) {
            return ['success' => false, 'business' => [], 'message' => $exception instanceof DigitaxApiException
                ? $exception->userMessage()
                : $exception->getMessage()];
        } catch (Throwable $exception) {
            report($exception);

            return ['success' => false, 'business' => [], 'message' => 'DigiTax could not be reached. Check the API key and try again.'];
        }
    }

    public function issueInvoice(int $tenantId, Sale $sale): ?EtimsInvoiceResult
    {
        if (! $this->isEnabled($tenantId)) {
            return null;
        }
        if ((int) $sale->tenant_id !== $tenantId || $sale->status !== 'completed') {
            return $this->failure($tenantId, $sale, 'Sale is not a completed sale for this tenant.', false);
        }
        if ($sale->etims_status === 'complete' && $sale->etims_receipt_number) {
            return new EtimsInvoiceResult(true, 'complete', $sale->etims_receipt_number, $this->getOfflineQrUrl($tenantId, $sale->sale_number));
        }

        $settings = $this->getSettings($tenantId);
        if (! $settings || ! preg_match('/^[PA][0-9]{9}[A-Z]$/i', (string) $settings->kra_pin)) {
            return $this->failure($tenantId, $sale, 'A valid tenant KRA PIN is required before eTIMS fiscalization.', false);
        }

        $this->retryAfterState->reset();
        try {
            $sale->loadMissing(['items.product', 'payments']);
            $client = $this->digitax->forBusiness($tenantId, Module::SALES);

            // POST is never retried blindly. Look up the unique trader invoice first so a queue retry
            // after a timeout reconciles an already accepted DigiTax request instead of duplicating it.
            try {
                $existing = $client->sales()->findByTraderInvoiceNumber($sale->sale_number, $settings->etims_digitax_business_id);

                return $this->storeResult($tenantId, $sale, SaleResult::from($existing));
            } catch (DigitaxApiException $exception) {
                if (! $exception->isNotFound()) {
                    throw $exception;
                }
            }

            $items = [];
            foreach ($sale->items as $item) {
                $taxCode = $item->etims_tax_type_code ?: TaxType::fromRate($item->tax_rate);
                if (! TaxType::isValid($taxCode)) {
                    return $this->failure(
                        $tenantId,
                        $sale,
                        "Product '{$item->product_name}' needs an explicit eTIMS tax type. 0% may mean exempt, zero-rated, or non-VAT.",
                        false,
                    );
                }
                if (! $this->taxCodeMatchesRate($taxCode, (float) $item->tax_rate)) {
                    return $this->failure($tenantId, $sale, "eTIMS tax type {$taxCode} does not match the stored tax rate for '{$item->product_name}'.", false);
                }

                $product = $item->product;
                $grossBeforeDiscount = bcmul((string) $item->unit_price, (string) $item->quantity, 4);
                $discountRate = bccomp($grossBeforeDiscount, '0', 4) > 0
                    ? bcdiv(bcmul((string) $item->discount_amount, '100', 4), $grossBeforeDiscount, 2)
                    : '0.00';
                $items[] = [
                    'item_name' => $item->product_name,
                    'item_class_code' => $item->etims_item_class_code ?: '99010000',
                    'item_type_code' => $item->etims_item_type_code ?: ($product?->track_stock ? '2' : '3'),
                    'item_bar_code' => $product?->barcode,
                    'item_tax_type_code' => $taxCode,
                    'quantity' => (string) $item->quantity,
                    'unit_price' => (string) $item->unit_price,
                    'total_amount' => (string) $item->total_price,
                    'taxable_amount' => bcsub((string) $item->total_price, (string) $item->tax_amount, 2),
                    'tax_amount' => (string) $item->tax_amount,
                    'tax_rate' => (string) $item->tax_rate,
                    'discount_rate' => $discountRate,
                    'discount_amount' => (string) $item->discount_amount,
                    'is_stockable' => (bool) $product?->track_stock,
                ];
            }

            $result = $client->sales()->createWithItems([
                'sale_date' => $sale->created_at->toDateString(),
                'trader_invoice_number' => $sale->sale_number,
                'payment_type_code' => PaymentType::fromMethods(
                    $sale->payments->pluck('payment_method'),
                    unpaid: $sale->payment_status === 'credit',
                ),
                'invoice_status_code' => InvoiceStatus::WAIT_FOR_APPROVAL,
                'invoice_details' => $sale->notes,
                'items' => $items,
            ]);

            return $this->storeResult($tenantId, $sale, $result);
        } catch (DigitaxApiException|DigitaxConnectionException $exception) {
            $retryable = $exception->isRetryable();

            return $this->failure(
                $tenantId,
                $sale,
                $exception instanceof DigitaxApiException ? $exception->userMessage() : $exception->getMessage(),
                $retryable,
                $this->retryAfterState->consume(),
            );
        } catch (EtimsDisabledException $exception) {
            return $this->failure($tenantId, $sale, $exception->getMessage(), false);
        } catch (Throwable $exception) {
            Log::warning('eTIMS invoice submission failed', [
                'tenant_id' => $tenantId,
                'sale_id' => $sale->id,
                'error' => $exception->getMessage(),
            ]);

            return $this->failure($tenantId, $sale, $exception->getMessage(), false);
        }
    }

    /** Reconcile by GET only; callers may enqueue the normal GET-before-POST job when absent. */
    public function reconcileExistingInvoice(int $tenantId, Sale $sale): string
    {
        if (! $this->isEnabled($tenantId) || (int) $sale->tenant_id !== $tenantId || $sale->status !== 'completed') {
            return 'disabled';
        }

        $settings = $this->getSettings($tenantId);
        if (! $settings?->etims_digitax_business_id) {
            return 'disabled';
        }

        try {
            $existing = $this->digitax->forBusiness($tenantId, Module::SALES)
                ->sales()->findByTraderInvoiceNumber($sale->sale_number, $settings->etims_digitax_business_id);
            $this->storeResult($tenantId, $sale, SaleResult::from($existing));

            return 'found';
        } catch (DigitaxApiException $exception) {
            if ($exception->isNotFound()) {
                return 'not_found';
            }

            Log::warning('eTIMS replay lookup failed', [
                'tenant_id' => $tenantId,
                'sale_id' => $sale->id,
                'error' => $exception->getMessage(),
            ]);

            return $exception->isRetryable() ? 'retryable_error' : 'error';
        } catch (DigitaxConnectionException $exception) {
            Log::warning('eTIMS replay lookup failed', [
                'tenant_id' => $tenantId,
                'sale_id' => $sale->id,
                'error' => $exception->getMessage(),
            ]);

            return 'retryable_error';
        } catch (Throwable $exception) {
            report($exception);

            return 'error';
        }
    }

    public function getOfflineQrUrl(int $tenantId, string $saleNumber): ?string
    {
        try {
            return $this->digitax->offlineUrl($tenantId, $saleNumber);
        } catch (Throwable) {
            return null;
        }
    }

    public function applyCallback(int $tenantId, Sale $sale, DigitaxCallback $callback): EtimsInvoiceResult
    {
        abort_unless($callback->isSaleSync(), 422, 'Unsupported DigiTax callback event.');
        abort_unless((int) $sale->tenant_id === $tenantId, 404);
        $data = $callback->sale()->raw;
        $data['id'] ??= $data['digitax_id'] ?? null;

        return $this->storeResult($tenantId, $sale, SaleResult::from($data));
    }

    private function storeResult(int $tenantId, Sale $sale, SaleResult $result): EtimsInvoiceResult
    {
        $columns = $result->toColumns();
        $qrUrl = $result->qrUrl() ?? $this->getOfflineQrUrl($tenantId, $sale->sale_number);
        $columns['etims_status'] = $result->status();
        $columns['etims_offline_url'] = $columns['etims_offline_url'] ?? $qrUrl;
        $columns['etims_error'] = $result->errorMessage();
        $sale->forceFill($columns)->save();

        return new EtimsInvoiceResult(
            success: ! $result->isFailed(),
            status: $result->status(),
            receiptNumber: $result->raw['receipt_number'] ?? null,
            qrUrl: $qrUrl,
            error: $result->errorMessage(),
            retryable: false,
        );
    }

    private function failure(int $tenantId, Sale $sale, string $message, bool $retryable, ?int $retryAfterSeconds = null): EtimsInvoiceResult
    {
        Log::warning('eTIMS invoice submission failed', [
            'tenant_id' => $tenantId,
            'sale_id' => $sale->id,
            'error' => $message,
        ]);
        $status = $retryable ? 'pending' : 'failed';
        $sale->forceFill(['etims_status' => $status, 'etims_sync_status' => $status, 'etims_error' => mb_substr($message, 0, 4000)])->save();

        return new EtimsInvoiceResult(false, $status, error: $message, retryable: $retryable, retryAfterSeconds: $retryAfterSeconds);
    }

    private function taxCodeMatchesRate(string $code, float $rate): bool
    {
        return match ($code) {
            TaxType::STANDARD => abs($rate - 16.0) < 0.01,
            TaxType::REDUCED => abs($rate - 8.0) < 0.01,
            TaxType::EXEMPT, TaxType::ZERO_RATED, TaxType::NON_VAT => abs($rate) < 0.01,
            default => false,
        };
    }
}
