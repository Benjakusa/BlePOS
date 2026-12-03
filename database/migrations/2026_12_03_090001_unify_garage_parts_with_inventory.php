<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('garage_parts', function (Blueprint $table): void {
            $table->foreignId('inventory_product_id')->nullable()->after('shop_id')->constrained('products')->nullOnDelete();
            $table->unique(['shop_id', 'inventory_product_id'], 'garage_part_inventory_shop_unique');
        });

        $parts = DB::table('garage_parts')->orderBy('id')->get();
        foreach ($parts as $part) {
            $existingProduct = null;
            if ($part->sku) {
                $existingProduct = DB::table('products')
                    ->where('tenant_id', $part->tenant_id)
                    ->where('sku', $part->sku)
                    ->first();
            }
            $existingProduct ??= DB::table('products')
                ->where('tenant_id', $part->tenant_id)
                ->where('name', $part->name)
                ->first();

            $now = now();
            $productId = $existingProduct?->id;
            if (! $productId) {
                $productId = DB::table('products')->insertGetId([
                    'tenant_id' => $part->tenant_id,
                    'name' => $part->name,
                    'sku' => $part->sku ?: 'GAR-'.$part->tenant_id.'-'.$part->id,
                    'unit_of_measure' => 'piece',
                    'cost_price' => $part->cost_price,
                    'selling_price' => $part->selling_price,
                    'tax_rate' => 0,
                    'tax_type' => 'inclusive',
                    'track_stock' => true,
                    'reorder_level' => (int) ceil((float) $part->reorder_level),
                    'is_active' => (float) $part->selling_price > 0,
                    'metadata' => json_encode(['source' => 'garage_consolidation']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('products')->where('id', $productId)->update([
                    'track_stock' => true,
                    'reorder_level' => (int) ceil((float) $part->reorder_level),
                    'updated_at' => $now,
                ]);
            }

            DB::table('garage_parts')->where('id', $part->id)->update([
                'inventory_product_id' => $productId,
                'updated_at' => $now,
            ]);

            $stockExists = DB::table('inventory_stocks')
                ->where('tenant_id', $part->tenant_id)
                ->where('shop_id', $part->shop_id)
                ->where('product_id', $productId)
                ->exists();
            if ($stockExists || abs((float) $part->quantity_on_hand) < 0.00005) {
                continue;
            }

            DB::table('inventory_stocks')->insert([
                'tenant_id' => $part->tenant_id,
                'shop_id' => $part->shop_id,
                'product_id' => $productId,
                'quantity' => $part->quantity_on_hand,
                'reserved_quantity' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('stock_movements')->insert([
                'tenant_id' => $part->tenant_id,
                'shop_id' => $part->shop_id,
                'product_id' => $productId,
                'user_id' => null,
                'type' => 'adjustment',
                'quantity' => $part->quantity_on_hand,
                'balance_before' => 0,
                'balance_after' => $part->quantity_on_hand,
                'unit_cost' => $part->cost_price,
                'reference_type' => 'GarageStockConsolidation',
                'reference_id' => (string) $part->id,
                'reason' => 'Opening balance transferred from garage parts stock.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $genericProducts = DB::table('products')
            ->join('tenants', 'tenants.id', '=', 'products.tenant_id')
            ->whereIn('tenants.industry', ['auto-garage', 'garage'])
            ->select('products.*')
            ->orderBy('products.id')
            ->get();
        foreach ($genericProducts as $product) {
            $shops = DB::table('shops')->where('tenant_id', $product->tenant_id)->get();
            foreach ($shops as $shop) {
                $linked = DB::table('garage_parts')
                    ->where('shop_id', $shop->id)
                    ->where('inventory_product_id', $product->id)
                    ->exists();
                if ($linked) {
                    continue;
                }

                DB::table('garage_parts')->insert([
                    'tenant_id' => $product->tenant_id,
                    'shop_id' => $shop->id,
                    'inventory_product_id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'quantity_on_hand' => 0,
                    'reorder_level' => $product->reorder_level,
                    'cost_price' => $product->cost_price,
                    'selling_price' => $product->selling_price,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('garage_parts', function (Blueprint $table): void {
            $table->dropUnique('garage_part_inventory_shop_unique');
            $table->dropForeign(['inventory_product_id']);
            $table->dropColumn('inventory_product_id');
        });
    }
};
