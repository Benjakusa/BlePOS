<?php

namespace App\Enums;

enum ConsumptionPolicy: string
{
    case OWN_STOCK = 'own_stock';
    case RECIPE = 'recipe';
    case MANUAL = 'manual';
    case NONE = 'none';

    public function label(): string
    {
        return match ($this) {
            self::OWN_STOCK => 'Deduct Own Stock',
            self::RECIPE => 'Deduct via Recipe / BOM',
            self::MANUAL => 'Manual Operational Consumption',
            self::NONE => 'No Physical Inventory Deduction',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
