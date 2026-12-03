<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agrovet_products', function (Blueprint $table): void {
            $table->foreignId('inventory_product_id')->nullable()->after('shop_id')->constrained('products')->nullOnDelete();
            $table->unique(['shop_id', 'inventory_product_id'], 'agrovet_product_inventory_shop_unique');
        });

        Schema::table('agrovet_sales', function (Blueprint $table): void {
            $table->foreignId('product_id')->nullable()->after('customer_id')->constrained('agrovet_products')->nullOnDelete();
            $table->decimal('quantity', 12, 3)->nullable()->after('total_amount');
        });

        $agrovetProducts = DB::table('agrovet_products')->orderBy('id')->get();
        foreach ($agrovetProducts as $agrovetProduct) {
            $existingProduct = DB::table('products')
                ->where('tenant_id', $agrovetProduct->tenant_id)
                ->where('name', $agrovetProduct->name)
                ->first();

            $latestPurchase = DB::table('agrovet_purchases')
                ->where('product_id', $agrovetProduct->id)
                ->orderByDesc('purchased_at')
                ->first();
            $latestSaleMovement = DB::table('agrovet_stock_movements')
                ->where('product_id', $agrovetProduct->id)
                ->where('movement_type', 'sale')
                ->orderByDesc('moved_at')
                ->first();
            $sellingPrice = (float) ($latestSaleMovement->unit_price ?? 0);
            $now = now();

            $productId = $existingProduct?->id;
            if (! $productId) {
                $productId = DB::table('products')->insertGetId([
                    'tenant_id' => $agrovetProduct->tenant_id,
                    'name' => $agrovetProduct->name,
                    'sku' => 'AGV-'.$agrovetProduct->tenant_id.'-'.$agrovetProduct->id,
                    'unit_of_measure' => $agrovetProduct->unit_base,
                    'cost_price' => (float) ($latestPurchase->unit_cost ?? 0),
                    'selling_price' => $sellingPrice,
                    'tax_rate' => 0,
                    'tax_type' => 'inclusive',
                    'track_stock' => true,
                    'reorder_level' => (int) ceil((float) $agrovetProduct->reorder_level),
                    'is_active' => (bool) $agrovetProduct->is_active && $sellingPrice > 0,
                    'metadata' => json_encode(['source' => 'agrovet_consolidation']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('products')->where('id', $productId)->update([
                    'unit_of_measure' => $agrovetProduct->unit_base,
                    'cost_price' => (float) ($latestPurchase->unit_cost ?? $existingProduct->cost_price),
                    'selling_price' => $sellingPrice > 0 ? $sellingPrice : $existingProduct->selling_price,
                    'track_stock' => true,
                    'reorder_level' => (int) ceil((float) $agrovetProduct->reorder_level),
                    'is_active' => (bool) $existingProduct->is_active
                        && ((float) $existingProduct->selling_price > 0 || $sellingPrice > 0),
                    'updated_at' => $now,
                ]);
            }

            DB::table('agrovet_products')->where('id', $agrovetProduct->id)->update([
                'inventory_product_id' => $productId,
                'updated_at' => $now,
            ]);

            $stockExists = DB::table('inventory_stocks')
                ->where('tenant_id', $agrovetProduct->tenant_id)
                ->where('shop_id', $agrovetProduct->shop_id)
                ->where('product_id', $productId)
                ->exists();
            if ($stockExists) {
                continue;
            }

            $onHand = (float) DB::table('agrovet_stock_movements')
                ->where('tenant_id', $agrovetProduct->tenant_id)
                ->where('shop_id', $agrovetProduct->shop_id)
                ->where('product_id', $agrovetProduct->id)
                ->sum('quantity');
            if (abs($onHand) < 0.00005) {
                continue;
            }

            DB::table('inventory_stocks')->insert([
                'tenant_id' => $agrovetProduct->tenant_id,
                'shop_id' => $agrovetProduct->shop_id,
                'product_id' => $productId,
                'quantity' => $onHand,
                'reserved_quantity' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('stock_movements')->insert([
                'tenant_id' => $agrovetProduct->tenant_id,
                'shop_id' => $agrovetProduct->shop_id,
                'product_id' => $productId,
                'user_id' => null,
                'type' => 'adjustment',
                'quantity' => $onHand,
                'balance_before' => 0,
                'balance_after' => $onHand,
                'unit_cost' => (float) ($latestPurchase->unit_cost ?? 0),
                'reference_type' => 'AgrovetStockConsolidation',
                'reference_id' => (string) $agrovetProduct->id,
                'reason' => 'Opening balance transferred from Agrovet stock history.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $genericProducts = DB::table('products')
            ->join('tenants', 'tenants.id', '=', 'products.tenant_id')
            ->where('tenants.industry', 'agrovet')
            ->select('products.*')
            ->orderBy('products.id')
            ->get();
        foreach ($genericProducts as $product) {
            $shops = DB::table('shops')->where('tenant_id', $product->tenant_id)->get();
            foreach ($shops as $shop) {
                $linked = DB::table('agrovet_products')
                    ->where('shop_id', $shop->id)
                    ->where('inventory_product_id', $product->id)
                    ->exists();
                if ($linked) {
                    continue;
                }

                DB::table('agrovet_products')->insert([
                    'tenant_id' => $product->tenant_id,
                    'shop_id' => $shop->id,
                    'inventory_product_id' => $product->id,
                    'name' => $product->name,
                    'unit_base' => $product->unit_of_measure,
                    'conversion_factor' => 1,
                    'reorder_level' => $product->reorder_level,
                    'is_active' => $product->is_active,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $sales = DB::table('agrovet_sales')->orderBy('id')->get();
        foreach ($sales as $sale) {
            $movement = DB::table('agrovet_stock_movements')
                ->where('reference_type', 'sale')
                ->where('reference_id', $sale->id)
                ->first();
            if ($movement) {
                DB::table('agrovet_sales')->where('id', $sale->id)->update([
                    'product_id' => $movement->product_id,
                    'quantity' => abs((float) $movement->quantity),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('agrovet_sales', function (Blueprint $table): void {
            $table->dropForeign(['product_id']);
            $table->dropColumn(['product_id', 'quantity']);
        });

        Schema::table('agrovet_products', function (Blueprint $table): void {
            $table->dropUnique('agrovet_product_inventory_shop_unique');
            $table->dropForeign(['inventory_product_id']);
            $table->dropColumn('inventory_product_id');
        });
    }
};
