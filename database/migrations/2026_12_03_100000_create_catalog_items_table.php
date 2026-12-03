<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->decimal('selling_price', 15, 2)->default(0.00);
            $table->decimal('tax_rate', 5, 2)->default(16.00);
            $table->string('tax_type', 20)->default('inclusive');
            $table->boolean('is_active')->default(true);
            $table->json('sales_settings')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'product_id']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'supplier_name')) {
                $table->string('supplier_name')->nullable()->after('unit_of_measure');
            }
            if (! Schema::hasColumn('products', 'batch_number')) {
                $table->string('batch_number', 100)->nullable()->after('supplier_name');
            }
            if (! Schema::hasColumn('products', 'expiry_date')) {
                $table->date('expiry_date')->nullable()->after('batch_number');
            }
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            if (! Schema::hasColumn('stock_movements', 'supplier_name')) {
                $table->string('supplier_name')->nullable()->after('unit_cost');
            }
            if (! Schema::hasColumn('stock_movements', 'batch_number')) {
                $table->string('batch_number', 100)->nullable()->after('supplier_name');
            }
            if (! Schema::hasColumn('stock_movements', 'expiry_date')) {
                $table->date('expiry_date')->nullable()->after('batch_number');
            }
        });

        // Backfill pre-existing products so live environments retain Catalogue visibility.
        $now = now();
        $products = DB::table('products')->get();
        foreach ($products as $product) {
            DB::table('catalog_items')->updateOrInsert(
                [
                    'tenant_id' => $product->tenant_id,
                    'product_id' => $product->id,
                ],
                [
                    'category_id' => $product->category_id,
                    'selling_price' => $product->selling_price,
                    'tax_rate' => $product->tax_rate ?? 16.00,
                    'tax_type' => $product->tax_type ?? 'inclusive',
                    'is_active' => (bool) $product->is_active,
                    'created_at' => $product->created_at ?? $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('stock_movements', 'supplier_name') ? 'supplier_name' : null,
                Schema::hasColumn('stock_movements', 'batch_number') ? 'batch_number' : null,
                Schema::hasColumn('stock_movements', 'expiry_date') ? 'expiry_date' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        Schema::table('products', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('products', 'supplier_name') ? 'supplier_name' : null,
                Schema::hasColumn('products', 'batch_number') ? 'batch_number' : null,
                Schema::hasColumn('products', 'expiry_date') ? 'expiry_date' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        Schema::dropIfExists('catalog_items');
    }
};
