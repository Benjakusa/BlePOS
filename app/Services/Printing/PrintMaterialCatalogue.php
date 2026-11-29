<?php

namespace App\Services\Printing;

use App\Models\PrintMaterial;

class PrintMaterialCatalogue
{
    /** @var list<array{name: string, unit: string, reorder_level: float, cost_per_unit: float}> */
    private const DEFAULTS = [
        ['name' => 'Cotton T-shirt blank', 'unit' => 'piece', 'reorder_level' => 10, 'cost_per_unit' => 400],
        ['name' => 'A5 blank notebook', 'unit' => 'piece', 'reorder_level' => 10, 'cost_per_unit' => 150],
        ['name' => 'A5 blank diary', 'unit' => 'piece', 'reorder_level' => 10, 'cost_per_unit' => 250],
        ['name' => 'A4 hardcover book blank', 'unit' => 'piece', 'reorder_level' => 5, 'cost_per_unit' => 450],
        ['name' => 'Heat-transfer vinyl', 'unit' => 'metre', 'reorder_level' => 10, 'cost_per_unit' => 300],
        ['name' => 'Screen-printing ink', 'unit' => 'litre', 'reorder_level' => 2, 'cost_per_unit' => 900],
        ['name' => 'A3 mounting board', 'unit' => 'sheet', 'reorder_level' => 10, 'cost_per_unit' => 180],
    ];

    public function seedForShop(int $tenantId, int $shopId): void
    {
        foreach (self::DEFAULTS as $material) {
            $alreadyConfigured = PrintMaterial::withoutGlobalScopes()->withTrashed()
                ->where('tenant_id', $tenantId)
                ->where('shop_id', $shopId)
                ->where('name', $material['name'])
                ->exists();

            if ($alreadyConfigured) {
                continue;
            }

            PrintMaterial::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'shop_id' => $shopId,
                'name' => $material['name'],
                'unit' => $material['unit'],
                'quantity_on_hand' => 0,
                'reorder_level' => $material['reorder_level'],
                'cost_per_unit' => $material['cost_per_unit'],
            ]);
        }
    }
}
