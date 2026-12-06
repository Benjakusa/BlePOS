<?php

namespace App\Services;

use App\Enums\ConsumptionPolicy;
use App\Enums\StockMovementType;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\RecipeVersion;
use App\Models\Shop;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockConsumptionResolver
{
    public function __construct(
        private readonly RecipeService $recipes,
        private readonly InventoryService $inventory,
        private readonly UnitConverter $unitConverter,
        private readonly TenantCapabilities $capabilities,
    ) {}

    /**
     * Resolve deterministic stock deductions for a single sellable product or service line.
     * Does NOT write stock balances directly; returns structured movement descriptors for InventoryService.
     *
     * @param  array<int, array{product_id: int, quantity: float|int|string, unit_id?: ?int}>  $manualConsumptions
     * @return array{
     *     policy: ConsumptionPolicy,
     *     recipe_version_id: ?int,
     *     movement_group_id: ?string,
     *     unit_cost: string,
     *     cogs_total: string,
     *     deductions: array<int, array{
     *         product: Product,
     *         product_id: int,
     *         quantity_delta: string,
     *         base_quantity: string,
     *         unit_id: ?int,
     *         quantity_in_unit: string,
     *         unit_cost: string,
     *         cost_total: string,
     *         type: StockMovementType
     *     }>
     * }
     */
    public function resolveForItem(
        Product $product,
        Shop $shop,
        float|int|string $quantity,
        ?int $unitId = null,
        array $manualConsumptions = [],
        ?string $movementGroupId = null,
        StockMovementType $movementType = StockMovementType::SALE,
        bool $validateStock = true,
    ): array {
        if ((int) $product->tenant_id !== (int) $shop->tenant_id) {
            throw ValidationException::withMessages([
                'product' => 'Product does not belong to this business.',
            ]);
        }

        $policy = $product->consumptionPolicyEnum();
        $qtyStr = $this->inventory->normalizeDecimal($quantity, 4);
        if (bccomp($qtyStr, '0.0000', 4) <= 0) {
            throw ValidationException::withMessages([
                'quantity' => 'Quantity must be greater than zero.',
            ]);
        }

        $deductions = [];
        $recipeVersionId = null;

        if ($policy === ConsumptionPolicy::OWN_STOCK) {
            if ($product->track_stock) {
                $baseQty = $qtyStr;
                $resolvedUnitId = $unitId ?? $product->base_unit_id;
                if ($unitId !== null && $product->base_unit_id !== null && (int) $unitId !== (int) $product->base_unit_id) {
                    $baseQty = $this->unitConverter->convert(
                        quantity: $qtyStr,
                        fromUnit: (int) $unitId,
                        toUnit: (int) $product->base_unit_id,
                        tenantId: (int) $shop->tenant_id,
                        productId: (int) $product->id,
                        scale: 4,
                    );
                }

                $unitCost = $this->inventory->getApplicableUnitCost($product, $shop);
                $costTotal = $this->inventory->roundDecimal(bcmul($baseQty, $unitCost, 8), 4);

                $deductions[] = [
                    'product' => $product,
                    'product_id' => (int) $product->id,
                    'quantity_delta' => '-'.$baseQty,
                    'base_quantity' => $baseQty,
                    'unit_id' => $resolvedUnitId,
                    'quantity_in_unit' => '-'.$qtyStr,
                    'unit_cost' => $unitCost,
                    'cost_total' => $costTotal,
                    'type' => $movementType,
                ];
            }
        } elseif ($policy === ConsumptionPolicy::RECIPE) {
            $version = $this->recipes->resolveActiveVersion($product);
            if (! $version instanceof RecipeVersion) {
                throw ValidationException::withMessages([
                    'recipe' => "{$product->name} uses recipe consumption but has no active recipe version configured.",
                ]);
            }

            $recipeVersionId = (int) $version->id;
            $requirements = $this->recipes->calculateRequirements($version, $qtyStr, $shop, includeOptional: false);

            foreach ($requirements['aggregated_components'] as $component) {
                /** @var Product $compProduct */
                $compProduct = $component['product'];
                if (! $compProduct->track_stock && $compProduct->consumptionPolicyEnum() === ConsumptionPolicy::NONE) {
                    continue;
                }

                $baseQty = $component['base_quantity'];
                $qtyInUnit = $component['quantity_in_unit'];
                $unitCost = $component['unit_cost'];
                $costTotal = $component['line_cost'];

                $deductions[] = [
                    'product' => $compProduct,
                    'product_id' => (int) $compProduct->id,
                    'quantity_delta' => '-'.$baseQty,
                    'base_quantity' => $baseQty,
                    'unit_id' => $component['unit_id'],
                    'quantity_in_unit' => '-'.$qtyInUnit,
                    'unit_cost' => $unitCost,
                    'cost_total' => $costTotal,
                    'type' => $movementType,
                ];
            }
        } elseif ($policy === ConsumptionPolicy::MANUAL) {
            $aggregatedManual = [];
            foreach ($manualConsumptions as $entry) {
                $compId = (int) ($entry['product_id'] ?? 0);
                $compQty = $this->inventory->normalizeDecimal($entry['quantity'] ?? '0', 4);
                if (bccomp($compQty, '0.0000', 4) <= 0) {
                    continue;
                }
                $compProduct = Product::withoutGlobalScopes()
                    ->where('tenant_id', $shop->tenant_id)
                    ->where('is_active', true)
                    ->find($compId);
                if (! $compProduct) {
                    throw ValidationException::withMessages([
                        'consumption' => 'Manual consumption product does not belong to this business or is inactive.',
                    ]);
                }

                $entryUnitId = isset($entry['unit_id']) && $entry['unit_id'] !== '' ? (int) $entry['unit_id'] : $compProduct->base_unit_id;
                $baseQty = $compQty;
                if ($entryUnitId !== null && $compProduct->base_unit_id !== null && $entryUnitId !== (int) $compProduct->base_unit_id) {
                    $baseQty = $this->unitConverter->convert(
                        quantity: $compQty,
                        fromUnit: $entryUnitId,
                        toUnit: (int) $compProduct->base_unit_id,
                        tenantId: (int) $shop->tenant_id,
                        productId: (int) $compProduct->id,
                        scale: 4,
                    );
                }

                if (! isset($aggregatedManual[$compId])) {
                    $aggregatedManual[$compId] = [
                        'product' => $compProduct,
                        'base_quantity' => $baseQty,
                        'unit_id' => $entryUnitId,
                        'quantity_in_unit' => $compQty,
                    ];
                } else {
                    $aggregatedManual[$compId]['base_quantity'] = bcadd($aggregatedManual[$compId]['base_quantity'], $baseQty, 4);
                    if ($aggregatedManual[$compId]['unit_id'] === $entryUnitId) {
                        $aggregatedManual[$compId]['quantity_in_unit'] = bcadd($aggregatedManual[$compId]['quantity_in_unit'], $compQty, 4);
                    } else {
                        $aggregatedManual[$compId]['unit_id'] = $compProduct->base_unit_id;
                        $aggregatedManual[$compId]['quantity_in_unit'] = $aggregatedManual[$compId]['base_quantity'];
                    }
                }
            }

            ksort($aggregatedManual, SORT_NUMERIC);
            foreach ($aggregatedManual as $compId => $row) {
                /** @var Product $compProduct */
                $compProduct = $row['product'];
                if (! $compProduct->track_stock) {
                    continue;
                }
                $unitCost = $this->inventory->getApplicableUnitCost($compProduct, $shop);
                $costTotal = $this->inventory->roundDecimal(bcmul($row['base_quantity'], $unitCost, 8), 4);
                $deductions[] = [
                    'product' => $compProduct,
                    'product_id' => $compId,
                    'quantity_delta' => '-'.$row['base_quantity'],
                    'base_quantity' => $row['base_quantity'],
                    'unit_id' => $row['unit_id'],
                    'quantity_in_unit' => '-'.$row['quantity_in_unit'],
                    'unit_cost' => $unitCost,
                    'cost_total' => $costTotal,
                    'type' => $movementType,
                ];
            }
        }
        // Policy NONE produces an empty deductions array.

        // Sort deterministically by product_id ascending.
        usort($deductions, static fn (array $a, array $b): int => $a['product_id'] <=> $b['product_id']);

        if ($validateStock && $deductions !== []) {
            $this->assertAvailability($shop, $deductions);
        }

        $cogsPrecise = '0.0000';
        foreach ($deductions as $deduction) {
            $cogsPrecise = bcadd($cogsPrecise, $deduction['cost_total'], 4);
        }

        $cogsTotal = $this->inventory->roundDecimal($cogsPrecise, 2);
        $unitCost = bccomp($qtyStr, '0.0000', 4) > 0
            ? $this->inventory->roundDecimal(bcdiv($cogsPrecise, $qtyStr, 8), 2)
            : '0.00';

        $groupId = $deductions !== [] ? ($movementGroupId ?? (string) Str::ulid()) : null;

        return [
            'policy' => $policy,
            'recipe_version_id' => $recipeVersionId,
            'movement_group_id' => $groupId,
            'unit_cost' => $unitCost,
            'cogs_total' => $cogsTotal,
            'deductions' => $deductions,
        ];
    }

    /**
     * Resolve and validate stock consumption across a full cart/batch of items,
     * returning per-line resolutions AND deterministically sorted total requirements per product_id.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{
     *     lines: array<int, array<string, mixed>>,
     *     aggregated_totals: array<int, array{product: Product, product_id: int, total_base_quantity: string}>,
     *     allow_negative_stock: bool
     * }
     */
    public function resolveBatch(
        Shop $shop,
        array $items,
        StockMovementType $movementType = StockMovementType::SALE,
        bool $validateStock = true,
    ): array {
        $lines = [];
        $totalsByProduct = [];

        foreach ($items as $idx => $itemData) {
            $product = $itemData['product'] ?? Product::withoutGlobalScopes()
                ->where('tenant_id', $shop->tenant_id)
                ->where('is_active', true)
                ->findOrFail((int) $itemData['product_id']);

            $manual = is_array($itemData['manual_consumptions'] ?? null) ? $itemData['manual_consumptions'] : [];
            $resolution = $this->resolveForItem(
                product: $product,
                shop: $shop,
                quantity: $itemData['quantity'] ?? '1',
                unitId: isset($itemData['unit_id']) ? (int) $itemData['unit_id'] : null,
                manualConsumptions: $manual,
                movementGroupId: $itemData['movement_group_id'] ?? null,
                movementType: $movementType,
                validateStock: false,
            );

            $lines[$idx] = $resolution;

            foreach ($resolution['deductions'] as $ded) {
                $pid = (int) $ded['product_id'];
                if (! isset($totalsByProduct[$pid])) {
                    $totalsByProduct[$pid] = [
                        'product' => $ded['product'],
                        'product_id' => $pid,
                        'total_base_quantity' => $ded['base_quantity'],
                    ];
                } else {
                    $totalsByProduct[$pid]['total_base_quantity'] = bcadd(
                        $totalsByProduct[$pid]['total_base_quantity'],
                        $ded['base_quantity'],
                        4
                    );
                }
            }
        }

        ksort($totalsByProduct, SORT_NUMERIC);

        if ($validateStock && $totalsByProduct !== []) {
            $this->assertAvailability($shop, array_map(static fn (array $row): array => [
                'product' => $row['product'],
                'product_id' => $row['product_id'],
                'base_quantity' => $row['total_base_quantity'],
            ], array_values($totalsByProduct)));
        }

        $tenant = $shop->tenant;
        $allowNegative = $tenant ? $this->capabilities->allowsNegativeStock($tenant) : false;

        return [
            'lines' => $lines,
            'aggregated_totals' => array_values($totalsByProduct),
            'allow_negative_stock' => $allowNegative,
        ];
    }

    /**
     * Validate available unreserved stock in deterministic product_id order.
     *
     * @param  array<int, array{product: Product, product_id: int, base_quantity: string}>  $requirements
     */
    private function assertAvailability(Shop $shop, array $requirements): void
    {
        $tenant = $shop->tenant;
        $allowNegative = $tenant ? $this->capabilities->allowsNegativeStock($tenant) : false;

        usort($requirements, static fn (array $a, array $b): int => $a['product_id'] <=> $b['product_id']);
        $productIds = array_column($requirements, 'product_id');

        $stocks = InventoryStock::withoutGlobalScopes()
            ->where('tenant_id', $shop->tenant_id)
            ->where('shop_id', $shop->id)
            ->whereIn('product_id', $productIds)
            ->orderBy('product_id')
            ->get()
            ->keyBy('product_id');

        foreach ($requirements as $req) {
            /** @var Product $product */
            $product = $req['product'];
            $needed = $req['base_quantity'];
            $stock = $stocks->get($req['product_id']);

            $onHand = $this->inventory->normalizeDecimal((string) ($stock?->quantity ?? '0.0000'), 4);
            $reserved = $this->inventory->normalizeDecimal((string) ($stock?->reserved_quantity ?? '0.0000'), 4);
            $available = bcsub($onHand, $reserved, 4);

            if (! $allowNegative && bccomp($onHand, $needed, 4) < 0) {
                throw ValidationException::withMessages([
                    'stock' => "Insufficient stock for {$product->name}: {$onHand} on hand, requested {$needed}.",
                ]);
            }

            if (bccomp($available, $needed, 4) < 0 && bccomp($reserved, '0.0000', 4) > 0) {
                $displayAvailable = bccomp($available, '0.0000', 4) < 0 ? '0.0000' : $available;
                throw ValidationException::withMessages([
                    'stock' => "Insufficient unreserved stock for {$product->name}: {$displayAvailable} available ({$reserved} reserved for pending M-Pesa checkouts).",
                ]);
            }
        }
    }
}
