<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->string('pricing_model', 20)->default('recurring')->after('currency');
            $table->decimal('one_time_per_shop', 15, 2)->default(0)->after('annual_price');
            $table->decimal('one_time_per_user', 15, 2)->default(0)->after('one_time_per_shop');
            $table->decimal('hosting_per_shop_monthly', 15, 2)->default(0)->after('one_time_per_user');
            $table->decimal('maintenance_per_user_monthly', 15, 2)->default(0)->after('hosting_per_shop_monthly');
        });

        Schema::table('platform_invoices', function (Blueprint $table): void {
            $table->string('billing_category', 32)->nullable()->after('subscription_id');
            $table->unique(['subscription_id', 'billing_category', 'period_start'], 'platform_invoice_billing_period_unique');
        });
    }

    public function down(): void
    {
        Schema::table('platform_invoices', function (Blueprint $table): void {
            $table->dropUnique('platform_invoice_billing_period_unique');
            $table->dropColumn('billing_category');
        });

        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn([
                'pricing_model',
                'one_time_per_shop',
                'one_time_per_user',
                'hosting_per_shop_monthly',
                'maintenance_per_user_monthly',
            ]);
        });
    }
};
