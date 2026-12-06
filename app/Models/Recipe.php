<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Recipe extends Model
{
    use BelongsToTenant, HasFactory;

    protected $guarded = ['id'];

    protected $attributes = [
        'recipe_type' => 'recipe',
        'status' => 'draft',
        'is_default' => false,
    ];

    protected function casts(): array
    {
        return [
            'output_quantity' => 'decimal:4',
            'is_default' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function outputUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'output_unit_id');
    }

    public function activeVersion(): BelongsTo
    {
        return $this->belongsTo(RecipeVersion::class, 'active_version_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(RecipeVersion::class)->orderByDesc('version_number');
    }
}
