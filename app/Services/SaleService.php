<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Jobs\SubmitEtimsInvoiceJob;
use App\Models\CashierShift;
use App\Models\CatalogItem;
use App\Models\MpesaTransaction;
use App\Models\PharmacyBatch;
use App\Models\PlatformUser;
use App\Models\PosHeldOrder;
use App\Models\Product;
use App\Models\Register;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\WorkspaceAlert;
use App\Services\Etims\EtimsService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SaleService
{
    public function __construct(
        protected InventoryService $inventory,
        protected AccountingService $accounting,
        protected PharmacyService $pharmacy,
        protected ?StockConsumptionResolver $consumptionResolver = null,
    ) {
        $this->consumptionResolver ??= app(StockConsumptionResolver::class);
    }

    /**
     * Complete a POS sale transaction with items, stock deduction, and payments.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, array<string, mixed>>  $payments
     */
    public function createSale(
        Shop $shop,
        Register $register,
        User $user,
        array $items,
        array $payments,
        ?CashierShift $shift = null,
        ?string $notes = null,
        ?int $diningTableId = null,
        string $idempotencyKey = '',
        ?MpesaTransaction $verifiedMpesaTransaction = null
    ): Sale {
        abort_if(trim($idempotencyKey) === '' || strlen($idempotencyKey) > 100, 422, 'A valid idempotency key is required for every sale.');

        $idempotencyFingerprint = $this->checkoutFingerprint([
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $user->id,
            'shift_id' => $shift?->id,
            'dining_table_id' => $diningTableId,
            'items' => $items,
            'payments' => $payments,
            'notes' => $notes,
        ]);

        try {
            $sale = $this->inventory->runWithDeadlockRetry(function () use (
                $shop,
                $register,
                $user,
                $items,
                $payments,
                $shift,
                $notes,
                $diningTableId,
                $idempotencyKey,
                $idempotencyFingerprint,
                $verifiedMpesaTransaction
            ): Sale {
                $existing = Sale::withoutGlobalScopes()->where('tenant_id', $shop->tenant_id)
                    ->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    abort_unless(
                        hash_equals((string) $existing->idempotency_fingerprint, $idempotencyFingerprint),
                        409,
                        'This idempotency key was already used for a different checkout.'
                    );

                    if ($existing->status === 'completed') {
                        return $existing;
                    }
                    abort_unless($existing->status === 'pending_payment', 409, 'This checkout is not awaiting M-Pesa settlement.');
                }
                abort_if(empty($items), 422, 'Sale must contain at least one item.');
                abort_if(empty($payments), 422, 'Sale must contain at least one payment.');

                $subtotal = '0.00';
                $discountTotal = '0.00';
                $taxTotal = '0.00';
                $grandTotal = '0.00';
                $pharmacyDispensings = [];

                $saleNumber = 'SL-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));

                $hasMpesa = collect($payments)->contains(fn ($payment) => ($payment['method'] ?? null) === 'mpesa');
                if ($hasMpesa) {
                    abort_unless(
                        $existing !== null
                        && $verifiedMpesaTransaction?->status === MpesaTransaction::STATUS_CONFIRMED
                        && (int) $verifiedMpesaTransaction->sale_id === (int) $existing->id
                        && (int) $verifiedMpesaTransaction->tenant_id === (int) $shop->tenant_id
                        && (int) $verifiedMpesaTransaction->shop_id === (int) $shop->id,
                        403,
                        'M-Pesa sales can only be completed from their verified callback.'
                    );
                }

                $sale = $existing ?? Sale::query()->create([
                    'tenant_id' => $shop->tenant_id,
                    'shop_id' => $shop->id,
                    'register_id' => $register->id,
                    'cashier_shift_id' => $shift?->id,
                    'dining_table_id' => $diningTableId,
                    'user_id' => $user->id,
                    'sale_number' => $saleNumber,
                    'status' => 'completed',
                    'subtotal' => 0.00,
                    'discount_total' => 0.00,
                    'tax_total' => 0.00,
                    'grand_total' => 0.00,
                    'paid_total' => 0.00,
                    'change_due' => 0.00,
                    'payment_status' => 'pending',
                    'idempotency_key' => $idempotencyKey,
                    'idempotency_fingerprint' => $idempotencyFingerprint,
                    'notes' => $notes,
                ]);

                // Lock all referenced products and catalog items in deterministic ascending product_id order.
                $sortedProductIds = collect($items)
                    ->pluck('product_id')
                    ->map(fn ($id): int => (int) $id)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $lockedProducts = Product::withoutGlobalScopes()
                    ->where('tenant_id', $shop->tenant_id)
                    ->where('is_active', true)
                    ->whereIn('id', $sortedProductIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $lockedCatalogItems = CatalogItem::withoutGlobalScopes()
                    ->where('tenant_id', $shop->tenant_id)
                    ->whereIn('product_id', $sortedProductIds)
                    ->where('is_active', true)
                    ->orderBy('product_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('product_id');

                $resolverInputs = [];
                foreach ($items as $lineIndex => $itemData) {
                    $productId = (int) $itemData['product_id'];
                    $product = $lockedProducts->get($productId) ?? throw (new ModelNotFoundException)->setModel(Product::class, [$productId]);
                    $resolverInputs[$lineIndex] = [
                        'product' => $product,
                        'product_id' => $productId,
                        'quantity' => $this->inventory->normalizeDecimal($itemData['quantity'] ?? '1', 4),
                        'unit_id' => isset($itemData['unit_id']) ? (int) $itemData['unit_id'] : null,
                        'manual_consumptions' => is_array($itemData['manual_consumptions'] ?? null) ? $itemData['manual_consumptions'] : [],
                    ];
                }

                $resolvedBatch = $this->consumptionResolver->resolveBatch($shop, $resolverInputs, StockMovementType::SALE, validateStock: false);
                $allowNegativeStock = (bool) ($resolvedBatch['allow_negative_stock'] ?? false);

                $stockDeductions = [];
                $createdLineMap = [];

                foreach ($items as $lineIndex => $itemData) {
                    $productId = (int) $itemData['product_id'];
                    $product = $lockedProducts->get($productId) ?? throw (new ModelNotFoundException)->setModel(Product::class, [$productId]);
                    $catalogItem = $lockedCatalogItems->get($productId) ?? throw (new ModelNotFoundException)->setModel(CatalogItem::class, [$productId]);
                    abort_if(
                        $product->is_reusable && (! $product->track_stock || (int) $product->availability_period_hours < 1),
                        422,
                        'Reusable products must track stock and have a positive availability period.'
                    );
                    $qtyStr = $this->inventory->normalizeDecimal($itemData['quantity'] ?? '1', 4);
                    $qty = (float) $qtyStr;
                    if ($shop->tenant?->industry === 'pharmacy') {
                        abort_if(
                            ! empty($itemData['pharmacist_user_id']) && (int) $itemData['pharmacist_user_id'] !== (int) $user->id,
                            403,
                            'The dispensing pharmacist must authenticate as the cashier performing this checkout.'
                        );
                        $pharmacist = ! empty($itemData['pharmacist_user_id'])
                            ? $user
                            : null;
                        $batch = $this->pharmacy->validateItemForSale(
                            shop: $shop,
                            product: $product,
                            batchId: isset($itemData['batch_id']) ? (int) $itemData['batch_id'] : null,
                            authorizingPharmacist: $pharmacist,
                            quantity: $qty,
                            prescriptionId: isset($itemData['prescription_id']) ? (int) $itemData['prescription_id'] : null,
                        );
                        $pharmacyDispensings[] = [$product, $qty, $batch, $itemData, $pharmacist];
                    }
                    $unitPrice = (string) $catalogItem->selling_price;
                    $itemDiscount = (string) ($itemData['discount'] ?? '0.00');
                    $discountEnabled = $user->hasPermission('pos.discount.apply') || $user->hasPermission('pos.sale.discount');
                    $discountOverride = $user->hasPermission('pos.discount.override');
                    abort_if(bccomp($itemDiscount, '0.00', 2) > 0 && ! $discountEnabled && ! $discountOverride, 403, 'Discount permission required.');
                    $lineGross = bcmul($unitPrice, $qtyStr, 2);
                    abort_if(bccomp($itemDiscount, $lineGross, 2) > 0, 422, 'Discount cannot exceed item price.');
                    if (bccomp($itemDiscount, '0.00', 2) > 0 && ! $discountOverride) {
                        $discountCapPercent = number_format((float) config('pos.max_discount_percent', 10), 2, '.', '');
                        $discountCap = bcdiv(bcmul($lineGross, $discountCapPercent, 4), '100.00', 2);
                        abort_if(bccomp($itemDiscount, $discountCap, 2) > 0, 422, 'Discount exceeds the cashier discount limit. Supervisor approval is required.');
                    }

                    $lineSub = bcsub(bcmul($unitPrice, $qtyStr, 4), $itemDiscount, 2);

                    // Tax calculation
                    $taxRate = (string) $catalogItem->tax_rate;
                    if ($catalogItem->tax_type === 'inclusive' && (float) $taxRate > 0) {
                        // Tax included: tax = lineSub - (lineSub / (1 + rate/100))
                        $divisor = bcadd('1', bcdiv($taxRate, '100', 8), 8);
                        $net = $this->inventory->roundDecimal(bcdiv($lineSub, $divisor, 8), 2);
                        $taxAmount = bcsub($lineSub, $net, 2);
                        $lineTotal = $lineSub;
                    } elseif ($catalogItem->tax_type === 'exclusive' && (float) $taxRate > 0) {
                        $taxAmount = $this->inventory->roundDecimal(bcmul($lineSub, bcdiv($taxRate, '100', 8), 8), 2);
                        $lineTotal = bcadd($lineSub, $taxAmount, 2);
                    } else {
                        $taxAmount = '0.00';
                        $lineTotal = $lineSub;
                    }

                    $lineResolution = $resolvedBatch['lines'][$lineIndex];
                    $movementGroupId = $lineResolution['movement_group_id'];
                    $recipeVersionId = $lineResolution['recipe_version_id'];

                    $saleItem = SaleItem::query()->create([
                        'sale_id' => $sale->id,
                        'product_id' => $product->id,
                        'recipe_version_id' => $recipeVersionId,
                        'movement_group_id' => $movementGroupId,
                        'product_name' => $product->name,
                        'quantity' => $qtyStr,
                        'unit_cost' => $lineResolution['unit_cost'],
                        'cogs_total' => $lineResolution['cogs_total'],
                        'unit_price' => $unitPrice,
                        'discount_amount' => $itemDiscount,
                        'tax_rate' => $taxRate,
                        'tax_amount' => $taxAmount,
                        'total_price' => $lineTotal,
                        'etims_tax_type_code' => $catalogItem->etims_tax_type_code,
                        'etims_item_class_code' => $catalogItem->etims_item_class_code,
                        'etims_item_type_code' => $catalogItem->etims_item_type_code,
                        'availability_release_at' => $product->is_reusable && $product->track_stock
                            ? now()->addHours((int) $product->availability_period_hours)
                            : null,
                    ]);

                    if ($lineResolution['deductions'] !== []) {
                        $createdLineMap[$movementGroupId] = $saleItem;
                        foreach ($lineResolution['deductions'] as $deduction) {
                            $stockDeductions[] = [
                                'product' => $deduction['product'],
                                'quantity_delta' => $deduction['quantity_delta'],
                                'type' => StockMovementType::SALE,
                                'movement_group_id' => $movementGroupId,
                                'idempotency_key' => "sale:{$sale->id}:line:{$lineIndex}:comp:{$deduction['product_id']}",
                                'unit_id' => $deduction['unit_id'],
                                'quantity_in_unit' => $deduction['quantity_in_unit'],
                                'allow_negative_stock' => $allowNegativeStock,
                                'reason' => "POS Sale #{$saleNumber} ({$product->name})",
                                'reference_type' => 'Sale',
                                'reference_id' => (string) $sale->id,
                            ];
                        }
                    }

                    $subtotal = bcadd($subtotal, $lineSub, 2);
                    $discountTotal = bcadd($discountTotal, $itemDiscount, 2);
                    $taxTotal = bcadd($taxTotal, $taxAmount, 2);
                    $grandTotal = bcadd($grandTotal, $lineTotal, 2);
                }

                if ($stockDeductions !== []) {
                    $movements = $this->inventory->adjustStockBatch($shop, $stockDeductions, $user);
                    $costByGroup = [];
                    foreach ($movements as $movement) {
                        if ($movement->movement_group_id) {
                            $costByGroup[$movement->movement_group_id] = bcadd(
                                $costByGroup[$movement->movement_group_id] ?? '0.0000',
                                (string) ($movement->cost_total ?? '0.0000'),
                                4
                            );
                        }
                    }
                    foreach ($createdLineMap as $groupId => $lineModel) {
                        $groupCost = $costByGroup[$groupId] ?? '0.0000';
                        $lineCogs = $this->inventory->roundDecimal($groupCost, 2);
                        $lineQty = $this->inventory->normalizeDecimal((string) $lineModel->quantity, 4);
                        $effectiveUnitCost = bccomp($lineQty, '0.0000', 4) > 0
                            ? $this->inventory->roundDecimal(bcdiv($groupCost, $lineQty, 8), 2)
                            : $lineModel->unit_cost;

                        $lineModel->update([
                            'unit_cost' => $effectiveUnitCost,
                            'cogs_total' => $lineCogs,
                        ]);
                    }
                }

                foreach ($pharmacyDispensings as [$product, $qty, $batch, $itemData, $pharmacist]) {
                    if ($batch instanceof PharmacyBatch) {
                        $this->pharmacy->recordSaleDispensing(
                            shop: $shop,
                            user: $user,
                            product: $product,
                            quantity: $qty,
                            batch: $batch,
                            sale: $sale,
                            prescriptionId: isset($itemData['prescription_id']) ? (int) $itemData['prescription_id'] : null,
                            verifiedBy: $pharmacist,
                        );
                    }
                }

                // Record Payments
                $paidTotal = '0.00';
                $creditTotal = '0.00';
                $cashAmount = '0.00';
                $mpesaAmount = '0.00';
                $cardAmount = '0.00';

                foreach ($payments as $paymentData) {
                    $amount = (string) $paymentData['amount'];
                    $method = $paymentData['method'];

                    if ($method === 'credit') {
                        abort_if(! $user->hasPermission('pos.sale.credit'), 403, 'Credit sale permission required.');
                        $creditTotal = bcadd($creditTotal, $amount, 2);
                        SalePayment::query()->create([
                            'sale_id' => $sale->id,
                            'payment_method' => 'credit',
                            'amount' => $amount,
                            'reference' => $paymentData['reference'] ?? null,
                            'metadata' => ['status' => 'outstanding'],
                        ]);

                        continue;
                    }
                    abort_if(in_array($method, ['card', 'cheque'], true), 422, 'This payment method requires a verified provider settlement before checkout.');
                    abort_if($method === 'mpesa' && ! $hasMpesa, 422, 'M-Pesa settlement is not verified.');
                    abort_if(bccomp($amount, '0.00', 2) <= 0, 422, 'Payment amount must be positive.');

                    SalePayment::query()->create([
                        'sale_id' => $sale->id,
                        'payment_method' => $method,
                        'amount' => $amount,
                        'reference' => $method === 'mpesa'
                            ? $verifiedMpesaTransaction?->provider_receipt
                            : ($paymentData['reference'] ?? null),
                        'metadata' => $method === 'mpesa'
                            ? ['mpesa_transaction_id' => $verifiedMpesaTransaction?->id]
                            : ($paymentData['metadata'] ?? null),
                    ]);

                    $paidTotal = bcadd($paidTotal, $amount, 2);

                    if ($method === 'cash') {
                        $cashAmount = bcadd($cashAmount, $amount, 2);
                    } elseif ($method === 'mpesa') {
                        $mpesaAmount = bcadd($mpesaAmount, $amount, 2);
                    } elseif ($method === 'card') {
                        $cardAmount = bcadd($cardAmount, $amount, 2);
                    }
                }

                $settledTotal = bcadd($paidTotal, $creditTotal, 2);
                $hasCredit = bccomp($creditTotal, '0.00', 2) > 0;
                abort_if($hasCredit
                    ? bccomp($settledTotal, $grandTotal, 2) !== 0
                    : bccomp($paidTotal, $grandTotal, 2) < 0,
                    422,
                    'Tender must settle the total or explicitly record the exact balance as authorized credit.');

                $changeDue = bccomp($paidTotal, $grandTotal, 2) > 0 ? bcsub($paidTotal, $grandTotal, 2) : '0.00';
                $paidTotalAfterChange = bcsub($paidTotal, $changeDue, 2);

                // Actual cash received into drawer is payment minus change
                $netCash = bccomp($cashAmount, $changeDue, 2) >= 0 ? bcsub($cashAmount, $changeDue, 2) : $cashAmount;

                $sale->update([
                    'status' => 'completed',
                    'subtotal' => $subtotal,
                    'discount_total' => $discountTotal,
                    'tax_total' => $taxTotal,
                    'grand_total' => $grandTotal,
                    'paid_total' => $paidTotalAfterChange,
                    'change_due' => $changeDue,
                    'payment_status' => bccomp($creditTotal, '0.00', 2) > 0 ? 'credit' : 'paid',
                    'pending_checkout_data' => null,
                ]);

                // Update Cashier Shift if attached (lock row so concurrent settlements never lose increments)
                if ($shift) {
                    $lockedShift = CashierShift::withoutGlobalScopes()->lockForUpdate()->find($shift->id);
                    if ($lockedShift) {
                        $lockedShift->update([
                            'cash_sales' => bcadd((string) $lockedShift->cash_sales, $netCash, 2),
                            'mpesa_sales' => bcadd((string) $lockedShift->mpesa_sales, $mpesaAmount, 2),
                            'card_sales' => bcadd((string) $lockedShift->card_sales, $cardAmount, 2),
                        ]);
                    }
                }

                // Record double-entry general ledger journal entry
                $this->accounting->recordSaleJournal($sale);
                app(TenantFinancialAuditRecorder::class)->record(
                    (int) $sale->tenant_id, (int) $sale->shop_id, (int) $user->id,
                    Sale::class, $sale->id, 'sale.created', null,
                    ['status' => $sale->status, 'grand_total' => $sale->grand_total, 'paid_total' => $sale->paid_total, 'payment_status' => $sale->payment_status]
                );

                return $sale;
            });
            $this->dispatchEtimsInvoiceIfEnabled($sale);

            return $sale;
        } catch (QueryException $exception) {
            $message = strtolower($exception->getMessage());
            if (str_contains($message, 'unique') || str_contains($message, 'duplicate')) {
                $existing = Sale::withoutGlobalScopes()->where('tenant_id', $shop->tenant_id)
                    ->where('idempotency_key', $idempotencyKey)->first();
                if ($existing && hash_equals((string) $existing->idempotency_fingerprint, $idempotencyFingerprint)) {
                    $this->dispatchEtimsInvoiceIfEnabled($existing);

                    return $existing;
                }
            }

            throw $exception;
        }
    }

    private function dispatchEtimsInvoiceIfEnabled(Sale $sale): void
    {
        try {
            if (! app(EtimsService::class)->isEnabled((int) $sale->tenant_id)) {
                return;
            }
            if (in_array($sale->etims_status, ['complete', 'pending', 'queued'], true)) {
                return;
            }

            $sale->forceFill(['etims_status' => 'queued', 'etims_sync_status' => 'queued', 'etims_error' => null])->save();
            SubmitEtimsInvoiceJob::dispatch((int) $sale->tenant_id, (int) $sale->id)->afterCommit();
        } catch (\Throwable $exception) {
            // Fiscalization must never roll back or interrupt a completed POS checkout.
            $sale->forceFill(['etims_status' => 'failed', 'etims_sync_status' => 'failed', 'etims_error' => 'Could not enqueue DigiTax invoice submission.'])->save();
            Log::error('Could not enqueue eTIMS invoice submission', [
                'tenant_id' => $sale->tenant_id,
                'sale_id' => $sale->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /** @param array<string, mixed> $checkout */
    private function checkoutFingerprint(array $checkout): string
    {
        $canonicalize = function (array $value) use (&$canonicalize): array {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $canonicalize($item);
                }
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            return $value;
        };

        return hash('sha256', json_encode($canonicalize($checkout), JSON_THROW_ON_ERROR));
    }

    /** Create a server-priced pending sale before sending the customer's STK prompt. */
    public function createPendingMpesaSale(
        Shop $shop,
        Register $register,
        User $user,
        array $items,
        CashierShift $shift,
        ?string $notes,
        ?int $diningTableId,
        string $idempotencyKey,
        string $cashAmount = '0.00',
        ?int $saleId = null
    ): Sale {
        abort_if(trim($idempotencyKey) === '' || strlen($idempotencyKey) > 100, 422, 'A valid idempotency key is required for every sale.');
        abort_if(empty($items), 422, 'Sale must contain at least one item.');
        $totals = $this->previewMpesaTotal($shop, $user, $items);
        $grandTotal = $totals['grand_total'];
        $cashAmount = number_format((float) $cashAmount, 2, '.', '');
        abort_if(bccomp($cashAmount, '0.00', 2) < 0 || bccomp($cashAmount, $grandTotal, 2) >= 0, 422, 'Cash portion must be less than the bill total.');
        $mpesaAmount = bcsub($grandTotal, $cashAmount, 2);
        abort_if(bccomp($mpesaAmount, number_format((float) ceil((float) $mpesaAmount), 2, '.', ''), 2) !== 0, 422, 'The M-Pesa portion must be a whole number of shillings. Adjust the cash portion.');

        $payments = [];
        if (bccomp($cashAmount, '0.00', 2) > 0) {
            $payments[] = ['method' => 'cash', 'amount' => $cashAmount, 'reference' => null];
        }
        $payments[] = ['method' => 'mpesa', 'amount' => $mpesaAmount, 'reference' => null];
        $fingerprint = $this->checkoutFingerprint([
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $user->id,
            'shift_id' => $shift->id,
            'dining_table_id' => $diningTableId,
            'items' => $items,
            'payments' => $payments,
            'notes' => $notes,
        ]);
        $payload = [
            'items' => $items,
            'payments' => $payments,
            'notes' => $notes,
            'dining_table_id' => $diningTableId,
        ];

        return DB::transaction(function () use ($shop, $register, $user, $shift, $items, $notes, $diningTableId, $idempotencyKey, $fingerprint, $payload, $totals, $saleId): Sale {
            $existing = $saleId !== null
                ? Sale::withoutGlobalScopes()->where('tenant_id', $shop->tenant_id)->lockForUpdate()->findOrFail($saleId)
                : Sale::withoutGlobalScopes()->where('tenant_id', $shop->tenant_id)->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->shop_id === (int) $shop->id && (int) $existing->user_id === (int) $user->id, 403, 'You cannot reuse this pending checkout.');
                abort_unless(hash_equals((string) $existing->idempotency_fingerprint, $fingerprint), 409, 'This idempotency key was already used for a different checkout.');
                abort_unless($existing->status === 'pending_payment', 409, 'This checkout has already been completed or cancelled.');
                $sale = $existing;
            } else {
                $sale = Sale::query()->create([
                    'tenant_id' => $shop->tenant_id,
                    'shop_id' => $shop->id,
                    'register_id' => $register->id,
                    'cashier_shift_id' => $shift->id,
                    'dining_table_id' => $diningTableId,
                    'user_id' => $user->id,
                    'sale_number' => 'SL-'.now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                    'status' => 'pending_payment',
                    'subtotal' => $totals['subtotal'],
                    'discount_total' => $totals['discount_total'],
                    'tax_total' => $totals['tax_total'],
                    'grand_total' => $totals['grand_total'],
                    'paid_total' => '0.00',
                    'change_due' => '0.00',
                    'payment_status' => 'pending',
                    'idempotency_key' => $idempotencyKey,
                    'idempotency_fingerprint' => $fingerprint,
                    'pending_checkout_data' => $payload,
                    'notes' => $notes,
                ]);
            }

            $this->inventory->reserveForPendingSale($sale, $items, $user);

            return $sale;
        });
    }

    public function releasePendingMpesaStock(Sale $sale): void
    {
        $this->inventory->settlePendingSaleReservation($sale, 'released');
    }

    /** Mark a provider-confirmed failure and release its checkout reservation when no other attempt is active. */
    public function markMpesaAttemptFailed(int $transactionId, string $resultCode, ?string $resultDescription = null): void
    {
        DB::transaction(function () use ($transactionId, $resultCode, $resultDescription): void {
            $transaction = MpesaTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            if (! in_array($transaction->status, MpesaTransaction::CALLBACK_SETTLEABLE_STATUSES, true)) {
                return;
            }

            $transaction->forceFill([
                'status' => MpesaTransaction::STATUS_FAILED,
                'result_code' => substr($resultCode, 0, 24),
                'result_description' => $resultDescription === null ? null : substr($resultDescription, 0, 5000),
            ])->save();

            if (! $transaction->sale_id) {
                return;
            }

            $activeAttempt = MpesaTransaction::query()
                ->where('sale_id', $transaction->sale_id)
                ->where('id', '!=', $transaction->id)
                ->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)
                ->exists();
            if ($activeAttempt) {
                return;
            }

            $sale = Sale::withoutGlobalScopes()->lockForUpdate()->find($transaction->sale_id);
            if (! $sale || $sale->status !== 'pending_payment') {
                return;
            }

            $this->releasePendingMpesaStock($sale);
            PosHeldOrder::withoutGlobalScopes()
                ->where('tenant_id', $transaction->tenant_id)
                ->where('pending_sale_id', $sale->id)
                ->update(['status' => 'held', 'pending_sale_id' => null]);
        });
    }

    /** Escalate an unresolved payment without releasing its reserved stock or allowing a retry. */
    public function flagMpesaManualReview(int $transactionId, string $reason): void
    {
        $saleId = DB::transaction(function () use ($transactionId, $reason): ?int {
            $transaction = MpesaTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            if (! in_array($transaction->status, [
                MpesaTransaction::STATUS_PENDING,
                MpesaTransaction::STATUS_UNKNOWN,
                MpesaTransaction::STATUS_TIMED_OUT,
                MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT,
            ], true) || $transaction->manual_review_at !== null) {
                return null;
            }

            $transaction->forceFill([
                'status' => $transaction->status === MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT
                    ? MpesaTransaction::STATUS_MANUAL_REVIEW
                    : MpesaTransaction::STATUS_UNKNOWN,
                'manual_review_at' => now(),
                'result_description' => substr($reason, 0, 5000),
            ])->save();

            return $transaction->sale_id ? (int) $transaction->sale_id : null;
        });

        if (! $saleId) {
            return;
        }

        $sale = Sale::withoutGlobalScopes()->find($saleId);
        $cashier = $sale ? User::withoutGlobalScopes()->find($sale->user_id) : null;
        $cashier?->notify(new WorkspaceAlert([
            'title' => 'M-Pesa payment needs manual review',
            'message' => "Payment status for sale {$sale->sale_number} is unresolved. Stock remains reserved; do not retry this checkout until it is reviewed.",
            'url' => route('tenant.pos.sales'),
            'kind' => 'payment',
        ]));
        $message = "Payment status for sale {$sale?->sale_number} is unresolved. Reserved stock remains held; investigate before any retry.";
        PlatformUser::query()->where('status', 'active')->get()
            ->filter(fn (PlatformUser $user): bool => $user->hasPermission('platform.billing.subscriptions.manage'))
            ->each(fn (PlatformUser $user) => $user->notify(new WorkspaceAlert([
                'title' => 'M-Pesa payment requires manual review',
                'message' => $message,
                'url' => route('platform.mpesa.refunds.index'),
                'kind' => 'payment',
            ])));
        Log::warning('M-Pesa transaction escalated for manual review.', [
            'transaction_id' => $transactionId,
            'sale_id' => $saleId,
            'reason' => substr($reason, 0, 500),
        ]);
    }

    /** Finalize a pending sale only from its persisted, confirmed M-Pesa transaction. */
    public function finalizeVerifiedMpesaSale(MpesaTransaction $transaction): Sale
    {
        return DB::transaction(function () use ($transaction): Sale {
            $lockedTransaction = MpesaTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            abort_unless($lockedTransaction->status === MpesaTransaction::STATUS_CONFIRMED && $lockedTransaction->sale_id, 409, 'Confirmed POS M-Pesa transaction is required.');
            $sale = Sale::withoutGlobalScopes()->lockForUpdate()->findOrFail($lockedTransaction->sale_id);
            if ($sale->status === 'completed') {
                $sameSettlement = $sale->payments->contains(fn (SalePayment $payment): bool => $payment->payment_method === 'mpesa'
                    && (int) data_get($payment->metadata, 'mpesa_transaction_id') === (int) $lockedTransaction->id
                );
                abort_unless($sameSettlement, 409, 'Another M-Pesa attempt already completed this sale.');

                return $sale;
            }
            abort_unless($sale->status === 'pending_payment', 409, 'Sale is no longer awaiting payment.');
            $payload = $sale->pending_checkout_data;
            $payments = is_array($payload) ? ($payload['payments'] ?? []) : [];
            $mpesaPayment = collect($payments)->firstWhere('method', 'mpesa');
            abort_unless((int) $sale->tenant_id === (int) $lockedTransaction->tenant_id
                && (int) $sale->shop_id === (int) $lockedTransaction->shop_id
                && is_array($mpesaPayment)
                && bccomp((string) $mpesaPayment['amount'], (string) $lockedTransaction->amount, 2) === 0,
                422,
                'Verified M-Pesa amount or tenant scope does not match the pending sale balance.');

            abort_unless(is_array($payload) && isset($payload['items'], $payload['payments']), 409, 'Pending checkout details are unavailable.');
            $previousTenant = TenantContext::getTenant();
            $previousShop = ShopContext::getShop();
            $previousAllowAllTenants = TenantContext::allowsAllTenants();
            $previousAllowAllShops = ShopContext::allowsAllShops();
            $saleShop = Shop::withoutGlobalScopes()->where('tenant_id', $sale->tenant_id)->findOrFail($sale->shop_id);
            TenantContext::setTenant($sale->tenant);
            ShopContext::setShop($saleShop);
            try {
                $user = User::withoutGlobalScopes()->where('tenant_id', $sale->tenant_id)->findOrFail($sale->user_id);
                $register = Register::withoutGlobalScopes()->where('tenant_id', $sale->tenant_id)->where('shop_id', $saleShop->id)->findOrFail($sale->register_id);
                $shift = $sale->cashier_shift_id
                    ? CashierShift::withoutGlobalScopes()->where('tenant_id', $sale->tenant_id)->find($sale->cashier_shift_id)
                    : null;
                // A callback may arrive after the timeout job released the reservation.
                // Reacquire atomically; if unavailable the paid attempt is flagged for refund.
                $this->inventory->reserveForPendingSale($sale, $payload['items'], $user);
                $this->inventory->settlePendingSaleReservation($sale, 'consumed');

                $completedSale = $this->createSale(
                    shop: $saleShop,
                    register: $register,
                    user: $user,
                    items: $payload['items'],
                    payments: $payload['payments'],
                    shift: $shift,
                    notes: $payload['notes'] ?? $sale->notes,
                    diningTableId: $sale->dining_table_id ? (int) $sale->dining_table_id : null,
                    idempotencyKey: (string) $sale->idempotency_key,
                    verifiedMpesaTransaction: $lockedTransaction,
                );
                PosHeldOrder::withoutGlobalScopes()
                    ->where('tenant_id', $sale->tenant_id)
                    ->where('pending_sale_id', $sale->id)
                    ->update([
                        'status' => 'completed',
                        'completed_sale_id' => $completedSale->id,
                        'pending_sale_id' => null,
                        'completed_at' => now(),
                    ]);

                return $completedSale;
            } finally {
                if ($previousAllowAllTenants) {
                    TenantContext::allowAllTenants();
                } else {
                    TenantContext::setTenant($previousTenant);
                }
                if ($previousAllowAllShops) {
                    ShopContext::allowAllShops();
                } else {
                    ShopContext::setShop($previousShop);
                }
            }
        });
    }

    /** @param array<int, array<string, mixed>> $items @return array{subtotal: string, discount_total: string, tax_total: string, grand_total: string} */
    private function previewMpesaTotal(Shop $shop, User $user, array $items): array
    {
        $subtotal = $discountTotal = $taxTotal = $grandTotal = '0.00';
        foreach ($items as $itemData) {
            $product = Product::query()->where('tenant_id', $shop->tenant_id)->where('is_active', true)->findOrFail($itemData['product_id']);
            $catalogItem = CatalogItem::query()->where('tenant_id', $shop->tenant_id)
                ->where('product_id', $product->id)->where('is_active', true)->firstOrFail();
            $qty = number_format((float) ($itemData['quantity'] ?? 1), 4, '.', '');
            if ($shop->tenant?->industry === 'pharmacy') {
                $pharmacist = ! empty($itemData['pharmacist_user_id']) ? User::query()->findOrFail((int) $itemData['pharmacist_user_id']) : null;
                $this->pharmacy->validateItemForSale(
                    shop: $shop,
                    product: $product,
                    batchId: isset($itemData['batch_id']) ? (int) $itemData['batch_id'] : null,
                    authorizingPharmacist: $pharmacist,
                    quantity: (float) $qty,
                    prescriptionId: isset($itemData['prescription_id']) ? (int) $itemData['prescription_id'] : null,
                );
            }
            $discount = (string) ($itemData['discount'] ?? '0.00');
            $discountAllowed = $user->hasPermission('pos.discount.apply') || $user->hasPermission('pos.sale.discount') || $user->hasPermission('pos.discount.override');
            abort_if(bccomp($discount, '0.00', 2) > 0 && ! $discountAllowed, 403, 'Discount permission required.');
            $gross = bcmul((string) $catalogItem->selling_price, $qty, 2);
            abort_if(bccomp($discount, $gross, 2) > 0, 422, 'Discount cannot exceed item price.');
            if (bccomp($discount, '0.00', 2) > 0 && ! $user->hasPermission('pos.discount.override')) {
                $cap = bcdiv(bcmul($gross, number_format((float) config('pos.max_discount_percent', 10), 2, '.', ''), 4), '100.00', 2);
                abort_if(bccomp($discount, $cap, 2) > 0, 422, 'Discount exceeds the cashier discount limit.');
            }
            $lineSubtotal = bcsub(bcmul((string) $catalogItem->selling_price, $qty, 4), $discount, 2);
            $rate = (string) $catalogItem->tax_rate;
            if ($catalogItem->tax_type === 'inclusive' && (float) $rate > 0) {
                $divisor = bcadd('1', bcdiv($rate, '100', 8), 8);
                $net = $this->inventory->roundDecimal(bcdiv($lineSubtotal, $divisor, 8), 2);
                $lineTax = bcsub($lineSubtotal, $net, 2);
                $lineTotal = $lineSubtotal;
            } elseif ($catalogItem->tax_type === 'exclusive' && (float) $rate > 0) {
                $lineTax = $this->inventory->roundDecimal(bcmul($lineSubtotal, bcdiv($rate, '100', 8), 8), 2);
                $lineTotal = bcadd($lineSubtotal, $lineTax, 2);
            } else {
                $lineTax = '0.00';
                $lineTotal = $lineSubtotal;
            }
            $subtotal = bcadd($subtotal, $lineSubtotal, 2);
            $discountTotal = bcadd($discountTotal, $discount, 2);
            $taxTotal = bcadd($taxTotal, $lineTax, 2);
            $grandTotal = bcadd($grandTotal, $lineTotal, 2);
        }

        return ['subtotal' => $subtotal, 'discount_total' => $discountTotal, 'tax_total' => $taxTotal, 'grand_total' => $grandTotal];
    }

    /**
     * Void a completed sale and reverse stock deductions, shift totals, pharmacy dispensing, and accounting.
     */
    public function voidSale(Sale $sale, User $user, string $reason): Sale
    {
        return $this->inventory->runWithDeadlockRetry(function () use ($sale, $user, $reason): Sale {
            $lockedSale = Sale::withoutGlobalScopes()
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($lockedSale->isCompleted(), 422, 'Only completed sales can be voided.');

            $alreadyVoidedInLedger = StockMovement::withoutGlobalScopes()
                ->where('tenant_id', $lockedSale->tenant_id)
                ->where('shop_id', $lockedSale->shop_id)
                ->whereIn('reference_type', ['Sale', Sale::class])
                ->where('reference_id', (string) $lockedSale->id)
                ->where('type', StockMovementType::VOID->value)
                ->lockForUpdate()
                ->exists();
            abort_if($alreadyVoidedInLedger, 422, 'This sale has already been voided in the inventory ledger.');

            $shop = Shop::withoutGlobalScopes()->findOrFail($lockedSale->shop_id);
            $saleItems = SaleItem::query()
                ->where('sale_id', $lockedSale->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Identify exact original sale stock movements instead of blindly adding SaleItem quantities.
            $originalSaleMovements = StockMovement::withoutGlobalScopes()
                ->where('tenant_id', $lockedSale->tenant_id)
                ->where('shop_id', $lockedSale->shop_id)
                ->whereIn('reference_type', ['Sale', Sale::class])
                ->where('reference_id', (string) $lockedSale->id)
                ->where('type', StockMovementType::SALE->value)
                ->orderBy('product_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Subtract any reusable_return quantities already processed by the scheduler for this sale's items.
            $saleItemIds = $saleItems->pluck('id')->map(fn ($id): string => (string) $id)->all();
            $alreadyReturnedByProduct = [];
            if ($saleItemIds !== []) {
                $reusableReturns = StockMovement::withoutGlobalScopes()
                    ->where('tenant_id', $lockedSale->tenant_id)
                    ->where('shop_id', $lockedSale->shop_id)
                    ->where('reference_type', 'SaleItem')
                    ->whereIn('reference_id', $saleItemIds)
                    ->where('type', StockMovementType::REUSABLE_RETURN->value)
                    ->lockForUpdate()
                    ->get();

                foreach ($reusableReturns as $returnMovement) {
                    $pid = (int) $returnMovement->product_id;
                    $qty = $this->inventory->normalizeDecimal((string) $returnMovement->quantity, 4);
                    if (bccomp($qty, '0.0000', 4) > 0) {
                        $alreadyReturnedByProduct[$pid] = isset($alreadyReturnedByProduct[$pid])
                            ? bcadd($alreadyReturnedByProduct[$pid], $qty, 4)
                            : $qty;
                    }
                }
            }

            // Aggregate deducted quantities and actual cost snapshots per product from the original sale movements.
            $deductedByProduct = [];
            $costByProduct = [];
            foreach ($originalSaleMovements as $movement) {
                $pid = (int) $movement->product_id;
                $rawQty = $this->inventory->normalizeDecimal((string) $movement->quantity, 4);
                if (bccomp($rawQty, '0.0000', 4) >= 0) {
                    continue;
                }
                $absQty = ltrim($rawQty, '-');
                $deductedByProduct[$pid] = isset($deductedByProduct[$pid])
                    ? bcadd($deductedByProduct[$pid], $absQty, 4)
                    : $absQty;

                $movementCost = $movement->cost_total !== null
                    ? $this->inventory->normalizeDecimal((string) $movement->cost_total, 4)
                    : bcmul($absQty, $this->inventory->normalizeDecimal((string) ($movement->unit_cost ?? '0.00'), 4), 4);
                $costByProduct[$pid] = isset($costByProduct[$pid])
                    ? bcadd($costByProduct[$pid], $movementCost, 4)
                    : $movementCost;
            }

            ksort($deductedByProduct, SORT_NUMERIC);
            $products = $deductedByProduct !== []
                ? Product::withoutGlobalScopes()
                    ->where('tenant_id', $lockedSale->tenant_id)
                    ->whereIn('id', array_keys($deductedByProduct))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id')
                : collect();

            $voidGroupId = (string) Str::ulid();
            $restorations = [];
            foreach ($deductedByProduct as $productId => $deductedQty) {
                $alreadyReturned = $alreadyReturnedByProduct[$productId] ?? '0.0000';
                $toRestore = bcsub($deductedQty, $alreadyReturned, 4);
                if (bccomp($toRestore, '0.0000', 4) <= 0) {
                    continue;
                }
                $product = $products->get($productId);
                if (! $product) {
                    continue;
                }
                $totalProductCost = $costByProduct[$productId] ?? '0.0000';
                $restoreUnitCost = bccomp($deductedQty, '0.0000', 4) > 0
                    ? bcdiv($totalProductCost, $deductedQty, 4)
                    : $this->inventory->normalizeDecimal((string) $product->cost_price, 4);

                $restorations[] = [
                    'product' => $product,
                    'quantity_delta' => $toRestore,
                    'type' => StockMovementType::VOID,
                    'movement_group_id' => $voidGroupId,
                    'idempotency_key' => "void:{$lockedSale->id}:{$productId}",
                    'unit_cost' => $restoreUnitCost,
                    'reason' => "Void Sale #{$lockedSale->sale_number}: {$reason}",
                    'reference_type' => 'Sale',
                    'reference_id' => (string) $lockedSale->id,
                ];
            }

            if ($restorations !== []) {
                $this->inventory->adjustStockBatch($shop, $restorations, $user);
            }

            // Mark pending reusable release schedules as closed so scheduled release never double-restores.
            $now = now();
            foreach ($saleItems as $saleItem) {
                if ($saleItem->availability_release_at !== null && $saleItem->availability_released_at === null) {
                    $saleItem->forceFill(['availability_released_at' => $now])->save();
                }
            }

            // Reverse pharmacy batch and prescription dispensing logs if any.
            $this->pharmacy->reverseSaleDispensing($lockedSale, $user, $reason);

            // Reverse open cashier shift totals consistently.
            if ($lockedSale->cashier_shift_id) {
                $shift = CashierShift::withoutGlobalScopes()
                    ->where('tenant_id', $lockedSale->tenant_id)
                    ->whereKey($lockedSale->cashier_shift_id)
                    ->lockForUpdate()
                    ->first();

                if ($shift && $shift->status === 'open') {
                    $payments = SalePayment::query()
                        ->where('sale_id', $lockedSale->id)
                        ->orderBy('id')
                        ->get();

                    $cashAmount = '0.00';
                    $mpesaAmount = '0.00';
                    $cardAmount = '0.00';
                    foreach ($payments as $payment) {
                        $amt = $this->inventory->normalizeDecimal((string) $payment->amount, 2);
                        if ($payment->payment_method === 'cash') {
                            $cashAmount = bcadd($cashAmount, $amt, 2);
                        } elseif ($payment->payment_method === 'mpesa') {
                            $mpesaAmount = bcadd($mpesaAmount, $amt, 2);
                        } elseif ($payment->payment_method === 'card') {
                            $cardAmount = bcadd($cardAmount, $amt, 2);
                        }
                    }

                    $changeDue = $this->inventory->normalizeDecimal((string) ($lockedSale->change_due ?? '0.00'), 2);
                    $netCash = bccomp($cashAmount, $changeDue, 2) >= 0 ? bcsub($cashAmount, $changeDue, 2) : $cashAmount;

                    $newCashSales = bcsub($this->inventory->normalizeDecimal((string) $shift->cash_sales, 2), $netCash, 2);
                    $newMpesaSales = bcsub($this->inventory->normalizeDecimal((string) $shift->mpesa_sales, 2), $mpesaAmount, 2);
                    $newCardSales = bcsub($this->inventory->normalizeDecimal((string) $shift->card_sales, 2), $cardAmount, 2);

                    $shift->cash_sales = bccomp($newCashSales, '0.00', 2) < 0 ? '0.00' : $newCashSales;
                    $shift->mpesa_sales = bccomp($newMpesaSales, '0.00', 2) < 0 ? '0.00' : $newMpesaSales;
                    $shift->card_sales = bccomp($newCardSales, '0.00', 2) < 0 ? '0.00' : $newCardSales;
                    $shift->expected_cash = $shift->calculateExpectedCash();
                    $shift->save();
                }
            }

            $lockedSale->update([
                'status' => 'voided',
                'notes' => trim(($lockedSale->notes ?? '')."\nVoid reason: {$reason}"),
            ]);

            app(TenantFinancialAuditRecorder::class)->record(
                (int) $lockedSale->tenant_id,
                (int) $lockedSale->shop_id,
                (int) $user->id,
                Sale::class,
                $lockedSale->id,
                'sale.voided',
                ['status' => 'completed', 'grand_total' => $lockedSale->grand_total],
                ['status' => 'voided', 'grand_total' => $lockedSale->grand_total, 'reason' => $reason]
            );

            // Reverse double-entry general ledger journal entry exactly once.
            $this->accounting->voidSaleJournal($lockedSale, $user, $reason);

            return $lockedSale->fresh();
        });
    }
}
