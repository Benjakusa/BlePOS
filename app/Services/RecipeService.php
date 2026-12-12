<?php

namespace App\Services;

use App\Enums\ConsumptionPolicy;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\RecipeLine;
use App\Models\RecipeVersion;
use App\Models\Shop;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecipeService
{
    public function __construct(
        private readonly UnitConverter $unitConverter,
        private readonly InventoryService $inventory,
    ) {}

    /**
     * Create a new recipe with an initial version (and optionally activate it immediately).
     *
     * @param  array{
     *     name: string,
     *     recipe_type?: string,
     *     output_quantity?: float|int|string,
     *     output_unit_id?: ?int,
     *     is_default?: bool,
     *     notes?: ?string,
     *     effective_from?: ?string,
     *     effective_to?: ?string,
     *     activate?: bool
     * }  $data
     * @param  array<int, array{
     *     component_product_id: int,
     *     quantity: float|int|string,
     *     unit_id?: ?int,
     *     wastage_percent?: float|int|string,
     *     is_optional?: bool,
     *     sort_order?: int,
     *     notes?: ?string
     * }>  $lines
     */
    public function createRecipe(
        Product $product,
        array $data,
        array $lines,
        ?User $user = null,
    ): Recipe {
        $outputQty = $this->inventory->normalizeDecimal($data['output_quantity'] ?? '1', 4);
        if (bccomp($outputQty, '0.0000', 4) <= 0) {
            throw ValidationException::withMessages([
                'output_quantity' => 'Recipe output quantity must be greater than zero.',
            ]);
        }

        return DB::transaction(function () use ($product, $data, $lines, $user, $outputQty): Recipe {
            $outputUnitId = $data['output_unit_id'] ?? $product->base_unit_id;
            if ($outputUnitId !== null) {
                $this->assertTenantUnit((int) $outputUnitId, (int) $product->tenant_id);
            }

            $this->validateComponents($product, $lines);

            $isDefault = (bool) ($data['is_default'] ?? ($product->default_recipe_id === null));

            $recipe = Recipe::query()->create([
                'tenant_id' => $product->tenant_id,
                'product_id' => $product->id,
                'name' => trim($data['name']),
                'recipe_type' => $data['recipe_type'] ?? 'recipe',
                'output_quantity' => $outputQty,
                'output_unit_id' => $outputUnitId,
                'status' => 'draft',
                'is_default' => $isDefault,
                'notes' => $data['notes'] ?? null,
            ]);

            $version = $this->createDraftVersionInternal($recipe, [
                'output_quantity' => $outputQty,
                'output_unit_id' => $outputUnitId,
                'effective_from' => $data['effective_from'] ?? null,
                'effective_to' => $data['effective_to'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $lines, $user, versionNumber: 1);

            if ((bool) ($data['activate'] ?? true)) {
                $this->activateVersion($version, $user);
            } elseif ($isDefault && $product->default_recipe_id === null) {
                $product->update(['default_recipe_id' => $recipe->id]);
            }

            return $recipe->fresh(['activeVersion.lines.componentProduct', 'activeVersion.lines.unit', 'versions']);
        });
    }

    /**
     * Create a new draft version for an existing recipe without mutating any activated versions.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function createVersion(
        Recipe $recipe,
        array $data,
        array $lines,
        ?User $user = null,
        bool $activate = false,
    ): RecipeVersion {
        return DB::transaction(function () use ($recipe, $data, $lines, $user, $activate): RecipeVersion {
            $lockedRecipe = Recipe::withoutGlobalScopes()->lockForUpdate()->findOrFail($recipe->id);
            $product = Product::withoutGlobalScopes()->findOrFail($lockedRecipe->product_id);

            $outputQty = $this->inventory->normalizeDecimal($data['output_quantity'] ?? $lockedRecipe->output_quantity, 4);
            if (bccomp($outputQty, '0.0000', 4) <= 0) {
                throw ValidationException::withMessages([
                    'output_quantity' => 'Recipe output quantity must be greater than zero.',
                ]);
            }

            $outputUnitId = $data['output_unit_id'] ?? $lockedRecipe->output_unit_id ?? $product->base_unit_id;
            if ($outputUnitId !== null) {
                $this->assertTenantUnit((int) $outputUnitId, (int) $lockedRecipe->tenant_id);
            }

            $this->validateComponents($product, $lines);

            $nextVersionNumber = ((int) RecipeVersion::withoutGlobalScopes()
                ->where('recipe_id', $lockedRecipe->id)
                ->max('version_number')) + 1;

            $version = $this->createDraftVersionInternal($lockedRecipe, [
                'output_quantity' => $outputQty,
                'output_unit_id' => $outputUnitId,
                'effective_from' => $data['effective_from'] ?? null,
                'effective_to' => $data['effective_to'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $lines, $user, versionNumber: $nextVersionNumber);

            if ($activate) {
                $this->activateVersion($version, $user);
            }

            return $version->fresh(['lines.componentProduct', 'lines.unit']);
        });
    }

    /**
     * Activate a recipe version, superseding any previous active version while keeping it immutable.
     */
    public function activateVersion(RecipeVersion $version, ?User $user = null): RecipeVersion
    {
        return DB::transaction(function () use ($version, $user): RecipeVersion {
            $lockedVersion = RecipeVersion::withoutGlobalScopes()->lockForUpdate()->findOrFail($version->id);
            $lockedRecipe = Recipe::withoutGlobalScopes()->lockForUpdate()->findOrFail($lockedVersion->recipe_id);
            $product = Product::withoutGlobalScopes()->lockForUpdate()->findOrFail($lockedRecipe->product_id);

            if ($lockedVersion->lines()->count() === 0) {
                throw ValidationException::withMessages([
                    'lines' => 'Cannot activate a recipe version without at least one ingredient or component.',
                ]);
            }

            // Re-validate component cycle safety right before activation.
            $linePayload = $lockedVersion->lines()->get()->map(fn (RecipeLine $line): array => [
                'component_product_id' => $line->component_product_id,
                'quantity' => $line->quantity,
                'unit_id' => $line->unit_id,
                'wastage_percent' => $line->wastage_percent,
                'is_optional' => $line->is_optional,
            ])->all();
            $this->validateComponents($product, $linePayload, $lockedRecipe->id);

            $now = now();

            // Supersede any previously active version on this recipe without altering its lines.
            RecipeVersion::withoutGlobalScopes()
                ->where('recipe_id', $lockedRecipe->id)
                ->where('id', '!=', $lockedVersion->id)
                ->where('status', 'active')
                ->get()
                ->each(function (RecipeVersion $previous) use ($now): void {
                    $previous->status = 'superseded';
                    $previous->effective_to = $previous->effective_to ?? $now;
                    $previous->save();
                });

            if ($lockedVersion->activated_at === null) {
                $lockedVersion->status = 'active';
                $lockedVersion->activated_at = $now;
                $lockedVersion->activated_by = $user?->id;
                $lockedVersion->effective_from = $lockedVersion->effective_from ?? $now;
                $lockedVersion->save();
            } elseif ($lockedVersion->status !== 'active') {
                $lockedVersion->status = 'active';
                $lockedVersion->save();
            }

            $lockedRecipe->update([
                'status' => 'active',
                'active_version_id' => $lockedVersion->id,
                'output_quantity' => $lockedVersion->output_quantity,
                'output_unit_id' => $lockedVersion->output_unit_id,
            ]);

            if ($lockedRecipe->is_default || $product->default_recipe_id === null) {
                if ($lockedRecipe->is_default) {
                    Recipe::withoutGlobalScopes()
                        ->where('tenant_id', $product->tenant_id)
                        ->where('product_id', $product->id)
                        ->where('id', '!=', $lockedRecipe->id)
                        ->update(['is_default' => false]);
                }
                $lockedRecipe->update(['is_default' => true]);
                $product->update(['default_recipe_id' => $lockedRecipe->id]);
            }

            return $lockedVersion->fresh(['lines.componentProduct', 'lines.unit']);
        });
    }

    /**
     * Validate recipe components: tenant ownership, positive quantities, unit compatibility, and cycle prevention.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function validateComponents(Product $parentProduct, array $lines, ?int $ignoreRecipeId = null): void
    {
        if ($lines === []) {
            throw ValidationException::withMessages([
                'lines' => 'A recipe must include at least one component.',
            ]);
        }

        $tenantId = (int) $parentProduct->tenant_id;

        foreach ($lines as $index => $line) {
            $componentId = (int) ($line['component_product_id'] ?? 0);
            $component = Product::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->find($componentId);

            if (! $component) {
                throw ValidationException::withMessages([
                    "lines.{$index}.component_product_id" => 'Selected ingredient/component does not belong to this business.',
                ]);
            }

            if ((int) $component->id === (int) $parentProduct->id) {
                throw ValidationException::withMessages([
                    "lines.{$index}.component_product_id" => "A recipe for {$parentProduct->name} cannot reference itself as an ingredient.",
                ]);
            }

            $qty = $this->inventory->normalizeDecimal($line['quantity'] ?? '0', 4);
            if (bccomp($qty, '0.0000', 4) <= 0) {
                throw ValidationException::withMessages([
                    "lines.{$index}.quantity" => 'Component quantity must be greater than zero.',
                ]);
            }

            $wastage = $this->inventory->normalizeDecimal($line['wastage_percent'] ?? '0', 2);
            if (bccomp($wastage, '0.00', 2) < 0 || bccomp($wastage, '1000.00', 2) > 0) {
                throw ValidationException::withMessages([
                    "lines.{$index}.wastage_percent" => 'Wastage percentage must be between 0 and 1000.',
                ]);
            }

            $lineUnitId = isset($line['unit_id']) && $line['unit_id'] !== '' ? (int) $line['unit_id'] : $component->base_unit_id;
            if ($lineUnitId !== null) {
                $this->assertTenantUnit($lineUnitId, $tenantId);
                if ($component->base_unit_id !== null && $lineUnitId !== (int) $component->base_unit_id) {
                    if (! $this->unitConverter->canConvert($lineUnitId, (int) $component->base_unit_id, $tenantId, (int) $component->id)) {
                        throw ValidationException::withMessages([
                            "lines.{$index}.unit_id" => "Unit cannot be converted to {$component->name}'s base inventory unit.",
                        ]);
                    }
                }
            }

            // Detect transitive cycles (parent -> component -> ... -> parent)
            $this->assertNoCircularDependency($tenantId, (int) $parentProduct->id, (int) $component->id, $ignoreRecipeId);
        }
    }

    /**
     * Resolve the active RecipeVersion for a product (or specific recipe) at the given timestamp.
     */
    public function resolveActiveVersion(Product $product, ?Recipe $recipe = null, ?CarbonInterface $at = null): ?RecipeVersion
    {
        $targetRecipe = $recipe;
        if (! $targetRecipe && $product->default_recipe_id && $product->relationLoaded('defaultRecipe')) {
            $targetRecipe = $product->getRelation('defaultRecipe');
        }
        if (! $targetRecipe && $product->default_recipe_id) {
            $targetRecipe = Recipe::withoutGlobalScopes()
                ->where('tenant_id', $product->tenant_id)
                ->find($product->default_recipe_id);
        }
        if (! $targetRecipe) {
            $targetRecipe = Recipe::withoutGlobalScopes()
                ->where('tenant_id', $product->tenant_id)
                ->where('product_id', $product->id)
                ->where('status', 'active')
                ->orderByDesc('is_default')
                ->orderByDesc('id')
                ->first();
        }
        if (! $targetRecipe) {
            return null;
        }

        if ($targetRecipe->relationLoaded('activeVersion')) {
            $active = $targetRecipe->getRelation('activeVersion');
            if ($active && $active->status === 'active') {
                return $active;
            }
        }

        $eagerLoads = [
            'lines' => fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $product->tenant_id)->orderBy('sort_order')->orderBy('id'),
            'lines.componentProduct' => fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $product->tenant_id),
            'lines.componentProduct.baseUnit',
            'lines.unit',
        ];

        if ($targetRecipe->active_version_id) {
            $active = RecipeVersion::withoutGlobalScopes()
                ->with($eagerLoads)
                ->find($targetRecipe->active_version_id);

            if ($active && $active->status === 'active') {
                return $active;
            }
        }

        $now = $at ?? now();

        return RecipeVersion::withoutGlobalScopes()
            ->with($eagerLoads)
            ->where('recipe_id', $targetRecipe->id)
            ->where('status', 'active')
            ->where(function ($q) use ($now): void {
                $q->whereNull('effective_from')->orWhere('effective_from', '<=', $now);
            })
            ->where(function ($q) use ($now): void {
                $q->whereNull('effective_to')->orWhere('effective_to', '>=', $now);
            })
            ->orderByDesc('version_number')
            ->first();
    }

    /**
     * Calculate component requirements, base-unit quantities, wastage, and recipe costing.
     *
     * @return array{
     *     recipe_id: int,
     *     recipe_version_id: int,
     *     version_number: int,
     *     output_quantity: string,
     *     requested_quantity: string,
     *     scale_factor: string,
     *     lines: array<int, array<string, mixed>>,
     *     aggregated_components: array<int, array<string, mixed>>,
     *     total_cost_precise: string,
     *     total_cost: string,
     *     unit_cost: string,
     *     selling_price: string,
     *     gross_profit: string,
     *     ingredient_cost_percentage: string
     * }
     */
    public function calculateRequirements(
        RecipeVersion $version,
        float|int|string $requestedOutputQty = '1',
        ?Shop $shop = null,
        bool $includeOptional = true,
        bool $includeCosts = true,
    ): array {
        $tenantId = (int) $version->tenant_id;
        $relations = [
            'lines' => fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $tenantId)->orderBy('sort_order')->orderBy('id'),
            'lines.componentProduct' => fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $tenantId),
            'lines.componentProduct.baseUnit',
            'lines.unit',
        ];
        if ($includeCosts) {
            $relations['recipe'] = fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $tenantId);
            $relations['recipe.product'] = fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $tenantId);
            $relations['recipe.product.catalogItem'] = fn ($q) => $q->withoutGlobalScopes()->where('tenant_id', $tenantId);
        }
        $version->loadMissing($relations);

        $requestedQty = $this->inventory->normalizeDecimal($requestedOutputQty, 4);
        if (bccomp($requestedQty, '0.0000', 4) <= 0) {
            throw ValidationException::withMessages([
                'quantity' => 'Requested recipe output quantity must be greater than zero.',
            ]);
        }

        $outputYield = $this->inventory->normalizeDecimal((string) $version->output_quantity, 4);
        if (bccomp($outputYield, '0.0000', 4) <= 0) {
            throw ValidationException::withMessages([
                'output_quantity' => 'Recipe version output quantity must be greater than zero.',
            ]);
        }

        $scaleFactor = bcdiv($requestedQty, $outputYield, 8);

        $lineBreakdowns = [];
        $aggregated = [];
        $totalCostPrecise = '0.0000';

        foreach ($version->lines as $line) {
            if (! $includeOptional && $line->is_optional) {
                continue;
            }

            $component = $line->componentProduct;
            $baseLineQty = bcmul($this->inventory->normalizeDecimal((string) $line->quantity, 4), $scaleFactor, 8);
            $wastagePct = $this->inventory->normalizeDecimal((string) $line->wastage_percent, 4);
            $wastageMultiplier = bcadd('1.00000000', bcdiv($wastagePct, '100', 8), 8);
            $effectiveInLineUnit = $this->inventory->roundDecimal(bcmul($baseLineQty, $wastageMultiplier, 8), 4);

            $lineUnitId = $line->unit_id;
            $targetBaseUnitId = $component->base_unit_id;

            if ($lineUnitId !== null && $targetBaseUnitId !== null && (int) $lineUnitId !== (int) $targetBaseUnitId) {
                $baseQty = $this->unitConverter->convert(
                    quantity: $effectiveInLineUnit,
                    fromUnit: (int) $lineUnitId,
                    toUnit: (int) $targetBaseUnitId,
                    tenantId: $tenantId,
                    productId: (int) $component->id,
                    scale: 4,
                );
            } else {
                $baseQty = $effectiveInLineUnit;
            }

            $unitCost = ! $includeCosts
                ? '0.0000'
                : ($shop !== null
                ? $this->inventory->getApplicableUnitCost($component, $shop)
                : $this->inventory->normalizeDecimal((string) ($component->cost_price ?? '0.00'), 4));

            $lineCost = $this->inventory->roundDecimal(bcmul($baseQty, $unitCost, 8), 4);
            $totalCostPrecise = bcadd($totalCostPrecise, $lineCost, 4);

            $lineBreakdowns[] = [
                'recipe_line_id' => $line->id,
                'component_product_id' => $component->id,
                'component_name' => $component->name,
                'component_sku' => $component->sku,
                'unit_id' => $lineUnitId,
                'unit_code' => $line->unit->code ?? $component->unit_of_measure,
                'unit_name' => $line->unit->name ?? $component->unit_of_measure,
                'quantity_in_unit' => $effectiveInLineUnit,
                'wastage_percent' => $this->inventory->roundDecimal($wastagePct, 2),
                'base_unit_id' => $targetBaseUnitId,
                'base_unit_code' => $component->baseUnit->code ?? $component->unit_of_measure,
                'base_quantity' => $baseQty,
                'unit_cost' => $unitCost,
                'line_cost' => $lineCost,
                'is_optional' => (bool) $line->is_optional,
            ];

            $cid = (int) $component->id;
            if (! isset($aggregated[$cid])) {
                $aggregated[$cid] = [
                    'product' => $component,
                    'component_product_id' => $cid,
                    'component_name' => $component->name,
                    'base_unit_id' => $targetBaseUnitId,
                    'base_unit_code' => $component->baseUnit->code ?? $component->unit_of_measure,
                    'unit_id' => $lineUnitId,
                    'quantity_in_unit' => $effectiveInLineUnit,
                    'base_quantity' => $baseQty,
                    'unit_cost' => $unitCost,
                    'line_cost' => $lineCost,
                ];
            } else {
                $aggregated[$cid]['base_quantity'] = bcadd($aggregated[$cid]['base_quantity'], $baseQty, 4);
                $aggregated[$cid]['line_cost'] = bcadd($aggregated[$cid]['line_cost'], $lineCost, 4);
                if ($aggregated[$cid]['unit_id'] === $lineUnitId) {
                    $aggregated[$cid]['quantity_in_unit'] = bcadd($aggregated[$cid]['quantity_in_unit'], $effectiveInLineUnit, 4);
                } else {
                    $aggregated[$cid]['unit_id'] = $targetBaseUnitId;
                    $aggregated[$cid]['quantity_in_unit'] = $aggregated[$cid]['base_quantity'];
                }
            }
        }

        ksort($aggregated, SORT_NUMERIC);

        $singleUnitPrice = '0.00';
        if ($includeCosts) {
            $parentProduct = $version->recipe->product;
            $singleUnitPrice = (string) ($parentProduct->catalogItem->selling_price ?? $parentProduct->selling_price ?? '0.00');
        }
        $totalSellingPrice = $this->inventory->roundDecimal(bcmul($singleUnitPrice, $requestedQty, 8), 2);
        $totalCostRounded = $this->inventory->roundDecimal($totalCostPrecise, 2);
        $unitCostPerOutput = $this->inventory->roundDecimal(bcdiv($totalCostPrecise, $requestedQty, 8), 2);
        $grossProfit = bcsub($totalSellingPrice, $totalCostRounded, 2);
        $ingredientCostPct = bccomp($totalSellingPrice, '0.00', 2) > 0
            ? $this->inventory->roundDecimal(bcmul(bcdiv($totalCostRounded, $totalSellingPrice, 8), '100', 8), 2)
            : '0.00';

        return [
            'recipe_id' => (int) $version->recipe_id,
            'recipe_version_id' => (int) $version->id,
            'version_number' => (int) $version->version_number,
            'output_quantity' => $outputYield,
            'requested_quantity' => $requestedQty,
            'scale_factor' => $this->inventory->roundDecimal($scaleFactor, 4),
            'lines' => $lineBreakdowns,
            'aggregated_components' => array_values($aggregated),
            'total_cost_precise' => $totalCostPrecise,
            'total_cost' => $totalCostRounded,
            'unit_cost' => $unitCostPerOutput,
            'selling_price' => $totalSellingPrice,
            'gross_profit' => $grossProfit,
            'ingredient_cost_percentage' => $ingredientCostPct,
        ];
    }

    /**
     * Calculate how many servings/units of a recipe-based product can be made from available unreserved stock.
     *
     * @return array{
     *     available_servings: int,
     *     limiting_ingredient: ?array{product_id: int, name: string, available_quantity: string, required_per_serving: string, base_unit_code: string, supported_servings: int},
     *     components: array<int, array<string, mixed>>
     * }
     */
    public function calculateAvailableServings(Product $product, Shop $shop, ?RecipeVersion $version = null): array
    {
        if ($product->consumptionPolicyEnum() !== ConsumptionPolicy::RECIPE) {
            $stock = InventoryStock::withoutGlobalScopes()
                ->where('tenant_id', $shop->tenant_id)
                ->where('shop_id', $shop->id)
                ->where('product_id', $product->id)
                ->first();
            $available = max(0, (int) floor((float) bcsub(
                $this->inventory->normalizeDecimal((string) ($stock->quantity ?? '0'), 4),
                $this->inventory->normalizeDecimal((string) ($stock->reserved_quantity ?? '0'), 4),
                4
            )));

            return [
                'available_servings' => $available,
                'limiting_ingredient' => null,
                'components' => [],
            ];
        }

        $activeVersion = $version ?? $this->resolveActiveVersion($product);
        if (! $activeVersion) {
            return [
                'available_servings' => 0,
                'limiting_ingredient' => null,
                'components' => [],
            ];
        }

        $requirements = $this->calculateRequirements($activeVersion, '1', $shop, includeOptional: false, includeCosts: false);
        $componentIds = array_column($requirements['aggregated_components'], 'component_product_id');
        $stocks = InventoryStock::withoutGlobalScopes()
            ->where('tenant_id', $shop->tenant_id)
            ->where('shop_id', $shop->id)
            ->whereIn('product_id', $componentIds)
            ->get()
            ->keyBy('product_id');

        $minServings = null;
        $limiting = null;
        $componentStatuses = [];

        foreach ($requirements['aggregated_components'] as $component) {
            $cid = (int) $component['component_product_id'];
            $stock = $stocks->get($cid);
            $qty = $this->inventory->normalizeDecimal((string) ($stock->quantity ?? '0.0000'), 4);
            $reserved = $this->inventory->normalizeDecimal((string) ($stock->reserved_quantity ?? '0.0000'), 4);
            $available = bcsub($qty, $reserved, 4);
            if (bccomp($available, '0.0000', 4) < 0) {
                $available = '0.0000';
            }

            $requiredPerServing = $component['base_quantity'];
            $supported = bccomp($requiredPerServing, '0.0000', 4) > 0
                ? (int) bcdiv($available, $requiredPerServing, 0)
                : 0;

            $entry = [
                'product_id' => $cid,
                'name' => $component['component_name'],
                'available_quantity' => $available,
                'required_per_serving' => $requiredPerServing,
                'base_unit_code' => $component['base_unit_code'],
                'supported_servings' => $supported,
            ];
            $componentStatuses[] = $entry;

            if ($minServings === null || $supported < $minServings) {
                $minServings = $supported;
                $limiting = $entry;
            }
        }

        return [
            'available_servings' => $minServings ?? 0,
            'limiting_ingredient' => $limiting,
            'components' => $componentStatuses,
        ];
    }

    /**
     * @param  array<string, mixed>  $versionData
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function createDraftVersionInternal(
        Recipe $recipe,
        array $versionData,
        array $lines,
        ?User $user,
        int $versionNumber,
    ): RecipeVersion {
        $version = RecipeVersion::query()->create([
            'tenant_id' => $recipe->tenant_id,
            'recipe_id' => $recipe->id,
            'version_number' => $versionNumber,
            'status' => 'draft',
            'output_quantity' => $versionData['output_quantity'],
            'output_unit_id' => $versionData['output_unit_id'],
            'effective_from' => $versionData['effective_from'] ?? null,
            'effective_to' => $versionData['effective_to'] ?? null,
            'created_by' => $user?->id,
            'notes' => $versionData['notes'] ?? null,
        ]);

        foreach (array_values($lines) as $idx => $line) {
            $component = Product::withoutGlobalScopes()->findOrFail((int) $line['component_product_id']);
            RecipeLine::query()->create([
                'tenant_id' => $recipe->tenant_id,
                'recipe_version_id' => $version->id,
                'component_product_id' => $component->id,
                'quantity' => $this->inventory->normalizeDecimal($line['quantity'], 4),
                'unit_id' => isset($line['unit_id']) && $line['unit_id'] !== '' ? (int) $line['unit_id'] : $component->base_unit_id,
                'wastage_percent' => $this->inventory->normalizeDecimal($line['wastage_percent'] ?? '0', 2),
                'is_optional' => (bool) ($line['is_optional'] ?? false),
                'sort_order' => (int) ($line['sort_order'] ?? $idx),
                'notes' => $line['notes'] ?? null,
            ]);
        }

        return $version;
    }

    private function assertTenantUnit(int $unitId, int $tenantId): Unit
    {
        $unit = Unit::query()->find($unitId);
        if (! $unit || ($unit->tenant_id !== null && (int) $unit->tenant_id !== $tenantId)) {
            throw ValidationException::withMessages([
                'unit_id' => 'Selected unit is invalid for this business.',
            ]);
        }

        return $unit;
    }

    private function assertNoCircularDependency(
        int $tenantId,
        int $targetParentId,
        int $componentId,
        ?int $ignoreRecipeId = null,
    ): void {
        $queue = [$componentId];
        $visited = [];

        while ($queue !== []) {
            $currentId = array_shift($queue);
            if ($currentId === $targetParentId) {
                throw ValidationException::withMessages([
                    'lines' => 'Circular recipe dependency detected: a component cannot transitively reference the parent product.',
                ]);
            }
            if (isset($visited[$currentId])) {
                continue;
            }
            $visited[$currentId] = true;

            $recipes = Recipe::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('product_id', $currentId)
                ->when($ignoreRecipeId !== null, fn ($q) => $q->where('id', '!=', $ignoreRecipeId))
                ->with(['activeVersion.lines', 'versions.lines'])
                ->get();

            foreach ($recipes as $subRecipe) {
                $version = $subRecipe->activeVersion ?? $subRecipe->versions->first();
                if (! $version) {
                    continue;
                }
                foreach ($version->lines as $subLine) {
                    $subCompId = (int) $subLine->component_product_id;
                    if (! isset($visited[$subCompId])) {
                        $queue[] = $subCompId;
                    }
                }
            }
        }
    }
}
