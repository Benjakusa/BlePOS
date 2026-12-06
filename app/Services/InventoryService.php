<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Models\AgrovetProduct;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\GaragePart;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleStockReservation;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /**
     * Adjust stock level for a product in a shop with an immutable movement record.
     */
    public function adjustStock(
        Product $product,
        Shop $shop,
        float|string $quantityDelta,
        StockMovementType|string $type,
        ?User $user = null,
        ?string $reason = null,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?string $supplierName = null,
        ?string $batchNumber = null,
        ?string $expiryDate = null,
        bool $allowNegativeStock = false,
    ): StockMovement {
        $movementType = $type instanceof StockMovementType ? $type : StockMovementType::from($type);

        return $this->runWithDeadlockRetry(function () use (
            $product,
            $shop,
            $quantityDelta,
            $movementType,
            $user,
            $reason,
            $referenceType,
            $referenceId,
            $supplierName,
            $batchNumber,
            $expiryDate,
            $allowNegativeStock
        ): StockMovement {
            return $this->applyAdjustmentInTransaction(
                product: $product,
                shop: $shop,
                quantityDelta: $quantityDelta,
                movementType: $movementType,
                user: $user,
                reason: $reason,
                referenceType: $referenceType,
                referenceId: $referenceId,
                supplierName: $supplierName,
                batchNumber: $batchNumber,
                expiryDate: $expiryDate,
                allowNegativeStock: $allowNegativeStock,
            );
        });
    }

    /**
     * Execute multiple stock adjustments atomically, locking affected products in deterministic ascending ID order.
     *
     * @param  array<int, array{
     *     product: Product,
     *     quantity_delta: float|string,
     *     type: StockMovementType|string,
     *     reason?: ?string,
     *     reference_type?: ?string,
     *     reference_id?: ?string,
     *     supplier_name?: ?string,
     *     batch_number?: ?string,
     *     expiry_date?: ?string,
     *     allow_negative_stock?: bool
     * }>  $operations
     * @return array<int, StockMovement>
     */
    public function adjustStockBatch(
        Shop $shop,
        array $operations,
        ?User $user = null,
    ): array {
        if ($operations === []) {
            return [];
        }

        // Deterministic ascending product_id ordering avoids circular lock waits across concurrent transactions.
        usort(
            $operations,
            static fn (array $a, array $b): int => (int) $a['product']->id <=> (int) $b['product']->id
        );

        return $this->runWithDeadlockRetry(function () use ($shop, $operations, $user): array {
            $movements = [];
            foreach ($operations as $op) {
                $movementType = $op['type'] instanceof StockMovementType
                    ? $op['type']
                    : StockMovementType::from((string) $op['type']);

                $movements[] = $this->applyAdjustmentInTransaction(
                    product: $op['product'],
                    shop: $shop,
                    quantityDelta: $op['quantity_delta'],
                    movementType: $movementType,
                    user: $user,
                    reason: $op['reason'] ?? null,
                    referenceType: $op['reference_type'] ?? null,
                    referenceId: $op['reference_id'] ?? null,
                    supplierName: $op['supplier_name'] ?? null,
                    batchNumber: $op['batch_number'] ?? null,
                    expiryDate: $op['expiry_date'] ?? null,
                    allowNegativeStock: (bool) ($op['allow_negative_stock'] ?? false),
                );
            }

            return $movements;
        });
    }

    private function applyAdjustmentInTransaction(
        Product $product,
        Shop $shop,
        float|string $quantityDelta,
        StockMovementType $movementType,
        ?User $user = null,
        ?string $reason = null,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?string $supplierName = null,
        ?string $batchNumber = null,
        ?string $expiryDate = null,
        bool $allowNegativeStock = false,
    ): StockMovement {
        if ((int) $product->tenant_id !== (int) $shop->tenant_id) {
            throw ValidationException::withMessages([
                'product' => 'Product does not belong to this business.',
            ]);
        }

        $stock = $this->lockOrCreateStockRow((int) $shop->tenant_id, (int) $shop->id, (int) $product->id);

        $deltaStr = $this->normalizeDecimal($quantityDelta, 4);
        $balanceBefore = $this->normalizeDecimal((string) $stock->quantity, 4);
        $reservedStr = $this->normalizeDecimal((string) $stock->reserved_quantity, 4);
        $balanceAfter = bcadd($balanceBefore, $deltaStr, 4);

        if (bccomp($deltaStr, '0.0000', 4) < 0) {
            $requestedStr = ltrim($deltaStr, '-');

            if (! $allowNegativeStock && bccomp($balanceBefore, $requestedStr, 4) < 0) {
                throw ValidationException::withMessages([
                    'stock' => "Insufficient stock for {$product->name}: {$balanceBefore} on hand, requested {$requestedStr}.",
                ]);
            }

            if (bccomp($balanceAfter, $reservedStr, 4) < 0) {
                $availableStr = bcsub($balanceBefore, $reservedStr, 4);
                if (bccomp($availableStr, '0.0000', 4) < 0) {
                    $availableStr = '0.0000';
                }

                throw ValidationException::withMessages([
                    'stock' => "Insufficient unreserved stock for {$product->name}: {$availableStr} available ({$reservedStr} reserved for another pending M-Pesa checkout).",
                ]);
            }
        }

        $stock->quantity = $balanceAfter;
        $stock->save();

        $movement = StockMovement::query()->create([
            'tenant_id' => $shop->tenant_id,
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'user_id' => $user?->id,
            'type' => $movementType->value,
            'quantity' => $deltaStr,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'unit_cost' => $product->cost_price,
            'supplier_name' => $supplierName ?? $product->supplier_name,
            'batch_number' => $batchNumber ?? $product->batch_number,
            'expiry_date' => $expiryDate ?? $product->expiry_date,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reason' => $reason,
        ]);

        app(TenantFinancialAuditRecorder::class)->record(
            (int) $shop->tenant_id,
            (int) $shop->id,
            $user?->id,
            StockMovement::class,
            $movement->id,
            'stock.'.$movementType->value,
            ['quantity' => $balanceBefore],
            ['quantity' => $balanceAfter, 'movement_id' => $movement->id]
        );

        return $movement;
    }

    /**
     * Race-safe lock-or-create for an inventory_stocks row without aborting outer PostgreSQL transactions.
     */
    private function lockOrCreateStockRow(int $tenantId, int $shopId, int $productId): InventoryStock
    {
        $stock = InventoryStock::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->first();

        if ($stock) {
            return $stock;
        }

        $now = now();
        DB::table('inventory_stocks')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'shop_id' => $shopId,
            'product_id' => $productId,
            'quantity' => '0.0000',
            'reserved_quantity' => '0.0000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return InventoryStock::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Normalize numeric input to a fixed-scale decimal string without float arithmetic.
     */
    public function normalizeDecimal(float|int|string $value, int $scale = 4): string
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || ! is_numeric($trimmed)) {
                throw new \InvalidArgumentException("Invalid decimal quantity '{$value}'.");
            }

            return bcadd($trimmed, '0', $scale);
        }

        return number_format((float) $value, $scale, '.', '');
    }

    /**
     * Run a database transaction with retry support for transient deadlock/serialization failures.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function runWithDeadlockRetry(callable $callback, int $attempts = 3): mixed
    {
        // Only the outermost transaction can safely retry after a deadlock rollback;
        // nested calls still wrap in DB::transaction so savepoints roll back on failure.
        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }

        $lastException = null;
        for ($attempt = 1; $attempt <= max(1, $attempts); $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (QueryException $exception) {
                $lastException = $exception;
                if (! $this->isRetryableLockException($exception) || $attempt >= $attempts) {
                    throw $exception;
                }
                usleep(20_000 * $attempt);
            }
        }

        throw $lastException;
    }

    private function isRetryableLockException(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (string) ($exception->errorInfo[1] ?? '');
        $message = strtolower($exception->getMessage());

        return in_array($sqlState, ['40001', '40P01'], true)
            || in_array($driverCode, ['1213', '1205'], true)
            || str_contains($message, 'deadlock')
            || str_contains($message, 'database is locked')
            || str_contains($message, 'could not serialize access');
    }

    /** Reserve tracked stock for a pending POS checkout in a stable product order. */
    public function reserveForPendingSale(Sale $sale, array $items, ?User $user = null): void
    {
        $this->runWithDeadlockRetry(function () use ($sale, $items, $user): void {
            $quantities = [];
            foreach ($items as $item) {
                $productId = (int) $item['product_id'];
                $quantity = $this->normalizeDecimal($item['quantity'] ?? '1', 4);
                $quantities[$productId] = isset($quantities[$productId])
                    ? bcadd($quantities[$productId], $quantity, 4)
                    : $quantity;
            }
            ksort($quantities, SORT_NUMERIC);

            foreach ($quantities as $productId => $quantity) {
                $product = Product::withoutGlobalScopes()
                    ->where('tenant_id', $sale->tenant_id)
                    ->findOrFail($productId);
                $isCatalogued = CatalogItem::withoutGlobalScopes()
                    ->where('tenant_id', $sale->tenant_id)
                    ->where('product_id', $productId)
                    ->where('is_active', true)
                    ->exists();
                if (! $isCatalogued || ! $product->is_active) {
                    throw ValidationException::withMessages(['catalogue' => "{$product->name} is not currently available in the Catalogue."]);
                }
                if (! $product->track_stock) {
                    continue;
                }

                $stock = InventoryStock::withoutGlobalScopes()
                    ->where('tenant_id', $sale->tenant_id)
                    ->where('shop_id', $sale->shop_id)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();
                $reservation = SaleStockReservation::query()
                    ->where('sale_id', $sale->id)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();
                if ($reservation?->status === 'reserved') {
                    $reservation->update(['expires_at' => now()->addMinutes(15)]);

                    continue;
                }
                if (! $stock) {
                    throw ValidationException::withMessages(['stock' => "Insufficient stock for {$product->name}."]);
                }
                $available = bcsub($this->normalizeDecimal((string) $stock->quantity, 4), $this->normalizeDecimal((string) $stock->reserved_quantity, 4), 4);
                if (bccomp($available, $quantity, 4) < 0) {
                    $reserved = $this->normalizeDecimal((string) $stock->reserved_quantity, 4);
                    if (bccomp($this->normalizeDecimal((string) $stock->quantity, 4), $quantity, 4) >= 0 && bccomp($reserved, '0.0000', 4) > 0) {
                        throw ValidationException::withMessages([
                            'stock' => "Insufficient unreserved stock for {$product->name}: {$available} available ({$reserved} reserved for pending M-Pesa checkouts).",
                        ]);
                    }
                    throw ValidationException::withMessages(['stock' => "Insufficient available stock for {$product->name}."]);
                }

                $stock->reserved_quantity = bcadd($this->normalizeDecimal((string) $stock->reserved_quantity, 4), $quantity, 4);
                $stock->save();
                if ($reservation) {
                    $reservation->update(['quantity' => $quantity, 'status' => 'reserved', 'expires_at' => now()->addMinutes(15)]);
                } else {
                    SaleStockReservation::query()->create([
                        'sale_id' => $sale->id,
                        'tenant_id' => $sale->tenant_id,
                        'shop_id' => $sale->shop_id,
                        'product_id' => $productId,
                        'quantity' => $quantity,
                        'status' => 'reserved',
                        'expires_at' => now()->addMinutes(15),
                    ]);
                }

                $movement = StockMovement::query()->create([
                    'tenant_id' => $sale->tenant_id,
                    'shop_id' => $sale->shop_id,
                    'product_id' => $productId,
                    'user_id' => $user?->id,
                    'type' => StockMovementType::RESERVE->value,
                    'quantity' => '0.0000',
                    'balance_before' => $stock->quantity,
                    'balance_after' => $stock->quantity,
                    'unit_cost' => $product->cost_price,
                    'reference_type' => Sale::class,
                    'reference_id' => (string) $sale->id,
                    'reason' => "Reserved {$quantity} for pending M-Pesa sale {$sale->sale_number}",
                ]);
                app(TenantFinancialAuditRecorder::class)->record(
                    (int) $sale->tenant_id,
                    (int) $sale->shop_id,
                    $user?->id,
                    StockMovement::class,
                    $movement->id,
                    'stock.reserved',
                    null,
                    ['quantity' => $quantity, 'sale_id' => $sale->id]
                );
            }
        });
    }

    /** Release or consume all active reservations for a pending POS sale. */
    public function settlePendingSaleReservation(Sale $sale, string $outcome): void
    {
        if (! in_array($outcome, ['released', 'consumed'], true)) {
            throw new \InvalidArgumentException('Invalid stock reservation outcome.');
        }

        $this->runWithDeadlockRetry(function () use ($sale, $outcome): void {
            $reservations = SaleStockReservation::query()
                ->where('sale_id', $sale->id)
                ->where('status', 'reserved')
                ->orderBy('product_id')
                ->lockForUpdate()
                ->get();
            foreach ($reservations as $reservation) {
                $stock = InventoryStock::withoutGlobalScopes()
                    ->where('tenant_id', $sale->tenant_id)
                    ->where('shop_id', $sale->shop_id)
                    ->where('product_id', $reservation->product_id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $stockReserved = $this->normalizeDecimal((string) $stock->reserved_quantity, 4);
                $resQty = $this->normalizeDecimal((string) $reservation->quantity, 4);
                if (bccomp($stockReserved, $resQty, 4) < 0) {
                    throw new \DomainException('Pending sale stock reservation is inconsistent.');
                }
                $product = Product::withoutGlobalScopes()->findOrFail($reservation->product_id);
                $stock->reserved_quantity = bcsub($stockReserved, $resQty, 4);
                $stock->save();
                $reservation->update(['status' => $outcome, 'expires_at' => null]);
                $movementType = $outcome === 'consumed'
                    ? StockMovementType::RESERVE_CONSUME
                    : StockMovementType::RESERVE_RELEASE;
                $movement = StockMovement::query()->create([
                    'tenant_id' => $sale->tenant_id,
                    'shop_id' => $sale->shop_id,
                    'product_id' => $reservation->product_id,
                    'type' => $movementType->value,
                    'quantity' => '0.0000',
                    'balance_before' => $stock->quantity,
                    'balance_after' => $stock->quantity,
                    'unit_cost' => $product->cost_price,
                    'reference_type' => Sale::class,
                    'reference_id' => (string) $sale->id,
                    'reason' => ucfirst($outcome)." reservation of {$resQty} for POS sale {$sale->sale_number}",
                ]);
                app(TenantFinancialAuditRecorder::class)->record(
                    (int) $sale->tenant_id,
                    (int) $sale->shop_id,
                    null,
                    StockMovement::class,
                    $movement->id,
                    'stock.reservation_'.$outcome,
                    null,
                    ['quantity' => $resQty, 'sale_id' => $sale->id]
                );
            }
        });
    }

    /**
     * Receive new stock batch.
     */
    public function receiveStock(
        Product $product,
        Shop $shop,
        float|string $quantity,
        ?User $user = null,
        ?string $referenceId = null,
        ?string $supplierName = null,
        ?string $batchNumber = null,
        ?string $expiryDate = null,
        ?string $reason = null
    ): StockMovement {
        $qtyStr = $this->normalizeDecimal($quantity, 4);
        if (bccomp($qtyStr, '0.0000', 4) < 0) {
            $qtyStr = ltrim($qtyStr, '-');
        }

        return $this->adjustStock(
            product: $product,
            shop: $shop,
            quantityDelta: $qtyStr,
            type: StockMovementType::RECEIPT,
            user: $user,
            reason: $reason ?: 'Purchase stock receipt',
            referenceType: 'Purchase',
            referenceId: $referenceId,
            supplierName: $supplierName,
            batchNumber: $batchNumber,
            expiryDate: $expiryDate
        );
    }

    /**
     * Keep legitimate industry extension projections linked to central Inventory products.
     */
    public function syncIndustryProductLinks(Product $product, ?Tenant $tenant = null): void
    {
        $tenant ??= Tenant::query()->find($product->tenant_id);
        if (! $tenant) {
            return;
        }

        if ($tenant->industry === 'agrovet') {
            $categoryName = $product->category_id ? Category::withoutGlobalScopes()->find($product->category_id)?->name : null;
            foreach (Shop::withoutGlobalScopes()->where('tenant_id', $product->tenant_id)->get() as $shop) {
                AgrovetProduct::withoutGlobalScopes()->updateOrCreate(
                    [
                        'tenant_id' => $product->tenant_id,
                        'shop_id' => $shop->id,
                        'inventory_product_id' => $product->id,
                    ],
                    [
                        'name' => $product->name,
                        'category' => $categoryName,
                        'unit_base' => $product->unit_of_measure,
                        'reorder_level' => $product->reorder_level,
                        'is_active' => $product->is_active,
                    ],
                );
            }
        }

        if (in_array($tenant->industry, ['auto-garage', 'garage'], true)) {
            $catalogPrice = $product->catalogItem()->withoutGlobalScopes()->value('selling_price');
            foreach (Shop::withoutGlobalScopes()->where('tenant_id', $product->tenant_id)->get() as $shop) {
                GaragePart::withoutGlobalScopes()->updateOrCreate(
                    [
                        'tenant_id' => $product->tenant_id,
                        'shop_id' => $shop->id,
                        'inventory_product_id' => $product->id,
                    ],
                    [
                        'name' => $product->name,
                        'sku' => $product->sku,
                        'reorder_level' => $product->reorder_level,
                        'cost_price' => $product->cost_price,
                        'selling_price' => $catalogPrice ?? $product->selling_price,
                    ],
                );
            }
        }
    }

    /**
     * Get stock level of product in shop.
     */
    public function getStock(Product $product, Shop $shop): float
    {
        $stock = InventoryStock::withoutGlobalScopes()
            ->where('tenant_id', $shop->tenant_id)
            ->where('shop_id', $shop->id)
            ->where('product_id', $product->id)
            ->first();

        return (float) ($stock?->quantity ?? 0.0);
    }

    /**
     * Get exact decimal stock balance as string (scale 4).
     */
    public function getStockDecimal(Product $product, Shop $shop): string
    {
        $stock = InventoryStock::withoutGlobalScopes()
            ->where('tenant_id', $shop->tenant_id)
            ->where('shop_id', $shop->id)
            ->where('product_id', $product->id)
            ->first();

        return $this->normalizeDecimal((string) ($stock?->quantity ?? '0.0000'), 4);
    }
}
