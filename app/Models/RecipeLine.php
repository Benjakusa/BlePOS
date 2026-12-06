<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecipeLine extends Model
{
    use BelongsToTenant, HasFactory;

    protected $guarded = ['id'];

    protected $attributes = [
        'wastage_percent' => '0.00',
        'is_optional' => false,
        'sort_order' => 0,
    ];

    protected static function booted(): void
    {
        $assertMutable = static function (RecipeLine $line): void {
            $version = RecipeVersion::withoutGlobalScopes()->find($line->recipe_version_id);
            if ($version && $version->activated_at !== null) {
                throw new \DomainException('Cannot modify lines on an activated recipe version. Create a new recipe version instead.');
            }
        };

        static::creating($assertMutable);
        static::updating($assertMutable);
        static::deleting($assertMutable);
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'wastage_percent' => 'decimal:2',
            'is_optional' => 'boolean',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'recipe_version_id');
    }

    public function componentProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'component_product_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
