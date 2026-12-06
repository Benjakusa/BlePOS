<?php

namespace App\Services;

use App\Models\Unit;
use App\Models\UnitConversion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class UnitConverter
{
    /**
     * Incompatible base physical dimensions that can never convert directly to each other.
     *
     * @var array<int, string>
     */
    private const PHYSICAL_DIMENSIONS = ['count', 'mass', 'volume', 'length'];

    public function convert(
        float|int|string $quantity,
        Unit|int $fromUnit,
        Unit|int $toUnit,
        ?int $tenantId = null,
        ?int $productId = null,
        int $scale = 4,
    ): string {
        $from = $this->resolveUnitModel($fromUnit, $tenantId);
        $to = $this->resolveUnitModel($toUnit, $tenantId);
        $qtyStr = $this->normalizeDecimal($quantity, 8);

        if ($from->id === $to->id) {
            return $this->roundDecimal($qtyStr, $scale);
        }

        $factor = $this->resolveConversionFactor($from, $to, $tenantId, $productId);

        return $this->roundDecimal(bcmul($qtyStr, $factor, 10), $scale);
    }

    public function canConvert(
        Unit|int $fromUnit,
        Unit|int $toUnit,
        ?int $tenantId = null,
        ?int $productId = null,
    ): bool {
        try {
            $from = $this->resolveUnitModel($fromUnit, $tenantId);
            $to = $this->resolveUnitModel($toUnit, $tenantId);
            if ($from->id === $to->id) {
                return true;
            }
            $this->resolveConversionFactor($from, $to, $tenantId, $productId);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * Convert a unit cost expressed per $fromUnit into the equivalent cost per $toUnit.
     * Example: KES 800 per kg -> KES 0.8000 per g.
     */
    public function convertUnitCost(
        float|int|string $costPerFromUnit,
        Unit|int $fromUnit,
        Unit|int $toUnit,
        ?int $tenantId = null,
        ?int $productId = null,
        int $scale = 4,
    ): string {
        $from = $this->resolveUnitModel($fromUnit, $tenantId);
        $to = $this->resolveUnitModel($toUnit, $tenantId);
        $costStr = $this->normalizeDecimal($costPerFromUnit, 8);

        if ($from->id === $to->id) {
            return $this->roundDecimal($costStr, $scale);
        }

        // 1 from = factor * to => cost per to = cost per from / factor
        $factor = $this->resolveConversionFactor($from, $to, $tenantId, $productId);
        if (bccomp($factor, '0', 10) <= 0) {
            throw ValidationException::withMessages([
                'unit' => 'Conversion factor must be positive.',
            ]);
        }

        return $this->roundDecimal(bcdiv($costStr, $factor, 10), $scale);
    }

    public function resolveConversionFactor(
        Unit $from,
        Unit $to,
        ?int $tenantId = null,
        ?int $productId = null,
    ): string {
        if ($from->id === $to->id) {
            return '1.0000000000';
        }

        if ($this->areIncompatiblePhysicalDimensions($from, $to)) {
            throw ValidationException::withMessages([
                'unit' => "Cannot convert between incompatible unit dimensions '{$from->name}' ({$from->dimension}) and '{$to->name}' ({$to->dimension}).",
            ]);
        }

        // 1. Direct or inverse lookup ordered by specificity: product -> tenant -> system
        $directFactor = $this->findDirectFactor($from->id, $to->id, $tenantId, $productId);
        if ($directFactor !== null) {
            return $directFactor;
        }

        // 2. Two-hop conversion via any shared active unit in scope (e.g., mg -> g -> kg)
        $scopedConversions = $this->scopedConversions($tenantId, $productId);
        $adjacency = [];
        foreach ($scopedConversions as $conv) {
            $f = $this->normalizeDecimal((string) $conv->factor, 10);
            if (bccomp($f, '0', 10) <= 0) {
                continue;
            }
            $adjacency[(int) $conv->from_unit_id][(int) $conv->to_unit_id] ??= $f;
            $adjacency[(int) $conv->to_unit_id][(int) $conv->from_unit_id] ??= bcdiv('1', $f, 10);
        }

        foreach ($adjacency[$from->id] ?? [] as $midId => $firstLeg) {
            if (isset($adjacency[$midId][$to->id])) {
                return bcmul($firstLeg, $adjacency[$midId][$to->id], 10);
            }
        }

        throw ValidationException::withMessages([
            'unit' => "No conversion rule found from '{$from->name}' ({$from->code}) to '{$to->name}' ({$to->code}).",
        ]);
    }

    public function createConversion(
        Unit|int $fromUnit,
        Unit|int $toUnit,
        float|int|string $factor,
        ?int $tenantId = null,
        ?int $productId = null,
    ): UnitConversion {
        $from = $this->resolveUnitModel($fromUnit, $tenantId);
        $to = $this->resolveUnitModel($toUnit, $tenantId);

        if ($from->id === $to->id) {
            throw ValidationException::withMessages([
                'unit' => 'Source and target units must be different.',
            ]);
        }

        if ($this->areIncompatiblePhysicalDimensions($from, $to)) {
            throw ValidationException::withMessages([
                'unit' => "Cannot define conversion between incompatible dimensions '{$from->dimension}' and '{$to->dimension}'.",
            ]);
        }

        $factorStr = $this->normalizeDecimal($factor, 8);
        if (bccomp($factorStr, '0', 8) <= 0) {
            throw ValidationException::withMessages([
                'factor' => 'Conversion factor must be greater than zero.',
            ]);
        }

        return UnitConversion::query()->create([
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'from_unit_id' => $from->id,
            'to_unit_id' => $to->id,
            'factor' => $factorStr,
            'is_active' => true,
        ]);
    }

    public function resolveUnitByNameOrCode(?string $nameOrCode, ?int $tenantId = null): ?Unit
    {
        if ($nameOrCode === null) {
            return null;
        }

        $normalized = strtolower(trim($nameOrCode));
        if ($normalized === '' || $normalized === 'service') {
            return null;
        }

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

        $lookupCode = $aliasMap[$normalized] ?? $normalized;

        return Unit::query()
            ->where('is_active', true)
            ->where(function ($q) use ($tenantId): void {
                $q->whereNull('tenant_id');
                if ($tenantId !== null) {
                    $q->orWhere('tenant_id', $tenantId);
                }
            })
            ->where(function ($q) use ($lookupCode, $normalized): void {
                $q->whereRaw('LOWER(code) = ?', [$lookupCode])
                    ->orWhereRaw('LOWER(name) = ?', [$normalized]);
            })
            ->orderByRaw('CASE WHEN tenant_id IS NULL THEN 1 ELSE 0 END')
            ->first();
    }

    /**
     * @return Collection<int, Unit>
     */
    public function unitsForTenant(int $tenantId): Collection
    {
        return Unit::query()
            ->where('is_active', true)
            ->forTenant($tenantId)
            ->orderBy('dimension')
            ->orderBy('name')
            ->get();
    }

    private function resolveUnitModel(Unit|int $unit, ?int $tenantId): Unit
    {
        $resolved = $unit instanceof Unit ? $unit : Unit::query()->findOrFail($unit);

        if ($resolved->tenant_id !== null && $tenantId !== null && (int) $resolved->tenant_id !== $tenantId) {
            throw ValidationException::withMessages([
                'unit' => 'Unit does not belong to this business.',
            ]);
        }

        if (! $resolved->is_active) {
            throw ValidationException::withMessages([
                'unit' => "Unit '{$resolved->name}' is inactive.",
            ]);
        }

        return $resolved;
    }

    private function areIncompatiblePhysicalDimensions(Unit $from, Unit $to): bool
    {
        if ($from->dimension === $to->dimension) {
            return false;
        }

        return in_array($from->dimension, self::PHYSICAL_DIMENSIONS, true)
            && in_array($to->dimension, self::PHYSICAL_DIMENSIONS, true);
    }

    private function findDirectFactor(int $fromId, int $toId, ?int $tenantId, ?int $productId): ?string
    {
        $scopes = [];
        if ($productId !== null && $tenantId !== null) {
            $scopes[] = ['tenant_id' => $tenantId, 'product_id' => $productId];
        }
        if ($tenantId !== null) {
            $scopes[] = ['tenant_id' => $tenantId, 'product_id' => null];
        }
        $scopes[] = ['tenant_id' => null, 'product_id' => null];

        foreach ($scopes as $scope) {
            $forward = UnitConversion::query()
                ->where('is_active', true)
                ->where('tenant_id', $scope['tenant_id'])
                ->where('product_id', $scope['product_id'])
                ->where('from_unit_id', $fromId)
                ->where('to_unit_id', $toId)
                ->first();

            if ($forward && bccomp((string) $forward->factor, '0', 8) > 0) {
                return $this->normalizeDecimal((string) $forward->factor, 10);
            }

            $reverse = UnitConversion::query()
                ->where('is_active', true)
                ->where('tenant_id', $scope['tenant_id'])
                ->where('product_id', $scope['product_id'])
                ->where('from_unit_id', $toId)
                ->where('to_unit_id', $fromId)
                ->first();

            if ($reverse && bccomp((string) $reverse->factor, '0', 8) > 0) {
                return bcdiv('1', $this->normalizeDecimal((string) $reverse->factor, 10), 10);
            }
        }

        return null;
    }

    /**
     * @return Collection<int, UnitConversion>
     */
    private function scopedConversions(?int $tenantId, ?int $productId): Collection
    {
        return UnitConversion::query()
            ->where('is_active', true)
            ->where(function ($q) use ($tenantId, $productId): void {
                $q->where(function ($sys): void {
                    $sys->whereNull('tenant_id')->whereNull('product_id');
                });
                if ($tenantId !== null) {
                    $q->orWhere(function ($ten) use ($tenantId): void {
                        $ten->where('tenant_id', $tenantId)->whereNull('product_id');
                    });
                    if ($productId !== null) {
                        $q->orWhere(function ($prod) use ($tenantId, $productId): void {
                            $prod->where('tenant_id', $tenantId)->where('product_id', $productId);
                        });
                    }
                }
            })
            ->orderByRaw('CASE WHEN product_id IS NOT NULL THEN 0 WHEN tenant_id IS NOT NULL THEN 1 ELSE 2 END')
            ->get();
    }

    private function normalizeDecimal(float|int|string $value, int $scale): string
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || ! is_numeric($trimmed)) {
                throw new \InvalidArgumentException("Invalid numeric value '{$value}'.");
            }

            return bcadd($trimmed, '0', $scale);
        }

        return number_format((float) $value, $scale, '.', '');
    }

    private function roundDecimal(string $value, int $scale): string
    {
        $normalized = bcadd($value, '0', $scale + 4);
        $increment = '0.'.str_repeat('0', $scale).'5';
        if (str_starts_with($normalized, '-')) {
            return bcsub($normalized, $increment, $scale);
        }

        return bcadd($normalized, $increment, $scale);
    }
}
