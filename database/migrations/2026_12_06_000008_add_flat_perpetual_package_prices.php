<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->decimal('one_time_package_price', 15, 2)->default(0)->after('maintenance_per_user_monthly');
            $table->decimal('annual_support_price', 15, 2)->default(0)->after('one_time_package_price');
        });

        $prices = [
            'starter-perpetual' => ['license' => 25000, 'support' => 3000],
            'growth-perpetual' => ['license' => 100000, 'support' => 10000],
            'enterprise-perpetual' => ['license' => 200000, 'support' => 50000],
        ];

        foreach ($prices as $code => $price) {
            DB::table('plans')->where('code', $code)->update([
                'one_time_package_price' => $price['license'],
                'annual_support_price' => $price['support'],
                'one_time_per_shop' => 0,
                'one_time_per_user' => 0,
                'hosting_per_shop_monthly' => 0,
                'maintenance_per_user_monthly' => 0,
                'is_active' => true,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn(['one_time_package_price', 'annual_support_price']);
        });
    }
};
