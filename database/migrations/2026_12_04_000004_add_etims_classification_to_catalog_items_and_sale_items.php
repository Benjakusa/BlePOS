<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('catalog_items', 'etims_tax_type_code')) {
                $table->string('etims_tax_type_code', 1)->nullable();
            }
            if (! Schema::hasColumn('catalog_items', 'etims_item_class_code')) {
                $table->string('etims_item_class_code', 20)->default('99010000');
            }
            if (! Schema::hasColumn('catalog_items', 'etims_item_type_code')) {
                $table->string('etims_item_type_code', 1)->default('2');
            }
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('sale_items', 'etims_tax_type_code')) {
                $table->string('etims_tax_type_code', 1)->nullable();
            }
            if (! Schema::hasColumn('sale_items', 'etims_item_class_code')) {
                $table->string('etims_item_class_code', 20)->nullable();
            }
            if (! Schema::hasColumn('sale_items', 'etims_item_type_code')) {
                $table->string('etims_item_type_code', 1)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table): void {
            $columns = array_values(array_filter(['etims_tax_type_code', 'etims_item_class_code', 'etims_item_type_code'], fn (string $column): bool => Schema::hasColumn('sale_items', $column)));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
        Schema::table('catalog_items', function (Blueprint $table): void {
            $columns = array_values(array_filter(['etims_tax_type_code', 'etims_item_class_code', 'etims_item_type_code'], fn (string $column): bool => Schema::hasColumn('catalog_items', $column)));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
