<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_materials', function (Blueprint $table): void {
            $table->foreignId('inventory_product_id')->nullable()->after('shop_id')->constrained('products')->nullOnDelete();
            $table->unique(['shop_id', 'inventory_product_id'], 'print_material_inventory_shop_unique');
        });

        $materials = DB::table('print_materials')->orderBy('id')->get();
        foreach ($materials as $material) {
            $product = DB::table('products')
                ->where('tenant_id', $material->tenant_id)
                ->where('name', $material->name)
                ->first();
            $now = now();

            if ($product) {
                $productId = $product->id;
                DB::table('products')->where('id', $productId)->update([
                    'track_stock' => true,
                    'unit_of_measure' => $material->unit,
                    'reorder_level' => (int) ceil((float) $material->reorder_level),
                    'cost_price' => (float) $product->cost_price > 0 ? $product->cost_price : $material->cost_per_unit,
                    'updated_at' => $now,
                ]);
            } else {
                $sku = 'PRT-'.$material->tenant_id.'-'.$material->id;
                $productId = DB::table('products')->insertGetId([
                    'tenant_id' => $material->tenant_id,
                    'name' => $material->name,
                    'sku' => $sku,
                    'unit_of_measure' => $material->unit,
                    'cost_price' => $material->cost_per_unit,
                    'selling_price' => 0,
                    'tax_rate' => 0,
                    'tax_type' => 'inclusive',
                    'track_stock' => true,
                    'reorder_level' => (int) ceil((float) $material->reorder_level),
                    'is_active' => false,
                    'metadata' => json_encode(['source' => 'printing_material_consolidation']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            DB::table('print_materials')->where('id', $material->id)->update([
                'inventory_product_id' => $productId,
                'updated_at' => $now,
            ]);

            $stockExists = DB::table('inventory_stocks')
                ->where('tenant_id', $material->tenant_id)
                ->where('shop_id', $material->shop_id)
                ->where('product_id', $productId)
                ->exists();
            if ($stockExists || abs((float) $material->quantity_on_hand) < 0.00005) {
                continue;
            }

            DB::table('inventory_stocks')->insert([
                'tenant_id' => $material->tenant_id,
                'shop_id' => $material->shop_id,
                'product_id' => $productId,
                'quantity' => $material->quantity_on_hand,
                'reserved_quantity' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('stock_movements')->insert([
                'tenant_id' => $material->tenant_id,
                'shop_id' => $material->shop_id,
                'product_id' => $productId,
                'user_id' => null,
                'type' => 'adjustment',
                'quantity' => $material->quantity_on_hand,
                'balance_before' => 0,
                'balance_after' => $material->quantity_on_hand,
                'unit_cost' => $material->cost_per_unit,
                'reference_type' => 'PrintMaterialStockConsolidation',
                'reference_id' => (string) $material->id,
                'reason' => 'Opening balance transferred from legacy print material stock.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('print_materials', function (Blueprint $table): void {
            $table->dropUnique('print_material_inventory_shop_unique');
            $table->dropForeign(['inventory_product_id']);
            $table->dropColumn('inventory_product_id');
        });
    }
};
