<?php

namespace App\Services\Printing;

use App\Models\PrintDesignRate;
use App\Models\PrintPricingRule;
use App\Services\Printing\Exceptions\PricingRuleNotFoundException;
use Carbon\CarbonInterface;

class PrintPricingService
{
    /**
     * Compute server-side pricing for a single print job item from the tenant's active rate card.
     * All money values are integer minor units (KES * 100).
     * Spec modifiers and rush multipliers are stored as integer basis points (10000 = 1.00x).
     */
    public function quote(
        int $tenantId,
        string $itemType,
        array $specs,
        int $quantity,
        bool $rush = false,
        ?CarbonInterface $deadlineAt = null,
        string $artworkStatus = 'client_provided',
        ?int $customDesignFeeMinor = null,
    ): Quote {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Quantity must be at least 1.');
        }

        $today = now()->toDateString();
        $rule = PrintPricingRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('item_type', $itemType)
            ->whereNull('deleted_at')
            ->where('active', true)
            ->whereDate('effective_from', '<=', $today)
            ->where(function ($q) use ($today): void {
                $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today);
            })
            ->orderByDesc('effective_from')
            ->first();

        if (! $rule) {
            throw new PricingRuleNotFoundException($itemType);
        }

        $steps = [];
        $widthCm = (float) ($specs['width_cm'] ?? 0);
        $heightCm = (float) ($specs['height_cm'] ?? 0);
        $areaSqm = ($widthCm > 0 && $heightCm > 0) ? (($widthCm / 100.0) * ($heightCm / 100.0)) : 0.0;
        $perimeterM = ($widthCm > 0 && $heightCm > 0) ? (2.0 * (($widthCm + $heightCm) / 100.0)) : 0.0;

        // 1. Base calculation
        if ($rule->pricing_model === 'per_sqm') {
            $sides = ($specs['sides'] ?? 'single') === 'double' ? 2 : 1;
            $running = (int) round($areaSqm * $rule->base_rate * $sides * $quantity);
            $steps[] = [
                'label' => 'Base (per sqm)',
                'amount' => $running,
                'note' => sprintf('%.3f sqm x %d minor x %d side(s) x %d qty', $areaSqm, $rule->base_rate, $sides, $quantity),
            ];
        } elseif ($rule->pricing_model === 'tiered') {
            $tiers = collect($rule->tier_breaks ?? [])->sortByDesc('min_qty');
            $matchedTier = $tiers->first(fn ($t) => (int) ($t['min_qty'] ?? 0) <= $quantity);
            $rate = $matchedTier ? (int) $matchedTier['rate'] : $rule->base_rate;
            $running = $rate * $quantity;
            $steps[] = [
                'label' => 'Base (tiered)',
                'amount' => $running,
                'note' => sprintf('Rate %d minor x %d qty (min_qty %d)', $rate, $quantity, (int) ($matchedTier['min_qty'] ?? 1)),
            ];
        } else {
            // per_unit
            $running = $rule->base_rate * $quantity;
            $steps[] = [
                'label' => 'Base (per unit)',
                'amount' => $running,
                'note' => sprintf('%d minor x %d qty', $rule->base_rate, $quantity),
            ];
        }

        // 2. Apply spec_modifiers (basis points: 10000 = 1.00x)
        foreach (($rule->spec_modifiers ?? []) as $specKey => $modifierMap) {
            if (! array_key_exists($specKey, $specs) || ! is_array($modifierMap)) {
                continue;
            }
            $specVal = $specs[$specKey];
            $values = is_array($specVal) ? $specVal : [$specVal];
            foreach ($values as $v) {
                $key = (string) $v;
                if (isset($modifierMap[$key])) {
                    $bp = (int) $modifierMap[$key];
                    if ($bp !== 10000) {
                        $before = $running;
                        $running = (int) round(($running * $bp) / 10000);
                        $steps[] = [
                            'label' => "Spec modifier ({$specKey}: {$key})",
                            'amount' => $running - $before,
                            'note' => sprintf('%.2fx (%d bps)', $bp / 10000, $bp),
                        ];
                    }
                }
            }
        }

        // 3. Add finishing_rates (flat, *_per_m, *_per_sqm)
        $finishingRates = $rule->finishing_rates ?? [];
        $finishingList = $specs['finishing'] ?? [];
        if (is_array($finishingList) && $finishingRates !== []) {
            foreach ($finishingList as $option) {
                $opt = (string) $option;
                if (isset($finishingRates[$opt])) {
                    $fee = (int) $finishingRates[$opt] * $quantity;
                    $running += $fee;
                    $steps[] = [
                        'label' => "Finishing ({$opt})",
                        'amount' => $fee,
                        'note' => sprintf('%d minor x %d qty', (int) $finishingRates[$opt], $quantity),
                    ];
                } elseif (isset($finishingRates[$opt.'_per_m'])) {
                    $ratePerM = (int) $finishingRates[$opt.'_per_m'];
                    $fee = (int) round($ratePerM * $perimeterM * $quantity);
                    $running += $fee;
                    $steps[] = [
                        'label' => "Finishing ({$opt} per m)",
                        'amount' => $fee,
                        'note' => sprintf('%.2f m perimeter x %d minor x %d qty', $perimeterM, $ratePerM, $quantity),
                    ];
                } elseif (isset($finishingRates[$opt.'_per_sqm'])) {
                    $ratePerSqm = (int) $finishingRates[$opt.'_per_sqm'];
                    $fee = (int) round($ratePerSqm * $areaSqm * $quantity);
                    $running += $fee;
                    $steps[] = [
                        'label' => "Finishing ({$opt} per sqm)",
                        'amount' => $fee,
                        'note' => sprintf('%.3f sqm x %d minor x %d qty', $areaSqm, $ratePerSqm, $quantity),
                    ];
                }
            }
        }

        // 4. Enforce min_charge
        if ($rule->min_charge > 0 && $running < $rule->min_charge) {
            $diff = $rule->min_charge - $running;
            $running = $rule->min_charge;
            $steps[] = [
                'label' => 'Minimum charge floor',
                'amount' => $diff,
                'note' => sprintf('Raised to min_charge %d minor', $rule->min_charge),
            ];
        }

        // 4b. Add graphic design charge when artwork needs design (per-client custom fee or product default)
        $needsDesign = $artworkStatus === 'design_needed' || ! empty($specs['design_needed']);
        $configuredDesignRate = PrintDesignRate::withoutGlobalScopes()->withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('item_type', $itemType)
            ->whereDate('effective_from', '<=', $today)
            ->where(function ($q) use ($today): void {
                $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today);
            })
            ->orderByDesc('effective_from')
            ->first();
        $designFee = $customDesignFeeMinor !== null
            ? max(0, $customDesignFeeMinor)
            : ($configuredDesignRate
                ? ($configuredDesignRate->active && ! $configuredDesignRate->trashed() ? (int) $configuredDesignRate->rate : 0)
                : (int) $rule->design_fee);
        if ($needsDesign && $designFee > 0) {
            $running += $designFee;
            $steps[] = [
                'label' => 'Graphic design charge',
                'amount' => $designFee,
                'note' => sprintf('Design fee %d minor', $designFee),
            ];
        }

        // 5. Apply rush multiplier when rush=true and deadline within threshold
        if ($rush && $deadlineAt !== null) {
            $hoursUntilDeadline = now()->diffInHours($deadlineAt, false);
            if ($hoursUntilDeadline <= $rule->rush_threshold_hours && $rule->rush_multiplier > 10000) {
                $before = $running;
                $running = (int) round(($running * $rule->rush_multiplier) / 10000);
                $steps[] = [
                    'label' => 'Rush surcharge',
                    'amount' => $running - $before,
                    'note' => sprintf('%.2fx (deadline within %dh)', $rule->rush_multiplier / 10000, $rule->rush_threshold_hours),
                ];
            }
        }

        $unitPrice = (int) round($running / $quantity);

        return new Quote(
            unitPrice: $unitPrice,
            lineTotal: $running,
            breakdown: [
                'rule_id' => $rule->id,
                'pricing_model' => $rule->pricing_model,
                'base_rate' => $rule->base_rate,
                'steps' => $steps,
                'override' => null,
            ],
            ruleId: $rule->id,
        );
    }

    /**
     * Ensure a custom item type (added via "Other" when creating/editing a job) has an active rule
     * so server-side quoting works and the item type appears on future job selections.
     */
    public function ensureCustomItemTypeRule(int $tenantId, string $itemType): string
    {
        $normalized = trim($itemType);
        if ($normalized === '' || strtolower($normalized) === 'other') {
            return 'other';
        }

        $today = now()->toDateString();
        $existing = PrintPricingRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereRaw('LOWER(item_type) = ?', [strtolower($normalized)])
            ->whereNull('deleted_at')
            ->where('active', true)
            ->whereDate('effective_from', '<=', $today)
            ->where(function ($q) use ($today): void {
                $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today);
            })
            ->orderByDesc('effective_from')
            ->first();

        if ($existing) {
            return $existing->item_type;
        }

        $fallbackRule = PrintPricingRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('item_type', 'other')
            ->whereNull('deleted_at')
            ->where('active', true)
            ->orderByDesc('effective_from')
            ->first();

        PrintPricingRule::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'item_type' => $normalized,
            'pricing_model' => $fallbackRule?->pricing_model ?? 'per_unit',
            'base_rate' => $fallbackRule?->base_rate ?? 50000,
            'min_charge' => $fallbackRule?->min_charge ?? 50000,
            'design_fee' => $fallbackRule?->design_fee ?? 50000,
            'spec_modifiers' => $fallbackRule?->spec_modifiers,
            'finishing_rates' => $fallbackRule?->finishing_rates,
            'tier_breaks' => $fallbackRule?->tier_breaks,
            'rush_multiplier' => $fallbackRule?->rush_multiplier ?? 12500,
            'rush_threshold_hours' => $fallbackRule?->rush_threshold_hours ?? 48,
            'active' => true,
            'effective_from' => $today,
        ]);

        $fallbackDesign = PrintDesignRate::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('item_type', 'other')
            ->whereNull('deleted_at')
            ->where('active', true)
            ->orderByDesc('effective_from')
            ->first();

        if ($fallbackDesign || ($fallbackRule?->design_fee ?? 0) > 0) {
            PrintDesignRate::withoutGlobalScopes()->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'item_type' => $normalized,
                    'effective_from' => $today,
                ],
                [
                    'rate' => $fallbackDesign?->rate ?? ($fallbackRule?->design_fee ?? 50000),
                    'active' => true,
                ]
            );
        }

        return $normalized;
    }

    /**
     * Seed default rate-card rules for a tenant when enabling the printing module.
     */
    public function seedDefaultRulesForTenant(int $tenantId): void
    {
        $today = now()->toDateString();
        $defaults = [
            [
                'item_type' => 'banner',
                'pricing_model' => 'per_sqm',
                'base_rate' => 85000, // KES 850 / sqm
                'min_charge' => 50000, // KES 500 min
                'spec_modifiers' => ['material' => ['vinyl' => 10000, 'mesh' => 14000, 'canvas' => 16000]],
                'finishing_rates' => ['eyelets' => 5000, 'hem_per_m' => 10000, 'pole_pockets' => 15000, 'mounting' => 35000],
            ],
            [
                'item_type' => 'tshirt',
                'pricing_model' => 'per_unit',
                'base_rate' => 75000, // KES 750 / shirt
                'min_charge' => 75000,
                'spec_modifiers' => [
                    'method' => ['dtf' => 10000, 'screen' => 9000, 'sublimation' => 11500],
                    'placement' => ['front' => 10000, 'back' => 12000, 'sleeve' => 11000],
                ],
            ],
            [
                'item_type' => 'business_card',
                'pricing_model' => 'tiered',
                'base_rate' => 1500, // KES 15 / card default
                'min_charge' => 100000, // KES 1000 min
                'tier_breaks' => [
                    ['min_qty' => 100, 'rate' => 1200],
                    ['min_qty' => 500, 'rate' => 900],
                    ['min_qty' => 1000, 'rate' => 700],
                ],
                'spec_modifiers' => [
                    'finish' => ['matte' => 10000, 'gloss' => 10500],
                    'sides' => ['1' => 10000, '2' => 15000],
                ],
            ],
            [
                'item_type' => 'sticker',
                'pricing_model' => 'per_sqm',
                'base_rate' => 120000,
                'min_charge' => 30000,
                'spec_modifiers' => ['cut' => ['kiss' => 10000, 'die' => 12500]],
            ],
            [
                'item_type' => 'poster',
                'pricing_model' => 'per_sqm',
                'base_rate' => 95000,
                'min_charge' => 35000,
                'finishing_rates' => ['mounting' => 35000],
            ],
            [
                'item_type' => 'mug',
                'pricing_model' => 'per_unit',
                'base_rate' => 55000,
                'min_charge' => 55000,
                'spec_modifiers' => ['wrap' => ['partial' => 10000, 'full' => 12000]],
            ],
            [
                'item_type' => 'printing',
                'pricing_model' => 'per_sqm',
                'base_rate' => 65000, // KES 650 / sqm
                'min_charge' => 40000,
                'finishing_rates' => ['mounting' => 35000],
            ],
            [
                'item_type' => 'mounting',
                'pricing_model' => 'per_sqm',
                'base_rate' => 35000, // KES 350 / sqm
                'min_charge' => 30000,
            ],
            [
                'item_type' => 'book',
                'pricing_model' => 'per_unit',
                'base_rate' => 65000, // KES 650 / book
                'min_charge' => 65000,
            ],
            [
                'item_type' => 'diary',
                'pricing_model' => 'per_unit',
                'base_rate' => 80000, // KES 800 / diary
                'min_charge' => 80000,
            ],
            [
                'item_type' => 'other',
                'pricing_model' => 'per_unit',
                'base_rate' => 50000,
                'min_charge' => 50000,
            ],
        ];

        foreach ($defaults as $def) {
            $exists = PrintPricingRule::withoutGlobalScopes()->withTrashed()
                ->where('tenant_id', $tenantId)
                ->where('item_type', $def['item_type'])
                ->exists();
            if ($exists) {
                continue;
            }

            PrintPricingRule::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'item_type' => $def['item_type'],
                'pricing_model' => $def['pricing_model'],
                'base_rate' => $def['base_rate'],
                'min_charge' => $def['min_charge'],
                'design_fee' => $def['design_fee'] ?? 50000, // KES 500 default graphic design fee
                'spec_modifiers' => $def['spec_modifiers'] ?? null,
                'finishing_rates' => $def['finishing_rates'] ?? null,
                'tier_breaks' => $def['tier_breaks'] ?? null,
                'rush_multiplier' => 12500,
                'rush_threshold_hours' => 48,
                'active' => true,
                'effective_from' => $today,
            ]);
        }

        // Keep the independently editable design catalogue populated for new tenants,
        // while respecting deleted or customized design rates.
        PrintPricingRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('design_fee', '>', 0)
            ->whereNull('deleted_at')
            ->get()
            ->each(function (PrintPricingRule $rule) use ($tenantId): void {
                $exists = PrintDesignRate::withoutGlobalScopes()->withTrashed()
                    ->where('tenant_id', $tenantId)
                    ->where('item_type', $rule->item_type)
                    ->whereDate('effective_from', $rule->effective_from)
                    ->exists();

                if (! $exists) {
                    PrintDesignRate::withoutGlobalScopes()->create([
                        'tenant_id' => $tenantId,
                        'item_type' => $rule->item_type,
                        'rate' => $rule->design_fee,
                        'active' => $rule->active,
                        'effective_from' => $rule->effective_from,
                        'effective_to' => $rule->effective_to,
                    ]);
                }
            });
    }
}
