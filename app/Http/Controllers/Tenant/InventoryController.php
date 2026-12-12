<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\ConsumptionPolicy;
use App\Enums\ProductItemType;
use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Services\InventoryService;
use App\Services\PharmacyService;
use App\Services\RecipeService;
use App\Services\ShopContext;
use App\Services\TenantCapabilities;
use App\Services\TenantContext;
use App\Services\UnitConverter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly PharmacyService $pharmacyService,
        private readonly UnitConverter $unitConverter,
        private readonly RecipeService $recipeService,
        private readonly TenantCapabilities $capabilities,
    ) {}

    public function index(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        $q = $request->filled('q') ? $request->string('q')->trim()->value() : null;
        $itemType = $request->filled('item_type') ? $request->string('item_type')->value() : null;

        $query = InventoryStock::query()->with(['product.category', 'product.catalogItem', 'product.baseUnit', 'shop']);

        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->integer('shop_id'));
        }

        if ($itemType !== null && $itemType !== '') {
            $query->whereHas('product', fn ($p) => $p->where('item_type', $itemType));
        }

        if ($request->filled('low_stock') && $request->boolean('low_stock')) {
            $query->whereHas('product', function ($p): void {
                $p->whereColumn('inventory_stocks.quantity', '<=', 'products.reorder_level');
            });
        }

        if ($q !== null && $q !== '') {
            $query->whereHas('product', function ($p) use ($q): void {
                $p->where('name', 'like', "%{$q}%")
                    ->orWhere('sku', 'like', "%{$q}%")
                    ->orWhere('barcode', 'like', "%{$q}%")
                    ->orWhere('supplier_name', 'like', "%{$q}%")
                    ->orWhere('batch_number', 'like', "%{$q}%");
            });
        }

        $stocks = $query->paginate(50, ['*'], 'stocks_page')->withQueryString();

        $productQuery = Product::query()->with([
            'category',
            'catalogItem',
            'stocks',
            'baseUnit',
            'defaultRecipe.activeVersion.lines.componentProduct.baseUnit',
            'defaultRecipe.activeVersion.lines.unit',
        ]);
        if ($q !== null && $q !== '') {
            $productQuery->where(function ($p) use ($q): void {
                $p->where('name', 'like', "%{$q}%")
                    ->orWhere('sku', 'like', "%{$q}%")
                    ->orWhere('barcode', 'like', "%{$q}%")
                    ->orWhere('supplier_name', 'like', "%{$q}%")
                    ->orWhere('batch_number', 'like', "%{$q}%");
            });
        }
        if ($request->filled('category_id')) {
            $productQuery->where('category_id', $request->integer('category_id'));
        }
        if ($itemType !== null && $itemType !== '') {
            $productQuery->where('item_type', $itemType);
        }
        if ($request->string('catalog_status')->value() === 'uncatalogued') {
            $productQuery->whereDoesntHave('catalogItem', fn ($ci) => $ci->where('is_active', true));
        } elseif ($request->string('catalog_status')->value() === 'catalogued') {
            $productQuery->whereHas('catalogItem', fn ($ci) => $ci->where('is_active', true));
        }

        $products = $productQuery->latest('id')->paginate(25, ['*'], 'products_page')->withQueryString();

        $cataloguedCount = CatalogItem::query()->where('is_active', true)->count();
        $uncataloguedCount = Product::query()->whereDoesntHave('catalogItem')->count();

        $shops = Shop::query()->orderBy('name')->get();
        $categories = Category::query()->orderBy('name')->get();

        $activeShopId = $request->integer('shop_id') ?: ShopContext::getShopId() ?: $shops->first()?->id;
        $activeShop = $activeShopId ? $shops->firstWhere('id', $activeShopId) : null;

        $recipeAvailability = [];
        if ($activeShop) {
            foreach ($products as $prod) {
                if ($prod->consumptionPolicyEnum() === ConsumptionPolicy::RECIPE) {
                    $recipeAvailability[$prod->id] = $this->recipeService->calculateAvailableServings($prod, $activeShop);
                }
            }
        }

        return view('tenant.inventory.index', [
            'tenant' => $tenant,
            'stocks' => $stocks,
            'products' => $products,
            'shops' => $shops,
            'categories' => $categories,
            'cataloguedCount' => $cataloguedCount,
            'uncataloguedCount' => $uncataloguedCount,
            'itemTypes' => ProductItemType::cases(),
            'activeShop' => $activeShop,
            'recipeAvailability' => $recipeAvailability,
            'tenantCapabilities' => $this->capabilities->all($tenant),
        ]);
    }

    public function createProduct(): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        return view('tenant.inventory.products-create', [
            'tenant' => $tenant,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'shops' => Shop::query()->where('is_active', true)->orderBy('name')->get(),
            'units' => $this->unitConverter->unitsForTenant((int) $tenant->id),
            'itemTypes' => ProductItemType::cases(),
            'consumptionPolicies' => ConsumptionPolicy::cases(),
            'tenantCapabilities' => $this->capabilities->all($tenant),
            'generatedBatchNumber' => $tenant->industry === 'pharmacy' ? null : $this->generateInventoryBatchNumber(),
        ]);
    }

    public function storeProduct(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => [
                'required',
                'string',
                'max:64',
                Rule::unique('products', 'sku')->where('tenant_id', $tenant->id),
            ],
            'barcode' => ['nullable', 'string', 'max:64'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $tenant->id)],
            'unit_of_measure' => ['nullable', 'string', 'max:20'],
            'base_unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'item_type' => ['nullable', 'string', Rule::in(ProductItemType::values())],
            'consumption_policy' => ['nullable', 'string', Rule::in(ConsumptionPolicy::values())],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tax_type' => ['nullable', 'string', 'in:inclusive,exclusive'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'batch_number' => ['nullable', 'string', 'max:100'],
            'expiry_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:1000'],
            'track_stock' => ['nullable', 'boolean'],
            'is_reusable' => ['nullable', 'boolean'],
            'availability_period_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'requires_prescription' => ['nullable', 'boolean'],
            'is_controlled_substance' => ['nullable', 'boolean'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'initial_stock' => ['nullable', 'numeric', 'min:0'],
            'shop_id' => ['nullable', 'integer', Rule::exists('shops', 'id')->where('tenant_id', $tenant->id)],
        ]);

        if (! empty($validated['base_unit_id'])) {
            $unit = Unit::query()->findOrFail((int) $validated['base_unit_id']);
            abort_if($unit->tenant_id !== null && (int) $unit->tenant_id !== (int) $tenant->id, 403, 'Invalid unit for this business.');
        }

        if ($tenant->industry === 'pharmacy' && (float) ($validated['initial_stock'] ?? 0) > 0 && $request->boolean('track_stock', true)) {
            $request->validate([
                'batch_number' => ['required', 'string', 'max:64'],
                'expiry_date' => ['required', 'date', 'after:today'],
            ]);
        }

        if ($tenant->industry !== 'pharmacy') {
            if ((float) ($validated['initial_stock'] ?? 0) > 0 && $request->boolean('track_stock', true)) {
                $validated['batch_number'] = $validated['batch_number'] ?: $this->generateInventoryBatchNumber();
            } else {
                $validated['batch_number'] = null;
            }
        }

        $imagePath = $request->hasFile('image')
            ? $this->storeCompressedProductImage($request->file('image'), $tenant->id)
            : null;

        $metadata = array_filter([
            'requires_prescription' => $request->boolean('requires_prescription') ?: null,
            'is_controlled_substance' => $request->boolean('is_controlled_substance') ?: null,
        ], fn ($v) => $v !== null);

        $product = DB::transaction(function () use ($tenant, $validated, $request, $imagePath, $metadata): Product {
            $baseUnit = ! empty($validated['base_unit_id'])
                ? Unit::query()->find((int) $validated['base_unit_id'])
                : $this->unitConverter->resolveUnitByNameOrCode($validated['unit_of_measure'] ?? 'piece', (int) $tenant->id);

            $policy = $validated['consumption_policy'] ?? ($request->has('track_stock') && ! $request->boolean('track_stock')
                ? ConsumptionPolicy::NONE->value
                : ConsumptionPolicy::OWN_STOCK->value);

            $trackStock = $policy === ConsumptionPolicy::OWN_STOCK->value
                ? ($request->has('track_stock') ? $request->boolean('track_stock') : true)
                : false;

            $itemType = $validated['item_type'] ?? match ($policy) {
                ConsumptionPolicy::RECIPE->value => ProductItemType::COMPOSITE->value,
                ConsumptionPolicy::NONE->value => ProductItemType::NON_STOCK->value,
                default => ProductItemType::STOCK_ITEM->value,
            };

            $product = Product::query()->create([
                'tenant_id' => $tenant->id,
                'category_id' => $validated['category_id'] ?? null,
                'name' => $validated['name'],
                'sku' => $validated['sku'],
                'barcode' => $validated['barcode'] ?? null,
                'unit_of_measure' => $validated['unit_of_measure'] ?? ($baseUnit?->code ?? 'piece'),
                'base_unit_id' => $baseUnit?->id,
                'item_type' => $itemType,
                'consumption_policy' => $policy,
                'supplier_name' => $validated['supplier_name'] ?? null,
                'batch_number' => $validated['batch_number'] ?? null,
                'expiry_date' => $validated['expiry_date'] ?? null,
                'cost_price' => $validated['cost_price'],
                'selling_price' => $validated['selling_price'] ?? 0.00,
                'tax_rate' => $validated['tax_rate'] ?? 16.00,
                'tax_type' => $validated['tax_type'] ?? 'inclusive',
                'reorder_level' => $validated['reorder_level'] ?? 5,
                'description' => $validated['description'] ?? null,
                'image_path' => $imagePath,
                'track_stock' => $trackStock,
                'is_reusable' => $request->boolean('is_reusable'),
                'availability_period_hours' => $request->boolean('is_reusable') ? ($validated['availability_period_hours'] ?? 24) : null,
                'is_active' => true,
                'metadata' => $metadata ?: null,
            ]);

            $this->inventoryService->syncIndustryProductLinks($product, $tenant);

            $initialStock = (float) ($validated['initial_stock'] ?? 0);
            if ($initialStock > 0 && $product->track_stock) {
                $shop = isset($validated['shop_id'])
                    ? Shop::query()->where('tenant_id', $tenant->id)->findOrFail($validated['shop_id'])
                    : Shop::query()->where('tenant_id', $tenant->id)->orderBy('id')->first();

                if ($shop) {
                    if ($tenant->industry === 'pharmacy') {
                        $this->pharmacyService->recordBatch($shop, $product, [
                            'batch_number' => $validated['batch_number'],
                            'expiry_date' => $validated['expiry_date'],
                            'supplier_name' => $validated['supplier_name'] ?? null,
                            'manufacturing_date' => null,
                            'initial_quantity' => $initialStock,
                            'unit_cost' => $validated['cost_price'],
                        ], $request->user());
                    } else {
                        $this->inventoryService->receiveStock(
                            product: $product,
                            shop: $shop,
                            quantity: (string) $validated['initial_stock'],
                            user: $request->user(),
                            supplierName: $validated['supplier_name'] ?? null,
                            batchNumber: $validated['batch_number'] ?? null,
                            expiryDate: $validated['expiry_date'] ?? null,
                            reason: 'Initial inventory registration stock receipt',
                            unitCost: (string) $validated['cost_price'],
                        );
                    }
                }
            }

            return $product;
        });

        if ($product->consumptionPolicyEnum() === ConsumptionPolicy::RECIPE) {
            return redirect()->route('tenant.inventory.recipes.create', ['product_id' => $product->id])
                ->with('success', "Composite product '{$product->name}' registered. Now configure its recipe or bill of materials.");
        }

        return redirect()->route('tenant.inventory.index')
            ->with('success', "Product '{$product->name}' registered in Inventory. Add it to Catalogue when ready to sell in POS.");
    }

    public function editProduct(Product $product): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null || (int) $product->tenant_id !== (int) $tenant->id, 403);

        return view('tenant.inventory.products-edit', [
            'tenant' => $tenant,
            'product' => $product->load(['catalogItem', 'baseUnit', 'defaultRecipe.activeVersion']),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'units' => $this->unitConverter->unitsForTenant((int) $tenant->id),
            'itemTypes' => ProductItemType::cases(),
            'consumptionPolicies' => ConsumptionPolicy::cases(),
            'productRecipes' => Recipe::query()->where('product_id', $product->id)->orderByDesc('is_default')->orderBy('name')->get(),
            'tenantCapabilities' => $this->capabilities->all($tenant),
        ]);
    }

    public function updateProduct(Request $request, Product $product): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null || (int) $product->tenant_id !== (int) $tenant->id, 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => [
                'required',
                'string',
                'max:64',
                Rule::unique('products', 'sku')->where('tenant_id', $tenant->id)->ignore($product->id),
            ],
            'barcode' => ['nullable', 'string', 'max:64'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $tenant->id)],
            'unit_of_measure' => ['nullable', 'string', 'max:20'],
            'base_unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'item_type' => ['nullable', 'string', Rule::in(ProductItemType::values())],
            'consumption_policy' => ['nullable', 'string', Rule::in(ConsumptionPolicy::values())],
            'default_recipe_id' => ['nullable', 'integer', Rule::exists('recipes', 'id')->where('tenant_id', $tenant->id)],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tax_type' => ['nullable', 'string', 'in:inclusive,exclusive'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'batch_number' => ['nullable', 'string', 'max:100'],
            'expiry_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:1000'],
            'track_stock' => ['nullable', 'boolean'],
            'is_reusable' => ['nullable', 'boolean'],
            'availability_period_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'requires_prescription' => ['nullable', 'boolean'],
            'is_controlled_substance' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        if (! empty($validated['base_unit_id'])) {
            $unit = Unit::query()->findOrFail((int) $validated['base_unit_id']);
            abort_if($unit->tenant_id !== null && (int) $unit->tenant_id !== (int) $tenant->id, 403, 'Invalid unit for this business.');
        }

        $imagePath = $product->image_path;
        if ($request->hasFile('image')) {
            if ($imagePath) {
                Storage::delete($imagePath);
            }
            $imagePath = $this->storeCompressedProductImage($request->file('image'), $tenant->id);
        }

        $metadata = $product->metadata ?? [];
        if ($tenant->industry === 'pharmacy') {
            $metadata['requires_prescription'] = $request->boolean('requires_prescription');
            $metadata['is_controlled_substance'] = $request->boolean('is_controlled_substance');
        }

        DB::transaction(function () use ($product, $tenant, $validated, $request, $imagePath, $metadata): void {
            $baseUnit = ! empty($validated['base_unit_id'])
                ? Unit::query()->find((int) $validated['base_unit_id'])
                : ($product->base_unit_id ? Unit::query()->find($product->base_unit_id) : null);

            $policy = $validated['consumption_policy'] ?? $product->consumption_policy;
            $trackStock = $request->has('track_stock') ? $request->boolean('track_stock') : $product->track_stock;
            if (in_array($policy, [ConsumptionPolicy::RECIPE->value, ConsumptionPolicy::NONE->value], true)) {
                $trackStock = false;
            }

            $product->update([
                'category_id' => $validated['category_id'] ?? $product->category_id,
                'name' => $validated['name'],
                'sku' => $validated['sku'],
                'barcode' => $validated['barcode'] ?? null,
                'unit_of_measure' => $validated['unit_of_measure'] ?? ($baseUnit?->code ?? $product->unit_of_measure),
                'base_unit_id' => $baseUnit?->id ?? $product->base_unit_id,
                'item_type' => $validated['item_type'] ?? $product->item_type,
                'consumption_policy' => $policy,
                'default_recipe_id' => array_key_exists('default_recipe_id', $validated) ? $validated['default_recipe_id'] : $product->default_recipe_id,
                'supplier_name' => $validated['supplier_name'] ?? null,
                'batch_number' => $validated['batch_number'] ?? null,
                'expiry_date' => $validated['expiry_date'] ?? null,
                'cost_price' => $validated['cost_price'],
                'selling_price' => $validated['selling_price'] ?? $product->selling_price,
                'tax_rate' => $validated['tax_rate'] ?? $product->tax_rate,
                'tax_type' => $validated['tax_type'] ?? $product->tax_type,
                'reorder_level' => $validated['reorder_level'] ?? $product->reorder_level,
                'description' => $validated['description'] ?? null,
                'image_path' => $imagePath,
                'track_stock' => $trackStock,
                'is_reusable' => $request->boolean('is_reusable'),
                'availability_period_hours' => $request->boolean('is_reusable') ? ($validated['availability_period_hours'] ?? $product->availability_period_hours ?? 24) : null,
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : $product->is_active,
                'metadata' => $metadata ?: null,
            ]);

            $this->inventoryService->syncIndustryProductLinks($product, $tenant);
        });

        return redirect()->route('tenant.inventory.index')
            ->with('success', "Inventory record for '{$product->name}' updated.");
    }

    public function adjustForm(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        $products = Product::query()->where('track_stock', true)->where('is_active', true)->orderBy('name')->get();
        $shops = Shop::query()->orderBy('name')->get();

        $selectedProductId = $request->integer('product_id');
        $selectedShopId = $request->integer('shop_id');
        $stockQuantities = InventoryStock::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->whereIn('shop_id', $shops->pluck('id'))
            ->get(['product_id', 'shop_id', 'quantity'])
            ->mapWithKeys(fn (InventoryStock $stock): array => [
                $stock->product_id.':'.$stock->shop_id => (string) $stock->quantity,
            ]);

        return view('tenant.inventory.adjust', [
            'tenant' => $tenant,
            'products' => $products,
            'shops' => $shops,
            'selectedProductId' => $selectedProductId,
            'selectedShopId' => $selectedShopId,
            'stockQuantities' => $stockQuantities,
        ]);
    }

    public function adjust(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');
        abort_unless($request->user()?->hasPermission('inventory.adjust'), 403, 'Insufficient permission.');

        // Keep older clients working while the adjustment form uses the clearer quantity field.
        if (! $request->exists('quantity') && $request->exists('delta')) {
            $request->merge(['quantity' => $request->input('delta')]);
        }

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'shop_id' => ['required', 'integer', 'exists:shops,id'],
            'quantity' => ['required', 'numeric', 'regex:/^-?\d{1,11}(?:\.\d{1,4})?$/'],
            'type' => ['required', 'string', Rule::in([
                StockMovementType::ADJUSTMENT->value,
                StockMovementType::WASTE->value,
                StockMovementType::DAMAGE->value,
                StockMovementType::RETURN->value,
                StockMovementType::INTERNAL_USE->value,
            ])],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $product = Product::query()->findOrFail($validated['product_id']);
        abort_if((int) $product->tenant_id !== (int) $tenant->id, 403);

        $shop = Shop::query()->findOrFail($validated['shop_id']);
        abort_if((int) $shop->tenant_id !== (int) $tenant->id, 403);

        if ($validated['type'] === StockMovementType::ADJUSTMENT->value && (float) $validated['quantity'] < 0) {
            throw ValidationException::withMessages(['quantity' => 'Actual stock count cannot be below zero.']);
        }
        if ($validated['type'] !== StockMovementType::ADJUSTMENT->value && (float) $validated['quantity'] === 0.0) {
            throw ValidationException::withMessages(['quantity' => 'Enter a non-zero quantity change.']);
        }

        $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));

        if ($validated['type'] === StockMovementType::ADJUSTMENT->value) {
            $movement = $this->inventoryService->setStockToActual(
                product: $product,
                shop: $shop,
                actualQuantity: (string) $validated['quantity'],
                user: $request->user(),
                reason: $validated['reason'],
                idempotencyKey: $idempotencyKey !== '' ? $idempotencyKey : null,
            );
            $message = $movement
                ? "Stock count updated to {$movement->balance_after} for {$product->name}."
                : "The actual count for {$product->name} already matches the recorded stock.";
        } else {
            $this->inventoryService->adjustStock(
                product: $product,
                shop: $shop,
                quantityDelta: (string) $validated['quantity'],
                type: $validated['type'],
                user: $request->user(),
                reason: $validated['reason'],
                idempotencyKey: $idempotencyKey !== '' ? $idempotencyKey : null,
            );
            $message = "Stock adjusted by {$validated['quantity']} for {$product->name}.";
        }

        return redirect()->route('tenant.inventory.index', ['shop_id' => $shop->id])
            ->with('success', $message);
    }

    public function receiveForm(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        $products = Product::query()->with('baseUnit')->where('track_stock', true)->where('is_active', true)->orderBy('name')->get();
        $shops = Shop::query()->orderBy('name')->get();

        return view('tenant.inventory.receive', [
            'tenant' => $tenant,
            'products' => $products,
            'shops' => $shops,
            'units' => $this->unitConverter->unitsForTenant((int) $tenant->id),
            'selectedProductId' => $request->integer('product_id'),
            'selectedShopId' => $request->integer('shop_id'),
            'generatedBatchNumber' => $tenant->industry === 'pharmacy' ? null : $this->generateInventoryBatchNumber(),
        ]);
    }

    public function receive(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');
        abort_unless($request->user()?->hasPermission('inventory.receive'), 403, 'Insufficient permission.');

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'shop_id' => ['required', 'integer', 'exists:shops,id'],
            'quantity' => ['required', 'numeric', 'min:0.0001'],
            'unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'batch_number' => ['nullable', 'string', 'max:100'],
            'expiry_date' => ['nullable', 'date'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if ($tenant->industry === 'pharmacy') {
            $validated = array_merge($validated, $request->validate([
                'batch_number' => ['required', 'string', 'max:64'],
                'expiry_date' => ['required', 'date', 'after:today'],
            ]));
        } else {
            $validated['batch_number'] = ($validated['batch_number'] ?? null) ?: $this->generateInventoryBatchNumber();
        }

        $product = Product::query()->findOrFail($validated['product_id']);
        abort_if((int) $product->tenant_id !== (int) $tenant->id, 403);

        $shop = Shop::query()->findOrFail($validated['shop_id']);
        abort_if((int) $shop->tenant_id !== (int) $tenant->id, 403);

        $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));

        DB::transaction(function () use ($tenant, $product, $shop, $validated, $request, $idempotencyKey): void {
            $product->update(array_filter([
                'supplier_name' => $validated['supplier_name'] ?? $product->supplier_name,
                'batch_number' => $validated['batch_number'] ?? $product->batch_number,
                'expiry_date' => $validated['expiry_date'] ?? $product->expiry_date,
            ], fn ($v) => $v !== null));
            if ($tenant->industry === 'pharmacy') {
                $product->update(['cost_price' => $validated['cost_price']]);
                $this->pharmacyService->recordBatch($shop, $product, [
                    'batch_number' => $validated['batch_number'],
                    'expiry_date' => $validated['expiry_date'],
                    'supplier_name' => $validated['supplier_name'] ?? null,
                    'initial_quantity' => (float) $validated['quantity'],
                    'unit_cost' => $validated['cost_price'],
                ], $request->user());
            } else {
                $this->inventoryService->receiveStock(
                    product: $product,
                    shop: $shop,
                    quantity: (string) $validated['quantity'],
                    user: $request->user(),
                    referenceId: $validated['reference_number'] ?? null,
                    supplierName: $validated['supplier_name'] ?? null,
                    batchNumber: $validated['batch_number'] ?? null,
                    expiryDate: $validated['expiry_date'] ?? null,
                    reason: $validated['notes'] ?? null,
                    unitCost: (string) $validated['cost_price'],
                    idempotencyKey: $idempotencyKey !== '' ? $idempotencyKey : null,
                    unitId: ! empty($validated['unit_id']) ? (int) $validated['unit_id'] : null,
                );
            }
        });

        return redirect()->route('tenant.inventory.index', ['shop_id' => $shop->id])
            ->with('success', "Received {$validated['quantity']} units of {$product->name}.");
    }

    public function movements(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');
        abort_unless($request->user()?->hasPermission('inventory.view'), 403);

        $query = StockMovement::query()->with(['product.baseUnit', 'shop', 'user', 'unit'])->latest();

        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->integer('shop_id'));
        }

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->integer('product_id'));
        }

        if ($request->filled('movement_group_id')) {
            $query->where('movement_group_id', $request->string('movement_group_id')->trim()->value());
        }

        if ($request->filled('type')) {
            $typeParam = $request->string('type')->value();
            $normalized = StockMovementType::tryFromLegacy($typeParam);
            if ($normalized !== null && $normalized->value !== $typeParam) {
                $query->whereIn('type', [$typeParam, $normalized->value]);
            } else {
                $query->where('type', $typeParam);
            }
        }

        $movements = $query->paginate(50)->withQueryString();
        $shops = Shop::query()->orderBy('name')->get();

        return view('tenant.inventory.movements', [
            'tenant' => $tenant,
            'movements' => $movements,
            'shops' => $shops,
            'movementTypes' => StockMovementType::cases(),
        ]);
    }

    private function generateInventoryBatchNumber(): string
    {
        return 'LOT-'.(string) Str::ulid();
    }

    /**
     * Compress and store a product image on the default disk (S3 in production).
     */
    private function storeCompressedProductImage(UploadedFile $file, int $tenantId): string
    {
        $maxDimension = 1200;
        $quality = 80;

        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($image === false) {
            $storedPath = $file->store("tenants/{$tenantId}/products");
            if (! is_string($storedPath) || $storedPath === '') {
                throw new \RuntimeException('Failed to store product image.');
            }

            return $storedPath;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min($maxDimension / $width, $maxDimension / $height, 1);
        $newWidth = (int) max(1, round($width * $scale));
        $newHeight = (int) max(1, round($height * $scale));

        $resized = imagecreatetruecolor($newWidth, $newHeight);
        $white = imagecolorallocate($resized, 255, 255, 255);
        imagefill($resized, 0, 0, $white);
        imagealphablending($resized, true);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        $filename = 'tenants/'.$tenantId.'/products/'.Str::uuid().'.jpg';
        $tmp = tempnam(sys_get_temp_dir(), 'product_img_');
        imagejpeg($resized, $tmp, $quality);

        $contents = file_get_contents($tmp);
        unset($image, $resized);
        @unlink($tmp);

        if ($contents === false || ! Storage::put($filename, $contents)) {
            throw new \RuntimeException('Failed to store product image.');
        }

        return $filename;
    }

}
