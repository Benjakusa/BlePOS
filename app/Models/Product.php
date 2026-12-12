<?php

namespace App\Models;

use App\Enums\ConsumptionPolicy;
use App\Enums\ProductItemType;
use App\Models\Concerns\BelongsToTenant;
use App\Services\UnitConverter;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class Product extends Model
{
    use BelongsToTenant, HasFactory;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::creating(function (Product $product): void {
            $attrs = $product->getAttributes();
            $trackStock = array_key_exists('track_stock', $attrs) ? (bool) $attrs['track_stock'] : true;
            $uom = strtolower(trim((string) ($attrs['unit_of_measure'] ?? 'piece')));

            if (! array_key_exists('consumption_policy', $attrs) || $attrs['consumption_policy'] === null) {
                $product->consumption_policy = $trackStock
                    ? ConsumptionPolicy::OWN_STOCK->value
                    : ConsumptionPolicy::NONE->value;
            }

            if (! array_key_exists('item_type', $attrs) || $attrs['item_type'] === null) {
                if ($trackStock) {
                    $product->item_type = ProductItemType::STOCK_ITEM->value;
                } else {
                    $product->item_type = $uom === 'service'
                        ? ProductItemType::SERVICE->value
                        : ProductItemType::NON_STOCK->value;
                }
            }

            if ((! array_key_exists('base_unit_id', $attrs) || $attrs['base_unit_id'] === null) && $uom !== '' && $uom !== 'service') {
                $unit = app(UnitConverter::class)->resolveUnitByNameOrCode(
                    $attrs['unit_of_measure'] ?? null,
                    isset($attrs['tenant_id']) ? (int) $attrs['tenant_id'] : null
                );
                if ($unit) {
                    $product->base_unit_id = $unit->id;
                }
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'selling_price' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'reorder_level' => 'decimal:4',
            'track_stock' => 'boolean',
            'is_reusable' => 'boolean',
            'is_active' => 'boolean',
            'expiry_date' => 'date',
            'metadata' => 'array',
        ];
    }

    public function itemTypeEnum(): ProductItemType
    {
        return ProductItemType::tryFrom((string) $this->item_type) ?? ProductItemType::STOCK_ITEM;
    }

    public function consumptionPolicyEnum(): ConsumptionPolicy
    {
        return ConsumptionPolicy::tryFrom((string) $this->consumption_policy)
            ?? ($this->track_stock ? ConsumptionPolicy::OWN_STOCK : ConsumptionPolicy::NONE);
    }

    /** @return BelongsTo<Unit, $this> */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    /** @return BelongsTo<Recipe, $this> */
    public function defaultRecipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class, 'default_recipe_id');
    }

    /** @return HasMany<Recipe, $this> */
    public function recipes(): HasMany
    {
        return $this->hasMany(Recipe::class);
    }

    /** @return HasOne<CatalogItem, $this> */
    public function catalogItem(): HasOne
    {
        return $this->hasOne(CatalogItem::class);
    }

    public function agrovetProducts(): HasMany
    {
        return $this->hasMany(AgrovetProduct::class, 'inventory_product_id');
    }

    public function garageParts(): HasMany
    {
        return $this->hasMany(GaragePart::class, 'inventory_product_id');
    }

    public function printMaterials(): HasMany
    {
        return $this->hasMany(PrintMaterial::class, 'inventory_product_id');
    }

    public function isInCatalog(): bool
    {
        return $this->catalogItem()->where('is_active', true)->exists();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(InventoryStock::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function getStockInShop(Shop|int $shop): float
    {
        $shopId = $shop instanceof Shop ? $shop->id : $shop;
        $stock = $this->stocks()->withoutGlobalScopes()->where('tenant_id', $this->tenant_id)->where('shop_id', $shopId)->first();

        return (float) ($stock?->quantity ?? 0);
    }

    public function imageUrl(): ?string
    {
        if (! $this->image_path) {
            return null;
        }

        $url = Storage::url($this->image_path);
        
        // Force HTTPS to prevent browser mixed-content blocking
        return str_replace('http://', 'https://', $url);
    }
}
