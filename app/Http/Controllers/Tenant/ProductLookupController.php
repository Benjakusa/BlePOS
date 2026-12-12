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
use Illuminate\Support\Str;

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

        $exactCode = $request->string('code')->trim()->value() ?: $request->string('barcode')->trim()->value();
        $queryText = $request->string('q')->trim()->value();
        $isExactCodeLookup = ($request->has('code') || $request->has('barcode')) && ! $request->has('q');
        $search = $queryText !== '' ? $queryText : $exactCode;
        $categoryId = $request->string('category_id')->trim()->value();
        $salonServices = $request->boolean('salon_services');
        abort_if($salonServices && ! in_array($tenant->industry, ['salon', 'beauty-salon', 'spa'], true), 403, 'Salon service lookup is only available to salon businesses.');

        $baseCatalogQuery = fn () => Product::query()
            ->with([
                'catalogItem.category',
                'baseUnit',
                'defaultRecipe.activeVersion.lines.componentProduct.baseUnit',
                'defaultRecipe.activeVersion.lines.unit',
            ])
            ->addSelect(['available_quantity' => $availableStock])
            ->where('is_active', true)
            ->when($salonServices, fn ($query) => $query->where(fn ($q) => $q->where('unit_of_measure', 'service')->orWhere('item_type', 'service'))->where('track_stock', false))
            ->whereHas('catalogItem', fn ($catalog) => $catalog->where('is_active', true))
            ->when($categoryId !== '', fn ($query) => $query->whereHas('catalogItem', fn ($catalog) => $catalog->where('category_id', $categoryId)));

        $matchExactCode = function ($query, string $code): void {
            $query->where(fn ($match) => $match
                ->where('barcode', $code)
                ->orWhereRaw('LOWER(sku) = ?', [Str::lower($code)]));
        };

        $products = $baseCatalogQuery()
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
            ->when($isExactCodeLookup && $exactCode !== '', fn ($query) => $matchExactCode($query, $exactCode))
            ->when(! $isExactCodeLookup && $search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('barcode', $search)
                ->orWhereRaw('LOWER(sku) = ?', [Str::lower($search)])
                ->orWhere('name', 'like', "%{$search}%")))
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

        if ($isExactCodeLookup) {
            if ($exactCode === '') {
                return response()->json(['found' => false, 'reason' => 'not_found']);
            }

            $product = $products->first(fn (Product $item): bool => trim((string) $item->barcode) === $exactCode)
                ?? $products->first(fn (Product $item): bool => strcasecmp(trim((string) $item->sku), $exactCode) === 0);

            if ($product) {
                $formatted = $format($product);
                if ($formatted['track_stock'] && ($formatted['available_quantity'] ?? 0) <= 0) {
                    return response()->json([
                        'found' => false,
                        'reason' => 'out_of_stock',
                        'product_name' => $product->name,
                    ]);
                }

                return response()->json(['found' => true, 'product' => $formatted]);
            }

            $unavailable = $baseCatalogQuery()
                ->where(fn ($query) => $matchExactCode($query, $exactCode))
                ->get();
            $outOfStockMatch = $unavailable->first(fn (Product $item): bool => trim((string) $item->barcode) === $exactCode)
                ?? $unavailable->first(fn (Product $item): bool => strcasecmp(trim((string) $item->sku), $exactCode) === 0);

            if ($outOfStockMatch) {
                return response()->json([
                    'found' => false,
                    'reason' => 'out_of_stock',
                    'product_name' => $outOfStockMatch->name,
                ]);
            }

            return response()->json(['found' => false, 'reason' => 'not_found']);
        }

        return response()->json([
            'found' => $products->isNotEmpty(),
            'products' => $products->map($format),
        ]);
    }
}
