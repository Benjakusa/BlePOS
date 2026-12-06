<?php

namespace App\Enums;

enum ProductItemType: string
{
    case STOCK_ITEM = 'stock_item';
    case RAW_MATERIAL = 'raw_material';
    case FINISHED_GOOD = 'finished_good';
    case COMPOSITE = 'composite';
    case SERVICE = 'service';
    case NON_STOCK = 'non_stock';

    public function label(): string
    {
        return match ($this) {
            self::STOCK_ITEM => 'Stock Item',
            self::RAW_MATERIAL => 'Raw Material / Ingredient',
            self::FINISHED_GOOD => 'Finished Good',
            self::COMPOSITE => 'Composite / Recipe Product',
            self::SERVICE => 'Service',
            self::NON_STOCK => 'Non-Stock Item',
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
