<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_design_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('item_type', 32);
            $table->bigInteger('rate')->default(0); // integer minor units (KES * 100)
            $table->boolean('active')->default(true);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'item_type', 'effective_from']);
            $table->index(['tenant_id', 'item_type', 'active']);
        });

        DB::table('print_pricing_rules')
            ->where('design_fee', '>', 0)
            ->orderBy('id')
            ->get(['tenant_id', 'item_type', 'design_fee', 'active', 'effective_from', 'effective_to', 'created_at', 'updated_at'])
            ->each(function (object $rule): void {
                DB::table('print_design_rates')->insertOrIgnore([
                    'tenant_id' => $rule->tenant_id,
                    'item_type' => $rule->item_type,
                    'rate' => $rule->design_fee,
                    'active' => $rule->active,
                    'effective_from' => $rule->effective_from,
                    'effective_to' => $rule->effective_to,
                    'created_at' => $rule->created_at,
                    'updated_at' => $rule->updated_at,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_design_rates');
    }
};
