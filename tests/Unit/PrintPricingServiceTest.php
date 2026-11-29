<?php

namespace Tests\Unit;

use App\Models\PrintPricingRule;
use App\Models\Tenant;
use App\Services\Printing\Exceptions\PricingRuleNotFoundException;
use App\Services\Printing\PrintPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrintPricingServiceTest extends TestCase
{
    use RefreshDatabase;

    private PrintPricingService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new PrintPricingService;
    }

    public function test_per_sqm_with_spec_modifier_finishing_and_min_charge(): void
    {
        $tenant = Tenant::factory()->create();

        PrintPricingRule::create([
            'tenant_id' => $tenant->id,
            'item_type' => 'banner',
            'pricing_model' => 'per_sqm',
            'base_rate' => 100000, // KES 1000 / sqm
            'min_charge' => 150000, // KES 1500 min
            'spec_modifiers' => ['material' => ['vinyl' => 10000, 'mesh' => 14000]],
            'finishing_rates' => ['eyelets' => 5000, 'hem_per_m' => 10000],
            'rush_multiplier' => 12500,
            'rush_threshold_hours' => 48,
            'active' => true,
            'effective_from' => today()->toDateString(),
        ]);

        // 2m x 1m = 2 sqm, mesh (1.4x) => 280000 + eyelets (5000) + hem (6m * 10000 = 60000) = 345000
        $quote = $this->service->quote($tenant->id, 'banner', [
            'width_cm' => 200,
            'height_cm' => 100,
            'material' => 'mesh',
            'sides' => 'single',
            'finishing' => ['eyelets', 'hem'],
        ], 1);

        $this->assertSame(345000, $quote->lineTotal);
        $this->assertSame(345000, $quote->unitPrice);

        // Small banner 0.5m x 0.5m = 0.25 sqm -> 25000 < min_charge 150000 => floored to 150000
        $minQuote = $this->service->quote($tenant->id, 'banner', [
            'width_cm' => 50,
            'height_cm' => 50,
            'material' => 'vinyl',
            'sides' => 'single',
        ], 1);

        $this->assertSame(150000, $minQuote->lineTotal);
    }

    public function test_per_unit_and_rush_within_and_outside_threshold(): void
    {
        $tenant = Tenant::factory()->create();

        PrintPricingRule::create([
            'tenant_id' => $tenant->id,
            'item_type' => 'mug',
            'pricing_model' => 'per_unit',
            'base_rate' => 50000,
            'min_charge' => 0,
            'rush_multiplier' => 12500, // 1.25x
            'rush_threshold_hours' => 48,
            'active' => true,
            'effective_from' => today()->toDateString(),
        ]);

        // Rush within 24h => 50000 * 2 * 1.25 = 125000
        $rushIn = $this->service->quote($tenant->id, 'mug', [], 2, true, now()->addHours(24));
        $this->assertSame(125000, $rushIn->lineTotal);

        // Rush outside 72h => no rush surcharge => 100000
        $rushOut = $this->service->quote($tenant->id, 'mug', [], 2, true, now()->addHours(72));
        $this->assertSame(100000, $rushOut->lineTotal);
    }

    public function test_tiered_pricing_picks_highest_matching_tier(): void
    {
        $tenant = Tenant::factory()->create();

        PrintPricingRule::create([
            'tenant_id' => $tenant->id,
            'item_type' => 'business_card',
            'pricing_model' => 'tiered',
            'base_rate' => 2000,
            'min_charge' => 0,
            'tier_breaks' => [
                ['min_qty' => 100, 'rate' => 1500],
                ['min_qty' => 500, 'rate' => 1000],
            ],
            'active' => true,
            'effective_from' => today()->toDateString(),
        ]);

        $q = $this->service->quote($tenant->id, 'business_card', [], 600);
        $this->assertSame(600000, $q->lineTotal);
        $this->assertSame(1000, $q->unitPrice);
    }

    public function test_graphic_design_fee_included_when_design_needed(): void
    {
        $tenant = Tenant::factory()->create();

        PrintPricingRule::create([
            'tenant_id' => $tenant->id,
            'item_type' => 'banner',
            'pricing_model' => 'per_sqm',
            'base_rate' => 100000,
            'min_charge' => 0,
            'design_fee' => 50000, // KES 500
            'active' => true,
            'effective_from' => today()->toDateString(),
        ]);

        // 2x1m = 200000 + 50000 design fee = 250000
        $withDesign = $this->service->quote($tenant->id, 'banner', [
            'width_cm' => 200,
            'height_cm' => 100,
            'sides' => 'single',
        ], 1, false, null, 'design_needed');

        $this->assertSame(250000, $withDesign->lineTotal);

        $noDesign = $this->service->quote($tenant->id, 'banner', [
            'width_cm' => 200,
            'height_cm' => 100,
            'sides' => 'single',
        ], 1, false, null, 'client_provided');

        $this->assertSame(200000, $noDesign->lineTotal);
    }

    public function test_missing_pricing_rule_throws(): void
    {
        $tenant = Tenant::factory()->create();
        $this->expectException(PricingRuleNotFoundException::class);
        $this->service->quote($tenant->id, 'poster', ['width_cm' => 100, 'height_cm' => 100], 1);
    }
}
