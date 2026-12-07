<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\ConsumptionPolicy;
use App\Http\Controllers\Controller;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Shop;
use App\Services\RecipeService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductLookupController extends Controller
{
    public function __construct(
        private readonly RecipeService $recipes,
    ) {}

    public function lookup(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && ($user->hasPermission('pos.sale.create') || $user->hasPermission('inventory.view') || $user->hasPermission('catalog.products.manage')), 403);
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $shopId = $request->integer('shop_id') ?: ShopContext::getShopId();
        $shop = $shopId ? Shop::query()->findOrFail($shopId) : null;
        if ($shop) {
            abort_unless((int) $shop->tenant_id === (int) $tenant->id, 404);
            abort_unless($user->canAccessShop($shop), 403);
        }

        $availableStock = InventoryStock::withoutGlobalScopes()
            ->selectRaw('COALESCE(SUM(quantity - reserved_quantity), 0)')
            ->whereColumn('product_id', 'products.id')
            ->where('tenant_id', $tenant->id);
        if ($shop) {
            $availableStock->where('shop_id', $shop->id);
        }

        $search = $request->string('q')->trim()->value() ?: $request->string('barcode')->trim()->value();
        $categoryId = $request->string('category_id')->trim()->value();
        $salonServices = $request->boolean('salon_services');
        abort_if($salonServices && ! in_array($tenant->industry, ['salon', 'beauty-salon', 'spa'], true), 403, 'Salon service lookup is only available to salon businesses.');

        $products = Product::query()
            ->with(['catalogItem.category', 'baseUnit'])
            ->addSelect(['available_quantity' => $availableStock])
            ->where('is_active', true)
            ->when($salonServices, fn ($query) => $query->where(fn ($q) => $q->where('unit_of_measure', 'service')->orWhere('item_type', 'service'))->where('track_stock', false))
            ->whereHas('catalogItem', fn ($catalog) => $catalog->where('is_active', true))
            ->where(function ($available) use ($shop): void {
                $available->where('track_stock', false)
                    ->orWhereIn('consumption_policy', [ConsumptionPolicy::RECIPE->value, ConsumptionPolicy::NONE->value, ConsumptionPolicy::MANUAL->value])
                    ->orWhere(function ($tracked) use ($shop): void {
                        $tracked->where('track_stock', true)
                            ->whereHas('stocks', function ($stock) use ($shop): void {
                                if ($shop) {
                                    $stock->where('shop_id', $shop->id);
                                }
                                $stock->whereColumn('inventory_stocks.quantity', '>', 'inventory_stocks.reserved_quantity');
                            });
                    });
            })
            ->when($categoryId !== '', fn ($query) => $query->whereHas('catalogItem', fn ($catalog) => $catalog->where('category_id', $categoryId)))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match->where('barcode', $search)
                ->orWhere('sku', $search)->orWhere('name', 'like', "%{$search}%")))
            ->orderBy('name')
            ->limit(40)
            ->get();

        $format = function (Product $product) use ($shop): array {
            $policy = $product->consumptionPolicyEnum();
            $availableQuantity = null;
            $limitingIngredient = null;

            if ($policy === ConsumptionPolicy::RECIPE && $shop) {
                $availability = $this->recipes->calculateAvailableServings($product, $shop);
                $availableQuantity = $availability['available_servings'];
                $limitingIngredient = $availability['limiting_ingredient'];
            } elseif ($policy === ConsumptionPolicy::OWN_STOCK && $product->track_stock) {
                $availableQuantity = (float) $product->available_quantity;
            }

            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'selling_price' => $product->catalogItem->selling_price,
                'tax_rate' => $product->catalogItem->tax_rate,
                'tax_type' => $product->catalogItem->tax_type,
                'unit_of_measure' => $product->baseUnit?->code ?? $product->unit_of_measure,
                'item_type' => $product->item_type,
                'consumption_policy' => $policy->value,
                'track_stock' => $product->track_stock,
                'available_quantity' => $availableQuantity,
                'limiting_ingredient' => $limitingIngredient,
                'requires_prescription' => (bool) ($product->metadata['requires_prescription'] ?? false),
                'is_controlled_substance' => (bool) ($product->metadata['is_controlled_substance'] ?? false),
                'category_name' => $product->catalogItem->category?->name ?? 'General',
                'image_url' => $product->imageUrl(),
            ];
        };

        if ($request->has('barcode') && ! $request->has('q')) {
            $product = $products->first(fn (Product $item) => $item->barcode === $request->string('barcode')->trim()->value());

            return $product
                ? response()->json(['found' => true, 'product' => $format($product)])
                : response()->json(['found' => false]);
        }

        return response()->json([
            'found' => $products->isNotEmpty(),
            'products' => $products->map($format),
        ]);
    }
}
