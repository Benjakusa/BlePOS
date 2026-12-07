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
use Illuminate\Support\Str;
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
        ?string $movementGroupId = null,
        ?string $idempotencyKey = null,
        float|string|null $unitCost = null,
        ?int $unitId = null,
        float|string|null $quantityInUnit = null,
    ): StockMovement {
        $movementType = $type instanceof StockMovementType ? $type : StockMovementType::from($type);
        $normalizedKey = $idempotencyKey !== null && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : null;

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
            $allowNegativeStock,
            $movementGroupId,
            $normalizedKey,
            $unitCost,
            $unitId,
            $quantityInUnit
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
                movementGroupId: $movementGroupId,
                idempotencyKey: $normalizedKey,
                unitCost: $unitCost,
                unitId: $unitId,
                quantityInUnit: $quantityInUnit,
            );
        });
    }

    /** Set counted stock to the physical on-hand quantity and record only the variance. */
    public function setStockToActual(
        Product $product,
        Shop $shop,
        float|string $actualQuantity,
        ?User $user = null,
        ?string $reason = null,
        ?string $idempotencyKey = null,
    ): ?StockMovement {
        if ((int) $product->tenant_id !== (int) $shop->tenant_id) {
            throw ValidationException::withMessages(['product' => 'Product does not belong to this business.']);
        }

        $actual = $this->normalizeDecimal($actualQuantity, 4);
        if (bccomp($actual, '0.0000', 4) < 0) {
            throw ValidationException::withMessages(['quantity' => 'Actual stock cannot be below zero.']);
        }
        $normalizedKey = $idempotencyKey !== null && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : null;

        return $this->runWithDeadlockRetry(function () use ($product, $shop, $actual, $user, $reason, $normalizedKey): ?StockMovement {
            $stock = $this->lockOrCreateStockRow((int) $shop->tenant_id, (int) $shop->id, (int) $product->id);

            if ($normalizedKey !== null) {
                $existing = StockMovement::withoutGlobalScopes()
                    ->where('tenant_id', $shop->tenant_id)
                    ->where('idempotency_key', $normalizedKey)
                    ->first();
                if ($existing) {
                    return $existing;
                }
            }

            $delta = bcsub($actual, $this->normalizeDecimal((string) $stock->quantity, 4), 4);
            if (bccomp($delta, '0.0000', 4) === 0) {
                return null;
            }

            return $this->applyAdjustmentInTransaction(
                product: $product,
                shop: $shop,
                quantityDelta: $delta,
                movementType: StockMovementType::ADJUSTMENT,
                user: $user,
                reason: $reason,
                idempotencyKey: $normalizedKey,
            );
        });
    }

    /** Reconcile a verified physical count by appending movements; never rewrite the stored balance. */
    public function reconcileToVerifiedCount(
        Product $product,
        Shop $shop,
        float|string $actualQuantity,
        User $user,
        string $expectedStock,
        string $expectedLedger,
        string $idempotencyKey,
        string $referenceId,
        string $reason,
    ): ?StockMovement {
        if ((int) $product->tenant_id !== (int) $shop->tenant_id || (int) $user->tenant_id !== (int) $shop->tenant_id) {
            throw ValidationException::withMessages(['product' => 'The product, branch, and approving user must belong to this business.']);
        }

        $actual = $this->normalizeDecimal($actualQuantity, 4);
        $expectedBalance = $this->normalizeDecimal($expectedStock, 4);
        $expectedLedgerBalance = $this->normalizeDecimal($expectedLedger, 4);
        if (bccomp($actual, '0.0000', 4) < 0) {
            throw ValidationException::withMessages(['actual_quantity' => 'A physical count cannot be below zero.']);
        }

        return $this->runWithDeadlockRetry(function () use ($product, $shop, $user, $actual, $expectedBalance, $expectedLedgerBalance, $idempotencyKey, $referenceId, $reason): ?StockMovement {
            $stock = $this->lockOrCreateStockRow((int) $shop->tenant_id, (int) $shop->id, (int) $product->id);
            $current = $this->normalizeDecimal((string) $stock->quantity, 4);
            $ledger = $this->normalizeDecimal((string) DB::table('stock_movements')
                ->where('tenant_id', $shop->tenant_id)
                ->where('shop_id', $shop->id)
                ->where('product_id', $product->id)
                ->whereNotIn('type', [StockMovementType::RESERVE->value, StockMovementType::RESERVE_CONSUME->value, StockMovementType::RESERVE_RELEASE->value])
                ->sum('quantity'), 4);

            if (bccomp($current, $expectedBalance, 4) !== 0 || bccomp($ledger, $expectedLedgerBalance, 4) !== 0) {
                throw ValidationException::withMessages(['issue' => 'Inventory changed after this correction was proposed. Run the audit again and review the latest count.']);
            }

            $difference = bcsub($current, $ledger, 4);
            if (bccomp($difference, '0.0000', 4) !== 0) {
                $firstMovement = StockMovement::withoutGlobalScopes()
                    ->where('tenant_id', $shop->tenant_id)
                    ->where('shop_id', $shop->id)
                    ->where('product_id', $product->id)
                    ->whereNotIn('type', [StockMovementType::RESERVE->value, StockMovementType::RESERVE_CONSUME->value, StockMovementType::RESERVE_RELEASE->value])
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->first();
                $openingQuantity = $firstMovement
                    ? $this->normalizeDecimal((string) $firstMovement->balance_before, 4)
                    : '0.0000';

                // A nonzero first balance_before is reliable evidence of a missing opening movement
                // only when it explains the entire discrepancy. Never guess at other ledger gaps.
                $isMissingOpeningBalance = $firstMovement
                    && bccomp($openingQuantity, '0.0000', 4) > 0
                    && bccomp($difference, $openingQuantity, 4) === 0;

                if ($isMissingOpeningBalance) {
                    $openingKey = $idempotencyKey.'-opening';
                    $openingMovement = StockMovement::withoutGlobalScopes()
                        ->where('tenant_id', $shop->tenant_id)
                        ->where('idempotency_key', $openingKey)
                        ->first();
                    if (! $openingMovement) {
                        $openingAt = $firstMovement->created_at?->copy()->subSecond() ?? now();
                        $openingMovement = StockMovement::withoutGlobalScopes()->create([
                            'tenant_id' => $shop->tenant_id,
                            'shop_id' => $shop->id,
                            'product_id' => $product->id,
                            'user_id' => $user->id,
                            'type' => StockMovementType::ADJUSTMENT->value,
                            'idempotency_key' => $openingKey,
                            'quantity' => $openingQuantity,
                            'balance_before' => '0.0000',
                            'balance_after' => $openingQuantity,
                            'unit_cost' => $product->cost_price,
                            'reference_type' => 'TenantAuditIssue',
                            'reference_id' => $referenceId,
                            'reason' => 'Verified opening balance reconstructed from the first movement and physical count: '.$reason,
                            'created_at' => $openingAt,
                            'updated_at' => $openingAt,
                        ]);
                        app(TenantFinancialAuditRecorder::class)->record(
                            (int) $shop->tenant_id,
                            (int) $shop->id,
                            $user->id,
                            StockMovement::class,
                            $openingMovement->id,
                            'inventory.opening_balance.reconstructed',
                            ['ledger_quantity' => $ledger, 'stock_quantity' => $current],
                            ['opening_quantity' => $openingQuantity, 'issue_id' => $referenceId],
                        );
                    }
                } elseif ($this->hasContinuousLedgerFromZero($product, $shop, $ledger)) {
                    // Append a count correction from the ledger balance to the verified count,
                    // updating the stock row in the same transaction as its movement.
                    $auditMovement = StockMovement::withoutGlobalScopes()
                        ->where('tenant_id', $shop->tenant_id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();
                    if (! $auditMovement) {
                        $countDelta = bcsub($actual, $ledger, 4);
                        $auditMovement = StockMovement::withoutGlobalScopes()->create([
                            'tenant_id' => $shop->tenant_id,
                            'shop_id' => $shop->id,
                            'product_id' => $product->id,
                            'user_id' => $user->id,
                            'type' => StockMovementType::ADJUSTMENT->value,
                            'idempotency_key' => $idempotencyKey,
                            'quantity' => $countDelta,
                            'balance_before' => $ledger,
                            'balance_after' => $actual,
                            'unit_cost' => $product->cost_price,
                            'cost_total' => $this->roundDecimal(bcmul($countDelta, (string) $product->cost_price, 8), 4),
                            'reference_type' => 'TenantAuditIssue',
                            'reference_id' => $referenceId,
                            'reason' => 'Verified physical count correction from ledger balance '.$ledger.' to counted quantity '.$actual.': '.$reason,
                        ]);
                        $stock->forceFill(['quantity' => $actual])->save();
                        app(TenantFinancialAuditRecorder::class)->record(
                            (int) $shop->tenant_id,
                            (int) $shop->id,
                            $user->id,
                            StockMovement::class,
                            $auditMovement->id,
                            'inventory.count.reconciled',
                            ['ledger_quantity' => $ledger, 'stock_quantity' => $current],
                            ['verified_quantity' => $actual, 'issue_id' => $referenceId, 'movement_id' => $auditMovement->id],
                        );
                    }
                } else {
                    throw ValidationException::withMessages(['actual_quantity' => 'The movement history has a gap or invalid balance calculation. Keep the finding open and investigate the history before correcting stock.']);
                }

                $ledger = $this->normalizeDecimal((string) DB::table('stock_movements')
                    ->where('tenant_id', $shop->tenant_id)
                    ->where('shop_id', $shop->id)
                    ->where('product_id', $product->id)
                    ->whereNotIn('type', [StockMovementType::RESERVE->value, StockMovementType::RESERVE_CONSUME->value, StockMovementType::RESERVE_RELEASE->value])
                    ->sum('quantity'), 4);
                if (bccomp($current, $ledger, 4) !== 0 && ! isset($auditMovement)) {
                    throw new \RuntimeException('The opening balance movement did not reconcile with the stored stock balance.');
                }
                if (isset($auditMovement) && ! $isMissingOpeningBalance) {
                    $current = $actual;
                }
            }

            $delta = bcsub($actual, $current, 4);
            if (bccomp($delta, '0.0000', 4) === 0) {
                return $openingMovement ?? $auditMovement ?? null;
            }

            return $this->applyAdjustmentInTransaction(
                product: $product,
                shop: $shop,
                quantityDelta: $delta,
                movementType: StockMovementType::ADJUSTMENT,
                user: $user,
                reason: $reason,
                referenceType: 'TenantAuditIssue',
                referenceId: $referenceId,
                allowNegativeStock: false,
                idempotencyKey: $idempotencyKey,
            );
        });
    }

    private function hasContinuousLedgerFromZero(Product $product, Shop $shop, string $ledger): bool
    {
        $movements = DB::table('stock_movements')
            ->where('tenant_id', $shop->tenant_id)
            ->where('shop_id', $shop->id)
            ->where('product_id', $product->id)
            ->whereNotIn('type', [StockMovementType::RESERVE->value, StockMovementType::RESERVE_CONSUME->value, StockMovementType::RESERVE_RELEASE->value])
            ->orderBy('created_at')->orderBy('id')
            ->get(['balance_before', 'quantity', 'balance_after']);
        if ($movements->isEmpty()) {
            return false;
        }

        $expected = '0.0000';
        foreach ($movements as $movement) {
            $before = $this->normalizeDecimal((string) $movement->balance_before, 4);
            $quantity = $this->normalizeDecimal((string) $movement->quantity, 4);
            $after = $this->normalizeDecimal((string) $movement->balance_after, 4);
            if (bccomp($before, $expected, 4) !== 0 || bccomp(bcadd($before, $quantity, 4), $after, 4) !== 0) {
                return false;
            }
            $expected = $after;
        }

        return bccomp($expected, $ledger, 4) === 0;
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
     *     allow_negative_stock?: bool,
     *     movement_group_id?: ?string,
     *     idempotency_key?: ?string,
     *     unit_cost?: float|string|null,
     *     unit_id?: ?int,
     *     quantity_in_unit?: float|string|null
     * }>  $operations
     * @return array<int, StockMovement>
     */
    public function adjustStockBatch(
        Shop $shop,
        array $operations,
        ?User $user = null,
        ?string $movementGroupId = null,
        ?string $idempotencyKey = null,
    ): array {
        if ($operations === []) {
            return [];
        }

        // Deterministic ascending product_id ordering avoids circular lock waits across concurrent transactions.
        usort(
            $operations,
            static fn (array $a, array $b): int => (int) $a['product']->id <=> (int) $b['product']->id
        );

        $batchKey = $idempotencyKey !== null && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : null;
        $defaultGroupId = $movementGroupId ?? ($batchKey ? null : (string) Str::ulid());

        return $this->runWithDeadlockRetry(function () use ($shop, $operations, $user, $defaultGroupId, $batchKey): array {
            // Lock all affected stock rows first in ascending product order to serialize duplicate requests.
            foreach ($operations as $op) {
                $product = $op['product'];
                if ((int) $product->tenant_id !== (int) $shop->tenant_id) {
                    throw ValidationException::withMessages([
                        'product' => 'Product does not belong to this business.',
                    ]);
                }
                $this->lockOrCreateStockRow((int) $shop->tenant_id, (int) $shop->id, (int) $product->id);
            }

            if ($batchKey !== null) {
                $existingBatch = StockMovement::withoutGlobalScopes()
                    ->where('tenant_id', $shop->tenant_id)
                    ->where(function ($q) use ($batchKey): void {
                        $q->where('idempotency_key', $batchKey)
                            ->orWhere('idempotency_key', 'like', $batchKey.':%');
                    })
                    ->orderBy('id')
                    ->get();

                if ($existingBatch->isNotEmpty()) {
                    return $existingBatch->all();
                }
            }

            $movements = [];
            foreach ($operations as $idx => $op) {
                $movementType = $op['type'] instanceof StockMovementType
                    ? $op['type']
                    : StockMovementType::from((string) $op['type']);

                $opKey = $op['idempotency_key'] ?? ($batchKey !== null ? "{$batchKey}:{$idx}:{$op['product']->id}" : null);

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
                    movementGroupId: $op['movement_group_id'] ?? $defaultGroupId,
                    idempotencyKey: $opKey,
                    unitCost: $op['unit_cost'] ?? null,
                    unitId: $op['unit_id'] ?? null,
                    quantityInUnit: $op['quantity_in_unit'] ?? null,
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
        ?string $movementGroupId = null,
        ?string $idempotencyKey = null,
        float|string|null $unitCost = null,
        ?int $unitId = null,
        float|string|null $quantityInUnit = null,
    ): StockMovement {
        if ((int) $product->tenant_id !== (int) $shop->tenant_id) {
            throw ValidationException::withMessages([
                'product' => 'Product does not belong to this business.',
            ]);
        }

        $stock = $this->lockOrCreateStockRow((int) $shop->tenant_id, (int) $shop->id, (int) $product->id);

        if ($idempotencyKey !== null) {
            $existing = StockMovement::withoutGlobalScopes()
                ->where('tenant_id', $shop->tenant_id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        $deltaStr = $this->normalizeDecimal($quantityDelta, 4);
        $resolvedUnitId = $unitId ?? $product->base_unit_id;
        $resolvedQuantityInUnit = $quantityInUnit !== null
            ? $this->normalizeDecimal($quantityInUnit, 4)
            : $deltaStr;

        if ($unitId !== null && $quantityInUnit === null && $product->base_unit_id !== null && (int) $unitId !== (int) $product->base_unit_id) {
            $converter = app(UnitConverter::class);
            $sign = str_starts_with($resolvedQuantityInUnit, '-') ? '-' : '';
            $absInput = ltrim($resolvedQuantityInUnit, '-');
            $convertedAbs = $converter->convert(
                quantity: $absInput,
                fromUnit: (int) $unitId,
                toUnit: (int) $product->base_unit_id,
                tenantId: (int) $shop->tenant_id,
                productId: (int) $product->id,
                scale: 4,
            );
            $deltaStr = $sign.$convertedAbs;
            if ($unitCost !== null) {
                $unitCost = $converter->convertUnitCost(
                    costPerFromUnit: $unitCost,
                    fromUnit: (int) $unitId,
                    toUnit: (int) $product->base_unit_id,
                    tenantId: (int) $shop->tenant_id,
                    productId: (int) $product->id,
                    scale: 4,
                );
            }
        }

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

            if (bccomp($reservedStr, '0.0000', 4) > 0 && bccomp($balanceAfter, $reservedStr, 4) < 0) {
                $availableStr = bcsub($balanceBefore, $reservedStr, 4);
                if (bccomp($availableStr, '0.0000', 4) < 0) {
                    $availableStr = '0.0000';
                }

                throw ValidationException::withMessages([
                    'stock' => "Insufficient unreserved stock for {$product->name}: {$availableStr} available ({$reservedStr} reserved for another pending M-Pesa checkout).",
                ]);
            }
        }

        $existingAvg = $this->normalizeDecimal((string) ($stock->avg_cost ?? '0.0000'), 4);
        $productCost = $this->normalizeDecimal((string) ($product->cost_price ?? '0.00'), 4);
        if (bccomp($existingAvg, '0.0000', 4) <= 0 && bccomp($balanceBefore, '0.0000', 4) > 0) {
            $existingAvg = $productCost;
        }

        $movementUnitCost = $productCost;
        $movementCostTotal = '0.0000';

        if (bccomp($deltaStr, '0.0000', 4) > 0) {
            $inboundUnitCost = $unitCost !== null
                ? $this->normalizeDecimal($unitCost, 4)
                : (bccomp($existingAvg, '0.0000', 4) > 0 && $movementType === StockMovementType::VOID ? $existingAvg : $productCost);

            $shouldRecomputeAvg = in_array($movementType, [
                StockMovementType::RECEIPT,
                StockMovementType::BATCH_INTAKE,
                StockMovementType::VOID,
                StockMovementType::RETURN,
            ], true) || $unitCost !== null;

            if ($shouldRecomputeAvg) {
                $positiveExistingQty = bccomp($balanceBefore, '0.0000', 4) > 0 ? $balanceBefore : '0.0000';
                $totalQty = bcadd($positiveExistingQty, $deltaStr, 4);
                if (bccomp($totalQty, '0.0000', 4) > 0) {
                    $existingValue = bcmul($positiveExistingQty, $existingAvg, 8);
                    $inboundValue = bcmul($deltaStr, $inboundUnitCost, 8);
                    $newAvg = $this->roundDecimal(bcdiv(bcadd($existingValue, $inboundValue, 8), $totalQty, 8), 4);
                } else {
                    $newAvg = $inboundUnitCost;
                }
                $stock->forceFill(['avg_cost' => $newAvg]);
            } elseif (bccomp((string) $stock->avg_cost, '0.0000', 4) <= 0) {
                $stock->forceFill(['avg_cost' => $inboundUnitCost]);
            }

            if ($unitCost !== null && in_array($movementType, [StockMovementType::RECEIPT, StockMovementType::BATCH_INTAKE], true)) {
                $product->forceFill(['cost_price' => $this->roundDecimal($inboundUnitCost, 2)])->save();
            }

            $movementUnitCost = $inboundUnitCost;
            $movementCostTotal = $this->roundDecimal(bcmul($deltaStr, $inboundUnitCost, 8), 4);
        } elseif (bccomp($deltaStr, '0.0000', 4) < 0) {
            $absDelta = ltrim($deltaStr, '-');
            $issueUnitCost = $unitCost !== null
                ? $this->normalizeDecimal($unitCost, 4)
                : (bccomp($existingAvg, '0.0000', 4) > 0 ? $existingAvg : $productCost);

            $movementUnitCost = $issueUnitCost;
            $movementCostTotal = $this->roundDecimal(bcmul($absDelta, $issueUnitCost, 8), 4);
        }

        $stock->forceFill(['quantity' => $balanceAfter])->save();

        $movement = StockMovement::query()->create([
            'tenant_id' => $shop->tenant_id,
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'user_id' => $user?->id,
            'type' => $movementType->value,
            'movement_group_id' => $movementGroupId,
            'idempotency_key' => $idempotencyKey,
            'quantity' => $deltaStr,
            'unit_id' => $resolvedUnitId,
            'quantity_in_unit' => $resolvedQuantityInUnit,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'unit_cost' => $this->roundDecimal($movementUnitCost, 2),
            'cost_total' => $movementCostTotal,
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
            [
                'quantity' => $balanceAfter,
                'movement_id' => $movement->id,
                'movement_group_id' => $movementGroupId,
                'cost_total' => $movementCostTotal,
            ]
        );

        $ledgerQuantity = $this->normalizeDecimal((string) DB::table('stock_movements')
            ->where('tenant_id', $shop->tenant_id)
            ->where('shop_id', $shop->id)
            ->where('product_id', $product->id)
            ->whereNotIn('type', [StockMovementType::RESERVE->value, StockMovementType::RESERVE_CONSUME->value, StockMovementType::RESERVE_RELEASE->value])
            ->sum('quantity'), 4);
        if (bccomp($balanceAfter, $ledgerQuantity, 4) !== 0) {
            app(TenantAuditIssueService::class)->reportInventoryDiscrepancy(
                evidence: [
                    'kind' => 'quantity_mismatch',
                    'tenant_id' => (int) $shop->tenant_id,
                    'shop_id' => (int) $shop->id,
                    'product_id' => (int) $product->id,
                    'stock_quantity' => $balanceAfter,
                    'ledger_quantity' => $ledgerQuantity,
                    'difference' => bcsub($balanceAfter, $ledgerQuantity, 4),
                    'triggering_movement_id' => (int) $movement->id,
                    'latest_movement_id' => (int) $movement->id,
                    'last_actor_user_id' => $user?->id,
                    'last_movement_at' => $movement->created_at?->toIso8601String(),
                    'last_movement_type' => $movement->type,
                ],
                ruleKey: 'inventory.quantity_mismatch',
                title: 'Stock mismatch · Product #'.$product->id,
                summary: 'Stock '.$balanceAfter.' · Ledger '.$ledgerQuantity.' · Difference '.(bccomp($balanceAfter, $ledgerQuantity, 4) > 0 ? '+' : '').bcsub($balanceAfter, $ledgerQuantity, 4).'. Count physically; submit correction.',
                severity: 'high',
            );
        }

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
            'avg_cost' => '0.0000',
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
     * Round a BCMath decimal string half-up to the requested scale without PHP floats.
     */
    public function roundDecimal(string $value, int $scale = 4): string
    {
        $normalized = bcadd($value, '0', $scale + 4);
        $increment = '0.'.str_repeat('0', $scale).'5';
        if (str_starts_with($normalized, '-')) {
            return bcsub($normalized, $increment, $scale);
        }

        return bcadd($normalized, $increment, $scale);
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

    /** Reserve tracked stock (or expanded recipe components) for a pending POS checkout in a stable product order. */
    public function reserveForPendingSale(Sale $sale, array $items, ?User $user = null): void
    {
        $this->runWithDeadlockRetry(function () use ($sale, $items, $user): void {
            $shop = Shop::withoutGlobalScopes()->findOrFail($sale->shop_id);
            $resolver = app(StockConsumptionResolver::class);

            $resolvedInput = [];
            foreach ($items as $item) {
                $productId = (int) $item['product_id'];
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

                $resolvedInput[] = [
                    'product' => $product,
                    'product_id' => $productId,
                    'quantity' => $this->normalizeDecimal($item['quantity'] ?? '1', 4),
                    'unit_id' => isset($item['unit_id']) ? (int) $item['unit_id'] : null,
                    'manual_consumptions' => is_array($item['manual_consumptions'] ?? null) ? $item['manual_consumptions'] : [],
                ];
            }

            $resolvedBatch = $resolver->resolveBatch($shop, $resolvedInput, StockMovementType::RESERVE, validateStock: false);

            foreach ($resolvedBatch['aggregated_totals'] as $requirement) {
                $productId = (int) $requirement['product_id'];
                /** @var Product $product */
                $product = $requirement['product'];
                $quantity = $requirement['total_base_quantity'];

                if (bccomp($quantity, '0.0000', 4) <= 0) {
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

                $stock->forceFill(['reserved_quantity' => bcadd($this->normalizeDecimal((string) $stock->reserved_quantity, 4), $quantity, 4)])->save();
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
                    'cost_total' => '0.0000',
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
                $stock->forceFill(['reserved_quantity' => bcsub($stockReserved, $resQty, 4)])->save();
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
                    'cost_total' => '0.0000',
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
        ?string $reason = null,
        float|string|null $unitCost = null,
        ?string $idempotencyKey = null,
        ?int $unitId = null,
        float|string|null $quantityInUnit = null,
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
            expiryDate: $expiryDate,
            idempotencyKey: $idempotencyKey,
            unitCost: $unitCost,
            unitId: $unitId,
            quantityInUnit: $quantityInUnit,
        );
    }

    /**
     * Get the current applicable unit cost (weighted average cost if positive, else product cost_price).
     */
    public function getApplicableUnitCost(Product $product, Shop $shop): string
    {
        $stock = InventoryStock::withoutGlobalScopes()
            ->where('tenant_id', $shop->tenant_id)
            ->where('shop_id', $shop->id)
            ->where('product_id', $product->id)
            ->first();

        $avgCost = $this->normalizeDecimal((string) ($stock->avg_cost ?? '0.0000'), 4);
        if (bccomp($avgCost, '0.0000', 4) > 0) {
            return $avgCost;
        }

        return $this->normalizeDecimal((string) ($product->cost_price ?? '0.00'), 4);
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

        return (float) ($stock->quantity ?? 0.0);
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

        return $this->normalizeDecimal((string) ($stock->quantity ?? '0.0000'), 4);
    }
}
