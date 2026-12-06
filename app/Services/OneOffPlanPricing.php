<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;

class OneOffPlanPricing
{
    /** @return array{branches: int, users: int} */
    public function tenantCounts(Tenant $tenant): array
    {
        return [
            'branches' => Shop::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->count(),
            'users' => User::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->count(),
        ];
    }

    /** @param array{branches: int, users: int} $counts
     *  @return array<int, array{description: string, quantity: int, unit_price: string}>
     */
    public function licenseItems(Plan $plan, array $counts): array
    {
        if (bccomp((string) $plan->one_time_package_price, '0.00', 2) > 0) {
            return [[
                'description' => "{$plan->name} perpetual package license",
                'quantity' => 1,
                'unit_price' => (string) $plan->one_time_package_price,
            ]];
        }

        $items = [];
        if ($counts['branches'] > 0 && bccomp((string) $plan->one_time_per_shop, '0.00', 2) > 0) {
            $items[] = [
                'description' => "Perpetual software license — {$counts['branches']} branches",
                'quantity' => $counts['branches'],
                'unit_price' => (string) $plan->one_time_per_shop,
            ];
        }
        if ($counts['users'] > 0 && bccomp((string) $plan->one_time_per_user, '0.00', 2) > 0) {
            $items[] = [
                'description' => "Perpetual user access license — {$counts['users']} users",
                'quantity' => $counts['users'],
                'unit_price' => (string) $plan->one_time_per_user,
            ];
        }

        return $items;
    }

    /** @param array{branches: int, users: int} $counts
     *  @return array<int, array{description: string, quantity: int, unit_price: string}>
     */
    public function serviceItems(Plan $plan, array $counts): array
    {
        if (bccomp((string) $plan->annual_support_price, '0.00', 2) > 0) {
            return [[
                'description' => "Annual hosting and maintenance support — {$plan->name}",
                'quantity' => 1,
                'unit_price' => (string) $plan->annual_support_price,
            ]];
        }

        $items = [];
        if ($counts['branches'] > 0 && bccomp((string) $plan->hosting_per_shop_monthly, '0.00', 2) > 0) {
            $items[] = [
                'description' => "Annual hosting — {$counts['branches']} branches",
                'quantity' => $counts['branches'],
                'unit_price' => bcmul((string) $plan->hosting_per_shop_monthly, '12', 2),
            ];
        }
        if ($counts['users'] > 0 && bccomp((string) $plan->maintenance_per_user_monthly, '0.00', 2) > 0) {
            $items[] = [
                'description' => "Annual maintenance — {$counts['users']} users",
                'quantity' => $counts['users'],
                'unit_price' => bcmul((string) $plan->maintenance_per_user_monthly, '12', 2),
            ];
        }

        return $items;
    }

    /** @param array<int, array{description: string, quantity: int, unit_price: string}> $items */
    public function total(array $items): string
    {
        $total = '0.00';
        foreach ($items as $item) {
            $total = bcadd($total, bcmul((string) $item['quantity'], $item['unit_price'], 2), 2);
        }

        return $total;
    }
}
