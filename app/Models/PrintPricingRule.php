<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PrintPricingRule extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'item_type',
        'item_name',
        'pricing_model',
        'base_rate',
        'min_charge',
        'design_fee',
        'spec_modifiers',
        'finishing_rates',
        'tier_breaks',
        'rush_multiplier',
        'rush_threshold_hours',
        'active',
        'effective_from',
        'effective_to',
    ];

    protected function casts(): array
    {
        return [
            'base_rate' => 'integer',
            'min_charge' => 'integer',
            'design_fee' => 'integer',
            'spec_modifiers' => 'array',
            'finishing_rates' => 'array',
            'tier_breaks' => 'array',
            'rush_multiplier' => 'integer',
            'rush_threshold_hours' => 'integer',
            'active' => 'boolean',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }
}
