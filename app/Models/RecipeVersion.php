<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RecipeVersion extends Model
{
    use BelongsToTenant, HasFactory;

    protected $guarded = ['id'];

    protected $attributes = [
        'status' => 'draft',
    ];

    protected static function booted(): void
    {
        static::updating(function (RecipeVersion $version): void {
            if ($version->getOriginal('activated_at') !== null) {
                $dirty = array_keys($version->getDirty());
                $allowedAfterActivation = ['status', 'effective_to', 'updated_at'];
                $forbidden = array_diff($dirty, $allowedAfterActivation);
                if ($forbidden !== []) {
                    throw new \DomainException('Activated recipe versions are immutable. Create a new recipe version instead.');
                }
            }
        });

        static::deleting(function (RecipeVersion $version): void {
            if ($version->getOriginal('activated_at') !== null) {
                throw new \DomainException('Activated recipe versions cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'output_quantity' => 'decimal:4',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Recipe, $this> */
    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    /** @return BelongsTo<Unit, $this> */
    public function outputUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'output_unit_id');
    }

    /** @return HasMany<RecipeLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(RecipeLine::class)->orderBy('sort_order')->orderBy('id');
    }

    public function isImmutable(): bool
    {
        return $this->activated_at !== null;
    }
}
