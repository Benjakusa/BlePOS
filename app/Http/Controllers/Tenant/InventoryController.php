<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\CatalogItem;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Services\InventoryService;
use App\Services\PharmacyService;
use App\Services\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly PharmacyService $pharmacyService,
    ) {}

    public function index(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        $q = $request->filled('q') ? $request->string('q')->trim()->value() : null;

        $query = InventoryStock::query()->with(['product.category', 'product.catalogItem', 'shop']);

        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->integer('shop_id'));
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

        $productQuery = Product::query()->with(['category', 'catalogItem', 'stocks']);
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

        return view('tenant.inventory.index', [
            'tenant' => $tenant,
            'stocks' => $stocks,
            'products' => $products,
            'shops' => $shops,
            'categories' => $categories,
            'cataloguedCount' => $cataloguedCount,
            'uncataloguedCount' => $uncataloguedCount,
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
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tax_type' => ['nullable', 'string', 'in:inclusive,exclusive'],
            'reorder_level' => ['nullable', 'integer', 'min:0'],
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
        if ($tenant->industry === 'pharmacy' && (float) ($validated['initial_stock'] ?? 0) > 0 && $request->boolean('track_stock', true)) {
            $request->validate([
                'batch_number' => ['required', 'string', 'max:64'],
                'expiry_date' => ['required', 'date', 'after:today'],
            ]);
        }

        $imagePath = $request->hasFile('image')
            ? $request->file('image')->store("tenants/{$tenant->id}/products", 'public')
            : null;

        $metadata = array_filter([
            'requires_prescription' => $request->boolean('requires_prescription') ?: null,
            'is_controlled_substance' => $request->boolean('is_controlled_substance') ?: null,
        ], fn ($v) => $v !== null);

        $product = DB::transaction(function () use ($tenant, $validated, $request, $imagePath, $metadata): Product {
            $product = Product::query()->create([
                'tenant_id' => $tenant->id,
                'category_id' => $validated['category_id'] ?? null,
                'name' => $validated['name'],
                'sku' => $validated['sku'],
                'barcode' => $validated['barcode'] ?? null,
                'unit_of_measure' => $validated['unit_of_measure'] ?? 'piece',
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
                'track_stock' => $request->has('track_stock') ? $request->boolean('track_stock') : true,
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
                            quantity: $initialStock,
                            user: $request->user(),
                            supplierName: $validated['supplier_name'] ?? null,
                            batchNumber: $validated['batch_number'] ?? null,
                            expiryDate: $validated['expiry_date'] ?? null,
                            reason: 'Initial inventory registration stock receipt'
                        );
                    }
                }
            }

            return $product;
        });

        return redirect()->route('tenant.inventory.index')
            ->with('success', "Product '{$product->name}' registered in Inventory. Add it to Catalogue when ready to sell in POS.");
    }

    public function editProduct(Product $product): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null || (int) $product->tenant_id !== (int) $tenant->id, 403);

        return view('tenant.inventory.products-edit', [
            'tenant' => $tenant,
            'product' => $product->load('catalogItem'),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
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
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tax_type' => ['nullable', 'string', 'in:inclusive,exclusive'],
            'reorder_level' => ['nullable', 'integer', 'min:0'],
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

        $imagePath = $product->image_path;
        if ($request->hasFile('image')) {
            if ($imagePath) {
                Storage::disk('public')->delete($imagePath);
            }
            $imagePath = $request->file('image')->store("tenants/{$tenant->id}/products", 'public');
        }

        $metadata = $product->metadata ?? [];
        if ($tenant->industry === 'pharmacy') {
            $metadata['requires_prescription'] = $request->boolean('requires_prescription');
            $metadata['is_controlled_substance'] = $request->boolean('is_controlled_substance');
        }

        DB::transaction(function () use ($product, $tenant, $validated, $request, $imagePath, $metadata): void {
            $product->update([
                'category_id' => $validated['category_id'] ?? $product->category_id,
                'name' => $validated['name'],
                'sku' => $validated['sku'],
                'barcode' => $validated['barcode'] ?? null,
                'unit_of_measure' => $validated['unit_of_measure'] ?? $product->unit_of_measure,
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
                'track_stock' => $request->has('track_stock') ? $request->boolean('track_stock') : $product->track_stock,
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

        return view('tenant.inventory.adjust', [
            'tenant' => $tenant,
            'products' => $products,
            'shops' => $shops,
            'selectedProductId' => $selectedProductId,
            'selectedShopId' => $selectedShopId,
        ]);
    }

    public function adjust(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');
        abort_unless($request->user()?->hasPermission('inventory.adjust'), 403, 'Insufficient permission.');

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'shop_id' => ['required', 'integer', 'exists:shops,id'],
            'delta' => ['required', 'numeric', 'not_in:0'],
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

        $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));

        $this->inventoryService->adjustStock(
            product: $product,
            shop: $shop,
            quantityDelta: (float) $validated['delta'],
            type: $validated['type'],
            user: $request->user(),
            reason: $validated['reason'],
            idempotencyKey: $idempotencyKey !== '' ? $idempotencyKey : null,
        );

        return redirect()->route('tenant.inventory.index', ['shop_id' => $shop->id])
            ->with('success', "Stock adjusted by {$validated['delta']} for {$product->name}.");
    }

    public function receiveForm(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        $products = Product::query()->where('track_stock', true)->where('is_active', true)->orderBy('name')->get();
        $shops = Shop::query()->orderBy('name')->get();

        return view('tenant.inventory.receive', [
            'tenant' => $tenant,
            'products' => $products,
            'shops' => $shops,
            'selectedProductId' => $request->integer('product_id'),
            'selectedShopId' => $request->integer('shop_id'),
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
            'quantity' => ['required', 'numeric', 'min:0.01'],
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
        }

        $product = Product::query()->findOrFail($validated['product_id']);
        abort_if((int) $product->tenant_id !== (int) $tenant->id, 403);

        $shop = Shop::query()->findOrFail($validated['shop_id']);
        abort_if((int) $shop->tenant_id !== (int) $tenant->id, 403);

        $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));

        DB::transaction(function () use ($tenant, $product, $shop, $validated, $request, $idempotencyKey): void {
            $product->update(array_filter([
                'cost_price' => $validated['cost_price'],
                'supplier_name' => $validated['supplier_name'] ?? $product->supplier_name,
                'batch_number' => $validated['batch_number'] ?? $product->batch_number,
                'expiry_date' => $validated['expiry_date'] ?? $product->expiry_date,
            ], fn ($v) => $v !== null));
            if ($tenant->industry === 'pharmacy') {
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

        $query = StockMovement::query()->with(['product', 'shop', 'user'])->latest();

        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->integer('shop_id'));
        }

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->integer('product_id'));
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
}
