<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('code', 24);
            $table->string('dimension', 24)->index();
            $table->boolean('is_base')->default(false);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'code'], 'units_tenant_code_idx');
            $table->index(['tenant_id', 'dimension'], 'units_tenant_dim_idx');
        });

        Schema::create('unit_conversions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->cascadeOnDelete();
            $table->foreignId('from_unit_id')->constrained('units')->cascadeOnDelete();
            $table->foreignId('to_unit_id')->constrained('units')->cascadeOnDelete();
            $table->decimal('factor', 18, 8);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'from_unit_id', 'to_unit_id'], 'uc_tenant_pair_idx');
            $table->index(['product_id', 'from_unit_id', 'to_unit_id'], 'uc_product_pair_idx');
        });

        $now = now();
        $standardUnits = [
            ['name' => 'Piece', 'code' => 'pcs', 'dimension' => 'count', 'is_base' => true],
            ['name' => 'Kilogram', 'code' => 'kg', 'dimension' => 'mass', 'is_base' => false],
            ['name' => 'Gram', 'code' => 'g', 'dimension' => 'mass', 'is_base' => true],
            ['name' => 'Litre', 'code' => 'l', 'dimension' => 'volume', 'is_base' => false],
            ['name' => 'Millilitre', 'code' => 'ml', 'dimension' => 'volume', 'is_base' => true],
            ['name' => 'Metre', 'code' => 'm', 'dimension' => 'length', 'is_base' => false],
            ['name' => 'Centimetre', 'code' => 'cm', 'dimension' => 'length', 'is_base' => true],
            ['name' => 'Pack', 'code' => 'pack', 'dimension' => 'package', 'is_base' => false],
            ['name' => 'Box', 'code' => 'box', 'dimension' => 'package', 'is_base' => false],
            ['name' => 'Bag', 'code' => 'bag', 'dimension' => 'package', 'is_base' => false],
        ];

        $unitIds = [];
        foreach ($standardUnits as $unit) {
            $unitIds[$unit['code']] = DB::table('units')->insertGetId([
                'tenant_id' => null,
                'name' => $unit['name'],
                'code' => $unit['code'],
                'dimension' => $unit['dimension'],
                'is_base' => $unit['is_base'],
                'is_system' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $standardConversions = [
            ['from' => 'kg', 'to' => 'g', 'factor' => '1000.00000000'],
            ['from' => 'l', 'to' => 'ml', 'factor' => '1000.00000000'],
            ['from' => 'm', 'to' => 'cm', 'factor' => '100.00000000'],
        ];

        foreach ($standardConversions as $conv) {
            DB::table('unit_conversions')->insert([
                'tenant_id' => null,
                'product_id' => null,
                'from_unit_id' => $unitIds[$conv['from']],
                'to_unit_id' => $unitIds[$conv['to']],
                'factor' => $conv['factor'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'item_type')) {
                $table->string('item_type', 32)->default('stock_item')->after('unit_of_measure');
                $table->index(['tenant_id', 'item_type'], 'products_tenant_item_type_idx');
            }
            if (! Schema::hasColumn('products', 'consumption_policy')) {
                $table->string('consumption_policy', 32)->default('own_stock')->after('item_type');
                $table->index(['tenant_id', 'consumption_policy'], 'products_tenant_policy_idx');
            }
            if (! Schema::hasColumn('products', 'base_unit_id')) {
                $table->foreignId('base_unit_id')->nullable()->after('consumption_policy')->constrained('units')->nullOnDelete();
            }
            $table->decimal('reorder_level', 15, 4)->default('5.0000')->change();
        });

        $aliasMap = [
            'pc' => 'pcs',
            'pcs' => 'pcs',
            'piece' => 'pcs',
            'pieces' => 'pcs',
            'unit' => 'pcs',
            'units' => 'pcs',
            'ea' => 'pcs',
            'each' => 'pcs',
            'kg' => 'kg',
            'kgs' => 'kg',
            'kilogram' => 'kg',
            'kilograms' => 'kg',
            'g' => 'g',
            'gm' => 'g',
            'gram' => 'g',
            'grams' => 'g',
            'l' => 'l',
            'ltr' => 'l',
            'litre' => 'l',
            'litres' => 'l',
            'liter' => 'l',
            'liters' => 'l',
            'ml' => 'ml',
            'millilitre' => 'ml',
            'millilitres' => 'ml',
            'milliliter' => 'ml',
            'milliliters' => 'ml',
            'm' => 'm',
            'mtr' => 'm',
            'metre' => 'm',
            'metres' => 'm',
            'meter' => 'm',
            'meters' => 'm',
            'cm' => 'cm',
            'centimetre' => 'cm',
            'centimetres' => 'cm',
            'centimeter' => 'cm',
            'centimeters' => 'cm',
            'pack' => 'pack',
            'packs' => 'pack',
            'pkt' => 'pack',
            'box' => 'box',
            'boxes' => 'box',
            'bag' => 'bag',
            'bags' => 'bag',
        ];

        // Conservative backfill: preserve track_stock behavior; only explicit 'service' unit becomes 'service'.
        DB::table('products')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($aliasMap, $unitIds): void {
                foreach ($rows as $row) {
                    $uom = strtolower(trim((string) ($row->unit_of_measure ?? '')));
                    $code = $aliasMap[$uom] ?? null;
                    $baseUnitId = $code !== null ? ($unitIds[$code] ?? null) : null;

                    if ((bool) $row->track_stock) {
                        $itemType = 'stock_item';
                        $policy = 'own_stock';
                    } elseif ($uom === 'service') {
                        $itemType = 'service';
                        $policy = 'none';
                    } else {
                        $itemType = 'non_stock';
                        $policy = 'none';
                    }

                    DB::table('products')
                        ->where('id', $row->id)
                        ->update([
                            'item_type' => $itemType,
                            'consumption_policy' => $policy,
                            'base_unit_id' => $baseUnitId,
                        ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            if (Schema::hasColumn('products', 'base_unit_id')) {
                $table->dropConstrainedForeignId('base_unit_id');
            }
            if (Schema::hasColumn('products', 'consumption_policy')) {
                $table->dropIndex('products_tenant_policy_idx');
                $table->dropColumn('consumption_policy');
            }
            if (Schema::hasColumn('products', 'item_type')) {
                $table->dropIndex('products_tenant_item_type_idx');
                $table->dropColumn('item_type');
            }
            $table->unsignedInteger('reorder_level')->default(5)->change();
        });

        Schema::dropIfExists('unit_conversions');
        Schema::dropIfExists('units');
    }
};
