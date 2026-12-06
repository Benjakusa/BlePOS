<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('plans')->where('code', 'perpetual-access')->exists()) {
            return;
        }

        DB::table('plans')->insert([
            'code' => 'perpetual-access',
            'name' => 'Perpetual Access',
            'description' => 'One-time software license based on branch and user counts, with monthly hosting and maintenance charges. Configure pricing before activation.',
            'currency' => 'KES',
            'monthly_price' => 0,
            'annual_price' => 0,
            'trial_days' => 0,
            'pricing_model' => 'one_off',
            'one_time_per_shop' => 0,
            'one_time_per_user' => 0,
            'hosting_per_shop_monthly' => 0,
            'maintenance_per_user_monthly' => 0,
            'max_shops' => 4294967295,
            'max_users' => 4294967295,
            'max_registers' => 4294967295,
            'max_warehouses' => 4294967295,
            'is_active' => false,
            'features' => json_encode(['pos', 'inventory', 'accounting', 'reports', 'multi-branch', 'staff-management']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $planId = DB::table('plans')->where('code', 'perpetual-access')->value('id');
        if (! $planId || DB::table('subscriptions')->where('plan_id', $planId)->exists()) {
            return;
        }

        DB::table('plans')->where('id', $planId)->delete();
    }
};
