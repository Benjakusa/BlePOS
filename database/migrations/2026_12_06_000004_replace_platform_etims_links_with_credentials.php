<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_etims_settings', function (Blueprint $table): void {
            $table->string('kra_pin', 12)->nullable();
            $table->boolean('etims_enabled')->default(false);
            $table->string('mode', 20)->default('sandbox');
            $table->string('branch_id', 10)->nullable();
            $table->string('digitax_business_id', 50)->nullable();
            $table->text('api_key')->nullable();
            $table->timestamp('verified_at')->nullable();
        });

        Schema::table('platform_etims_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'digitax_base_url',
                'digitax_test_base_url',
                'digitax_live_base_url',
                'receipt_url',
                'kra_guidance_url',
                'kra_integrator_list_url',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('platform_etims_settings', function (Blueprint $table): void {
            $table->string('digitax_base_url', 500)->nullable();
            $table->string('digitax_test_base_url', 500)->nullable();
            $table->string('digitax_live_base_url', 500)->nullable();
            $table->string('receipt_url', 500)->nullable();
            $table->string('kra_guidance_url', 500)->nullable();
            $table->string('kra_integrator_list_url', 500)->nullable();
            $table->dropColumn(['kra_pin', 'etims_enabled', 'mode', 'branch_id', 'digitax_business_id', 'api_key', 'verified_at']);
        });
    }
};
