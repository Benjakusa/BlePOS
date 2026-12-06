<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $tiers = [
            'starter' => ['name' => 'Starter Plan', 'shops' => 1, 'users' => 5, 'registers' => 2, 'warehouses' => 1],
            'growth' => ['name' => 'Growth Plan', 'shops' => 5, 'users' => 25, 'registers' => 10, 'warehouses' => 3],
            'enterprise' => ['name' => 'Enterprise Plan', 'shops' => 20, 'users' => 100, 'registers' => 40, 'warehouses' => 10],
        ];

        foreach ($tiers as $code => $fallback) {
            $base = DB::table('plans')->where('code', $code)->first();
            $perpetualCode = $code.'-perpetual';

            if (DB::table('plans')->where('code', $perpetualCode)->exists()) {
                continue;
            }

            $baseFeatures = $base?->features;
            $features = $baseFeatures
                ? (is_array($baseFeatures) ? $baseFeatures : json_decode($baseFeatures, true))
                : ['pos', 'inventory', 'accounting', 'reports', 'multi-branch', 'staff-management'];

            DB::table('plans')->insert([
                'code' => $perpetualCode,
                'name' => ($base->name ?? $fallback['name']).' — Perpetual Access',
                'description' => ($base->description ?? $fallback['name'].' for growing businesses.').' Permanent software access, with hosting and maintenance invoiced monthly.',
                'currency' => $base->currency ?? 'KES',
                'monthly_price' => 0,
                'annual_price' => 0,
                'trial_days' => 0,
                'pricing_model' => 'one_off',
                'one_time_per_shop' => 0,
                'one_time_per_user' => 0,
                'hosting_per_shop_monthly' => 0,
                'maintenance_per_user_monthly' => 0,
                'max_shops' => $base->max_shops ?? $fallback['shops'],
                'max_users' => $base->max_users ?? $fallback['users'],
                'max_registers' => $base->max_registers ?? $fallback['registers'],
                'max_warehouses' => $base->max_warehouses ?? $fallback['warehouses'],
                'is_active' => false,
                'features' => json_encode($features),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Retire the original generic template now that each package has its own
        // perpetual option. Preserve it only if it is already referenced.
        $legacy = DB::table('plans')->where('code', 'perpetual-access')->first();
        if ($legacy) {
            if (DB::table('subscriptions')->where('plan_id', $legacy->id)->exists()) {
                DB::table('plans')->where('id', $legacy->id)->update([
                    'name' => 'Legacy Perpetual Access Template',
                    'is_active' => false,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('plans')->where('id', $legacy->id)->delete();
            }
        }
    }

    public function down(): void
    {
        // Keep configured plan records and any tenant subscriptions intact.
    }
};
