<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class CatalogItem extends Model
{
    use BelongsToTenant, HasFactory;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(function (CatalogItem $item): void {
            $product = Product::withoutGlobalScopes()->find($item->product_id);
            if (! $product || (int) $product->tenant_id !== (int) $item->tenant_id) {
                throw ValidationException::withMessages(['product_id' => 'Catalogue products must belong to the same business as this Catalogue item.']);
            }
            if ($item->category_id) {
                $category = Category::withoutGlobalScopes()->find($item->category_id);
                if (! $category || (int) $category->tenant_id !== (int) $item->tenant_id) {
                    throw ValidationException::withMessages(['category_id' => 'Catalogue categories must belong to the same business.']);
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'selling_price' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'is_active' => 'boolean',
            'sales_settings' => 'array',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
