<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_stocks', function (Blueprint $table): void {
            if (! Schema::hasColumn('inventory_stocks', 'avg_cost')) {
                $table->decimal('avg_cost', 15, 4)->default('0.0000')->after('reserved_quantity');
            }
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            if (! Schema::hasColumn('stock_movements', 'movement_group_id')) {
                $table->string('movement_group_id', 64)->nullable()->after('type');
            }
            if (! Schema::hasColumn('stock_movements', 'idempotency_key')) {
                $table->string('idempotency_key', 120)->nullable()->after('movement_group_id');
            }
            if (! Schema::hasColumn('stock_movements', 'cost_total')) {
                $table->decimal('cost_total', 15, 4)->nullable()->after('unit_cost');
            }
            if (! Schema::hasColumn('stock_movements', 'unit_id')) {
                $table->unsignedBigInteger('unit_id')->nullable()->after('quantity');
            }
            if (! Schema::hasColumn('stock_movements', 'quantity_in_unit')) {
                $table->decimal('quantity_in_unit', 15, 4)->nullable()->after('unit_id');
            }

            $table->index(['tenant_id', 'shop_id'], 'sm_tenant_shop_idx');
            $table->index(['tenant_id', 'shop_id', 'product_id', 'created_at'], 'sm_product_history_idx');
            $table->index(['tenant_id', 'reference_type', 'reference_id'], 'sm_reference_idx');
            $table->index(['tenant_id', 'movement_group_id'], 'sm_group_idx');
            $table->unique(['tenant_id', 'idempotency_key'], 'sm_tenant_idempotency_unique');
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('sale_items', 'movement_group_id')) {
                $table->string('movement_group_id', 64)->nullable()->after('product_id');
                $table->index('movement_group_id', 'si_movement_group_idx');
            }
            if (! Schema::hasColumn('sale_items', 'cogs_total')) {
                $table->decimal('cogs_total', 15, 2)->default('0.00')->after('unit_cost');
            }
        });

        // Conservative backfill: initialize weighted average cost from products.cost_price
        // where historical receipt cost snapshots are unavailable.
        DB::table('inventory_stocks')
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                $productIds = $rows->pluck('product_id')->unique()->all();
                $costs = DB::table('products')
                    ->whereIn('id', $productIds)
                    ->pluck('cost_price', 'id');

                foreach ($rows as $row) {
                    $cost = $costs[$row->product_id] ?? '0.00';
                    DB::table('inventory_stocks')
                        ->where('id', $row->id)
                        ->update([
                            'avg_cost' => bcadd((string) $cost, '0', 4),
                        ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table): void {
            if (Schema::hasColumn('sale_items', 'movement_group_id')) {
                $table->dropIndex('si_movement_group_idx');
                $table->dropColumn('movement_group_id');
            }
            if (Schema::hasColumn('sale_items', 'cogs_total')) {
                $table->dropColumn('cogs_total');
            }
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropUnique('sm_tenant_idempotency_unique');
            $table->dropIndex('sm_group_idx');
            $table->dropIndex('sm_reference_idx');
            $table->dropIndex('sm_product_history_idx');
            $table->dropIndex('sm_tenant_shop_idx');

            $columns = array_values(array_filter([
                Schema::hasColumn('stock_movements', 'movement_group_id') ? 'movement_group_id' : null,
                Schema::hasColumn('stock_movements', 'idempotency_key') ? 'idempotency_key' : null,
                Schema::hasColumn('stock_movements', 'cost_total') ? 'cost_total' : null,
                Schema::hasColumn('stock_movements', 'unit_id') ? 'unit_id' : null,
                Schema::hasColumn('stock_movements', 'quantity_in_unit') ? 'quantity_in_unit' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        Schema::table('inventory_stocks', function (Blueprint $table): void {
            if (Schema::hasColumn('inventory_stocks', 'avg_cost')) {
                $table->dropColumn('avg_cost');
            }
        });
    }
};
