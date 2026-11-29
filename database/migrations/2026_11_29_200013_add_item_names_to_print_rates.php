<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_pricing_rules', function (Blueprint $table): void {
            $table->string('item_name', 120)->nullable();
        });

        Schema::table('print_design_rates', function (Blueprint $table): void {
            $table->string('item_name', 120)->nullable();
        });

        DB::table('print_pricing_rules')->orderBy('id')->get(['id', 'item_type'])->each(function (object $rule): void {
            DB::table('print_pricing_rules')->where('id', $rule->id)->update([
                'item_name' => ucwords(str_replace('_', ' ', $rule->item_type)),
            ]);
        });

        DB::table('print_design_rates')->orderBy('id')->get(['id', 'item_type'])->each(function (object $rate): void {
            DB::table('print_design_rates')->where('id', $rate->id)->update([
                'item_name' => ucwords(str_replace('_', ' ', $rate->item_type)).' Design',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('print_design_rates', function (Blueprint $table): void {
            $table->dropColumn('item_name');
        });

        Schema::table('print_pricing_rules', function (Blueprint $table): void {
            $table->dropColumn('item_name');
        });
    }
};
