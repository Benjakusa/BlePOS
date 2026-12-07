<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Product;
use App\Services\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CatalogueController extends Controller
{
    public function index(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $query = CatalogItem::query()->with(['product.category', 'category']);
        if ($request->filled('q')) {
            $term = $request->string('q')->trim()->value();
            $query->whereHas('product', fn ($product) => $product->where('name', 'like', "%{$term}%")
                ->orWhere('sku', 'like', "%{$term}%")
                ->orWhere('barcode', 'like', "%{$term}%"));
        }
        if ($request->filled('status')) {
            $query->where('is_active', $request->string('status')->value() === 'active');
        }

        return view('tenant.catalog.products.index', [
            'catalogItems' => $query->latest('id')->paginate(50)->withQueryString(),
            'tenant' => $tenant,
        ]);
    }

    public function create(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        $products = Product::query()->where('is_active', true)
            ->whereDoesntHave('catalogItem')
            ->orderBy('name')->get();

        return view('tenant.catalog.products.create', [
            'tenant' => $tenant,
            'products' => $products,
            'selectedProductId' => $request->integer('product_id'),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('catalog.products.manage'), 403);

        $validated = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenant->id)],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $tenant->id)],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'tax_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'tax_type' => ['required', 'in:inclusive,exclusive'],
            'etims_tax_type_code' => ['nullable', 'in:A,B,C,D,E'],
            'etims_item_class_code' => ['required', 'regex:/^\d{8,10}$/'],
            'etims_item_type_code' => ['required', 'in:1,2,3'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $product = Product::query()->where('is_active', true)->findOrFail($validated['product_id']);
        abort_if($product->catalogItem()->exists(), 422, 'This Inventory product is already in the Catalogue.');

        CatalogItem::query()->create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'category_id' => $validated['category_id'] ?? $product->category_id,
            'selling_price' => $validated['selling_price'],
            'tax_rate' => $validated['tax_rate'],
            'tax_type' => $validated['tax_type'],
            'etims_tax_type_code' => $validated['etims_tax_type_code'] ?? null,
            'etims_item_class_code' => $validated['etims_item_class_code'],
            'etims_item_type_code' => $validated['etims_item_type_code'],
            'is_active' => $request->boolean('is_active', true),
        ]);

        return redirect()->route('tenant.products.index')->with('success', "{$product->name} is now configured in the Catalogue.");
    }

    public function show(Product $product): RedirectResponse
    {
        abort_if((int) $product->tenant_id !== (int) TenantContext::getTenantId(), 404);

        return redirect()->route('tenant.inventory.products.edit', $product);
    }

    public function edit(Product $product): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null || (int) $product->tenant_id !== (int) $tenant->id, 404);
        $item = CatalogItem::query()->where('product_id', $product->id)->firstOrFail();

        return view('tenant.catalog.products.edit', [
            'tenant' => $tenant,
            'product' => $product,
            'catalogItem' => $item,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null || (int) $product->tenant_id !== (int) $tenant->id, 404);
        abort_unless($request->user()?->hasPermission('catalog.products.manage'), 403);
        $item = CatalogItem::query()->where('product_id', $product->id)->firstOrFail();

        $validated = $request->validate([
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('tenant_id', $tenant->id)],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'tax_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'tax_type' => ['required', 'in:inclusive,exclusive'],
            'etims_tax_type_code' => ['nullable', 'in:A,B,C,D,E'],
            'etims_item_class_code' => ['required', 'regex:/^\d{8,10}$/'],
            'etims_item_type_code' => ['required', 'in:1,2,3'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $item->update([
            ...$validated,
            'etims_tax_type_code' => $validated['etims_tax_type_code'] ?? null,
            'is_active' => $request->boolean('is_active'),
        ]);

        return redirect()->route('tenant.products.index')->with('success', 'Catalogue settings updated.');
    }

    public function destroy(Request $request, Product $product): RedirectResponse
    {
        abort_if((int) $product->tenant_id !== (int) TenantContext::getTenantId(), 404);
        abort_unless($request->user()?->hasPermission('catalog.products.manage'), 403);
        CatalogItem::query()->where('product_id', $product->id)->update(['is_active' => false]);

        return redirect()->route('tenant.products.index')->with('success', 'Product removed from the Catalogue. Inventory and stock history were retained.');
    }
}
