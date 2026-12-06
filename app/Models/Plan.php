<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'annual_price' => 'decimal:2',
            'one_time_per_shop' => 'decimal:2',
            'one_time_per_user' => 'decimal:2',
            'hosting_per_shop_monthly' => 'decimal:2',
            'maintenance_per_user_monthly' => 'decimal:2',
            'one_time_package_price' => 'decimal:2',
            'annual_support_price' => 'decimal:2',
            'is_active' => 'boolean',
            'features' => 'array',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** @return list<string> */
    public function featureLabels(): array
    {
        $labels = [
            'pos' => 'Point of sale',
            'inventory' => 'Inventory management',
            'accounting' => 'Accounting',
            'reports' => 'Reports and analytics',
            'multi-branch' => 'Multi-branch management',
            'staff-management' => 'Staff management',
            'pharmacy' => 'Pharmacy workflows',
            'agrovet' => 'Agrovet workflows',
            'printing' => 'Receipt and document printing',
            'quotes' => 'Quotes and estimates',
            'delivery' => 'Delivery management',
        ];

        return collect($this->features ?? [])
            ->filter(fn ($feature) => is_string($feature) && trim($feature) !== '')
            ->map(fn (string $feature): string => $labels[strtolower(trim($feature))] ?? ucwords(str_replace(['-', '_'], ' ', trim($feature))))
            ->values()
            ->all();
    }
}
