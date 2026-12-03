<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('garage_parts', function (Blueprint $table): void {
            $table->renameColumn('quantity_on_hand', 'legacy_quantity_on_hand');
        });
        Schema::table('print_materials', function (Blueprint $table): void {
            $table->renameColumn('quantity_on_hand', 'legacy_quantity_on_hand');
        });
    }

    public function down(): void
    {
        Schema::table('garage_parts', function (Blueprint $table): void {
            $table->renameColumn('legacy_quantity_on_hand', 'quantity_on_hand');
        });
        Schema::table('print_materials', function (Blueprint $table): void {
            $table->renameColumn('legacy_quantity_on_hand', 'quantity_on_hand');
        });
    }
};
