<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Product extends Model
{
    use BelongsToTenant, HasFactory;

    protected $guarded = ['id'];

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
            'track_stock' => 'boolean',
            'is_reusable' => 'boolean',
            'is_active' => 'boolean',
            'expiry_date' => 'date',
            'metadata' => 'array',
        ];
    }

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
        return $this->image_path ? asset('storage/'.$this->image_path) : null;
    }
}
