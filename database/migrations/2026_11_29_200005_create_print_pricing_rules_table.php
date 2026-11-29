<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_pricing_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('item_type', 32);
            $table->string('pricing_model', 24); // per_sqm, per_unit, tiered
            $table->bigInteger('base_rate'); // integer minor units (KES * 100)
            $table->bigInteger('min_charge')->default(0); // integer minor units
            $table->json('spec_modifiers')->nullable(); // basis points: e.g. {"material":{"vinyl":10000,"mesh":14000}} (10000 = 1.00x)
            $table->json('finishing_rates')->nullable(); // minor units: e.g. {"eyelets":5000,"hem_per_m":10000}
            $table->json('tier_breaks')->nullable(); // [{"min_qty":100,"rate":4000}]
            $table->unsignedInteger('rush_multiplier')->default(12500); // basis points: 12500 = 1.25x
            $table->unsignedInteger('rush_threshold_hours')->default(48);
            $table->boolean('active')->default(true);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'item_type', 'effective_from']);
            $table->index(['tenant_id', 'item_type', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_pricing_rules');
    }
};
