<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\ConsumptionPolicy;
use App\Enums\ProductItemType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\RecipeVersion;
use App\Models\Shop;
use App\Services\InventoryService;
use App\Services\RecipeService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use App\Services\UnitConverter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RecipeController extends Controller
{
    public function __construct(
        private readonly RecipeService $recipeService,
        private readonly UnitConverter $unitConverter,
        private readonly InventoryService $inventoryService,
    ) {}

    public function index(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $shops = Shop::query()->orderBy('name')->get();
        $activeShopId = $request->integer('shop_id') ?: ShopContext::getShopId() ?: $shops->first()?->id;
        $activeShop = $activeShopId ? $shops->firstWhere('id', $activeShopId) : null;

        $query = Recipe::query()
            ->with(['product.catalogItem', 'product.baseUnit', 'outputUnit', 'activeVersion.lines.componentProduct'])
            ->latest('id');

        if ($request->filled('q')) {
            $term = $request->string('q')->trim()->value();
            $query->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%"));
            });
        }

        if ($request->filled('recipe_type')) {
            $query->where('recipe_type', $request->string('recipe_type')->value());
        }

        $recipes = $query->paginate(25)->withQueryString();

        $costSummaries = [];
        $availabilitySummaries = [];

        foreach ($recipes as $recipe) {
            if ($recipe->activeVersion) {
                $costSummaries[$recipe->id] = $this->recipeService->calculateRequirements($recipe->activeVersion, '1', $activeShop);
                if ($activeShop) {
                    $availabilitySummaries[$recipe->id] = $this->recipeService->calculateAvailableServings($recipe->product, $activeShop, $recipe->activeVersion);
                }
            }
        }

        return view('tenant.inventory.recipes.index', [
            'tenant' => $tenant,
            'recipes' => $recipes,
            'shops' => $shops,
            'activeShop' => $activeShop,
            'costSummaries' => $costSummaries,
            'availabilitySummaries' => $availabilitySummaries,
        ]);
    }

    public function create(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $sellableProducts = Product::query()
            ->with(['baseUnit', 'catalogItem'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $ingredients = Product::query()
            ->with(['baseUnit', 'stocks'])
            ->where('is_active', true)
            ->where('track_stock', true)
            ->orderBy('name')
            ->get();

        $units = $this->unitConverter->unitsForTenant((int) $tenant->id);
        $selectedProductId = $request->integer('product_id');

        return view('tenant.inventory.recipes.create', [
            'tenant' => $tenant,
            'sellableProducts' => $sellableProducts,
            'ingredients' => $ingredients,
            'units' => $units,
            'selectedProductId' => $selectedProductId,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $validated = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenant->id)],
            'name' => ['required', 'string', 'max:120'],
            'recipe_type' => ['required', 'string', 'in:recipe,bom,service_template'],
            'output_quantity' => ['required', 'numeric', 'min:0.0001'],
            'output_unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'is_default' => ['nullable', 'boolean'],
            'activate' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.component_product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenant->id)],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'lines.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'lines.*.wastage_percent' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'lines.*.is_optional' => ['nullable', 'boolean'],
        ]);

        $product = Product::query()->where('tenant_id', $tenant->id)->findOrFail($validated['product_id']);

        $recipe = $this->recipeService->createRecipe($product, [
            'name' => $validated['name'],
            'recipe_type' => $validated['recipe_type'],
            'output_quantity' => $validated['output_quantity'],
            'output_unit_id' => $validated['output_unit_id'] ?? $product->base_unit_id,
            'is_default' => $request->boolean('is_default', true),
            'activate' => $request->boolean('activate', true),
            'notes' => $validated['notes'] ?? null,
        ], $validated['lines'], $request->user());

        // Ensure product consumption policy is set to recipe when creating a default recipe
        if ($product->consumptionPolicyEnum() !== ConsumptionPolicy::RECIPE && $recipe->is_default) {
            $product->update([
                'consumption_policy' => ConsumptionPolicy::RECIPE->value,
                'item_type' => $product->item_type === ProductItemType::SERVICE->value
                    ? ProductItemType::SERVICE->value
                    : ProductItemType::COMPOSITE->value,
                'track_stock' => false,
            ]);
        }

        return redirect()->route('tenant.inventory.recipes.show', $recipe)
            ->with('success', "Recipe '{$recipe->name}' created.");
    }

    public function show(Request $request, Recipe $recipe): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null || (int) $recipe->tenant_id !== (int) $tenant->id, 404);

        $recipe->load([
            'product.catalogItem',
            'product.baseUnit',
            'outputUnit',
            'activeVersion.lines.componentProduct.baseUnit',
            'activeVersion.lines.unit',
            'versions.lines.componentProduct',
            'versions.lines.unit',
        ]);

        $shops = Shop::query()->orderBy('name')->get();
        $activeShopId = $request->integer('shop_id') ?: ShopContext::getShopId() ?: $shops->first()?->id;
        $activeShop = $activeShopId ? $shops->firstWhere('id', $activeShopId) : null;

        $displayVersion = $recipe->activeVersion ?? $recipe->versions->first();
        $breakdown = $displayVersion
            ? $this->recipeService->calculateRequirements($displayVersion, '1', $activeShop)
            : null;
        $availability = ($activeShop && $displayVersion)
            ? $this->recipeService->calculateAvailableServings($recipe->product, $activeShop, $displayVersion)
            : null;

        return view('tenant.inventory.recipes.show', [
            'tenant' => $tenant,
            'recipe' => $recipe,
            'displayVersion' => $displayVersion,
            'breakdown' => $breakdown,
            'availability' => $availability,
            'shops' => $shops,
            'activeShop' => $activeShop,
        ]);
    }

    public function edit(Recipe $recipe): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null || (int) $recipe->tenant_id !== (int) $tenant->id, 404);

        $recipe->load(['product.catalogItem', 'activeVersion.lines', 'versions.lines']);
        $baseVersion = $recipe->activeVersion ?? $recipe->versions->first();

        $ingredients = Product::query()
            ->with(['baseUnit', 'stocks'])
            ->where('is_active', true)
            ->where('track_stock', true)
            ->where('id', '!=', $recipe->product_id)
            ->orderBy('name')
            ->get();

        return view('tenant.inventory.recipes.edit', [
            'tenant' => $tenant,
            'recipe' => $recipe,
            'baseVersion' => $baseVersion,
            'ingredients' => $ingredients,
            'units' => $this->unitConverter->unitsForTenant((int) $tenant->id),
        ]);
    }

    public function storeVersion(Request $request, Recipe $recipe): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null || (int) $recipe->tenant_id !== (int) $tenant->id, 404);

        $validated = $request->validate([
            'output_quantity' => ['required', 'numeric', 'min:0.0001'],
            'output_unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'activate' => ['nullable', 'boolean'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.component_product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenant->id)],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'lines.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'lines.*.wastage_percent' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'lines.*.is_optional' => ['nullable', 'boolean'],
        ]);

        $version = $this->recipeService->createVersion(
            recipe: $recipe,
            data: [
                'output_quantity' => $validated['output_quantity'],
                'output_unit_id' => $validated['output_unit_id'] ?? $recipe->output_unit_id,
                'notes' => $validated['notes'] ?? null,
            ],
            lines: $validated['lines'],
            user: $request->user(),
            activate: $request->boolean('activate', true),
        );

        return redirect()->route('tenant.inventory.recipes.show', $recipe)
            ->with('success', "Recipe version v{$version->version_number} created".($version->status === 'active' ? ' and activated.' : ' as draft.'));
    }

    public function activateVersion(Request $request, Recipe $recipe, RecipeVersion $version): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null || (int) $recipe->tenant_id !== (int) $tenant->id || (int) $version->recipe_id !== (int) $recipe->id, 404);

        $this->recipeService->activateVersion($version, $request->user());

        return redirect()->route('tenant.inventory.recipes.show', $recipe)
            ->with('success', "Recipe version v{$version->version_number} is now active.");
    }

    public function previewCost(Request $request): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $validated = $request->validate([
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenant->id)],
            'output_quantity' => ['required', 'numeric', 'min:0.0001'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.component_product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenant->id)],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.0001'],
            'lines.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'lines.*.wastage_percent' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ]);

        $shop = Shop::query()->where('tenant_id', $tenant->id)->orderBy('id')->first();
        $outputYield = $this->inventoryService->normalizeDecimal((string) $validated['output_quantity'], 4);
        $totalCost = '0.0000';
        $lineCosts = [];

        foreach ($validated['lines'] as $line) {
            $component = Product::query()->where('tenant_id', $tenant->id)->findOrFail((int) $line['component_product_id']);
            $qty = $this->inventoryService->normalizeDecimal((string) $line['quantity'], 4);
            $wastage = $this->inventoryService->normalizeDecimal((string) ($line['wastage_percent'] ?? '0'), 4);
            $mult = bcadd('1.0000', bcdiv($wastage, '100', 8), 8);
            $effectiveQty = $this->inventoryService->roundDecimal(bcmul($qty, $mult, 8), 4);

            $fromUnitId = ! empty($line['unit_id']) ? (int) $line['unit_id'] : $component->base_unit_id;
            $baseQty = ($fromUnitId !== null && $component->base_unit_id !== null && $fromUnitId !== (int) $component->base_unit_id)
                ? $this->unitConverter->convert($effectiveQty, $fromUnitId, (int) $component->base_unit_id, (int) $tenant->id, (int) $component->id, 4)
                : $effectiveQty;

            $unitCost = $shop
                ? $this->inventoryService->getApplicableUnitCost($component, $shop)
                : $this->inventoryService->normalizeDecimal((string) $component->cost_price, 4);
            $cost = $this->inventoryService->roundDecimal(bcmul($baseQty, $unitCost, 8), 4);
            $totalCost = bcadd($totalCost, $cost, 4);

            $lineCosts[] = [
                'component_product_id' => $component->id,
                'base_quantity' => $baseQty,
                'line_cost' => $this->inventoryService->roundDecimal($cost, 2),
            ];
        }

        $unitCostPerOutput = $this->inventoryService->roundDecimal(bcdiv($totalCost, $outputYield, 8), 2);
        $sellingPrice = '0.00';
        if (! empty($validated['product_id'])) {
            $parent = Product::query()->with('catalogItem')->where('tenant_id', $tenant->id)->find($validated['product_id']);
            $sellingPrice = (string) ($parent->catalogItem->selling_price ?? $parent->selling_price ?? '0.00');
        }

        return response()->json([
            'total_batch_cost' => $this->inventoryService->roundDecimal($totalCost, 2),
            'unit_cost' => $unitCostPerOutput,
            'selling_price' => $this->inventoryService->roundDecimal($sellingPrice, 2),
            'gross_profit' => bcsub($this->inventoryService->roundDecimal($sellingPrice, 2), $unitCostPerOutput, 2),
            'lines' => $lineCosts,
        ]);
    }
}
