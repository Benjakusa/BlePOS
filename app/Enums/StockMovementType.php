<?php

namespace App\Enums;

enum StockMovementType: string
{
    case SALE = 'sale';
    case VOID = 'void';
    case RECEIPT = 'receipt';
    case ADJUSTMENT = 'adjustment';
    case WASTE = 'waste';
    case DAMAGE = 'damage';
    case RETURN = 'return';
    case INTERNAL_USE = 'internal_use';
    case BATCH_INTAKE = 'batch_intake';
    case RESERVE = 'reserve';
    case RESERVE_CONSUME = 'reserve_consume';
    case RESERVE_RELEASE = 'reserve_release';
    case REUSABLE_RETURN = 'reusable_return';

    public function label(): string
    {
        return match ($this) {
            self::SALE => 'Sale',
            self::VOID => 'Void Reversal',
            self::RECEIPT => 'Receipt',
            self::ADJUSTMENT => 'Adjustment',
            self::WASTE => 'Waste',
            self::DAMAGE => 'Damage',
            self::RETURN => 'Return',
            self::INTERNAL_USE => 'Internal Use',
            self::BATCH_INTAKE => 'Batch Intake',
            self::RESERVE => 'Reservation Hold',
            self::RESERVE_CONSUME => 'Reservation Consumed',
            self::RESERVE_RELEASE => 'Reservation Released',
            self::REUSABLE_RETURN => 'Reusable Return',
        };
    }

    public function isReservation(): bool
    {
        return in_array($this, [
            self::RESERVE,
            self::RESERVE_CONSUME,
            self::RESERVE_RELEASE,
        ], true);
    }

    public function isOutboundConsumption(): bool
    {
        return in_array($this, [
            self::SALE,
            self::WASTE,
            self::DAMAGE,
            self::INTERNAL_USE,
        ], true);
    }

    /**
     * Normalize a movement type value or legacy alias for filtering/display.
     */
    public static function tryFromLegacy(string $value): ?self
    {
        return match ($value) {
            'purchase' => self::RECEIPT,
            'void_return' => self::VOID,
            default => self::tryFrom($value),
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
