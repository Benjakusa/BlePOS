<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_jobs', function (Blueprint $table): void {
            $table->string('payment_plan', 16)->default('deposit')->after('deposit_required');
            $table->json('production_stages')->nullable()->after('production_started_at');
            $table->string('current_production_stage', 32)->nullable()->after('production_stages');
        });
    }

    public function down(): void
    {
        Schema::table('print_jobs', function (Blueprint $table): void {
            $table->dropColumn(['payment_plan', 'production_stages', 'current_production_stage']);
        });
    }
};
