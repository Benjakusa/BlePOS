<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_design_rates', function (Blueprint $table): void {
            $table->dropColumn('item_name');
        });

        Schema::table('print_pricing_rules', function (Blueprint $table): void {
            $table->dropColumn('item_name');
        });
    }

    public function down(): void
    {
        Schema::table('print_pricing_rules', function (Blueprint $table): void {
            $table->string('item_name', 120)->nullable();
        });

        Schema::table('print_design_rates', function (Blueprint $table): void {
            $table->string('item_name', 120)->nullable();
        });
    }
};
