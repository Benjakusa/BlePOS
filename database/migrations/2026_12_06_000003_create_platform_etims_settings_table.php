<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_etims_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('digitax_base_url', 500)->nullable();
            $table->string('digitax_test_base_url', 500)->nullable();
            $table->string('digitax_live_base_url', 500)->nullable();
            $table->string('receipt_url', 500)->nullable();
            $table->string('kra_guidance_url', 500)->nullable();
            $table->string('kra_integrator_list_url', 500)->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('platform_users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_etims_settings');
    }
};
