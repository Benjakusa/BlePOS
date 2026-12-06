<?php

namespace Tests\Feature;

use App\Enums\ConsumptionPolicy;
use App\Enums\ProductItemType;
use App\Enums\StockMovementType;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use App\Services\UnitConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryPhase2ClassificationAndUnitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();
        ShopContext::clear();
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        ShopContext::clear();
        parent::tearDown();
    }

    public function test_standard_units_and_metric_conversions_work_with_decimal_precision(): void
    {
        $converter = app(UnitConverter::class);

        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $g = Unit::whereNull('tenant_id')->where('code', 'g')->firstOrFail();
        $l = Unit::whereNull('tenant_id')->where('code', 'l')->firstOrFail();
        $ml = Unit::whereNull('tenant_id')->where('code', 'ml')->firstOrFail();
        $m = Unit::whereNull('tenant_id')->where('code', 'm')->firstOrFail();
        $cm = Unit::whereNull('tenant_id')->where('code', 'cm')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $this->assertSame('2500.0000', $converter->convert('2.5', $kg, $g));
        $this->assertSame('0.2500', $converter->convert('250', $g, $kg));
        $this->assertSame('3000.0000', $converter->convert('3', $l, $ml));
        $this->assertSame('0.0300', $converter->convert('30', $ml, $l));
        $this->assertSame('150.0000', $converter->convert('1.5', $m, $cm));
        $this->assertSame('0.8000', $converter->convertUnitCost('800', $kg, $g));

        $this->assertTrue($converter->canConvert($kg, $g));
        $this->assertFalse($converter->canConvert($kg, $ml));
        $this->assertFalse($converter->canConvert($l, $cm));
        $this->assertFalse($converter->canConvert($kg, $pcs));
    }

    public function test_cross_dimensional_and_cross_tenant_conversions_are_rejected(): void
    {
        $converter = app(UnitConverter::class);
        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $ml = Unit::whereNull('tenant_id')->where('code', 'ml')->firstOrFail();

        try {
            $converter->convert('1', $kg, $ml);
            $this->fail('Expected ValidationException for cross-dimensional conversion.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('incompatible', strtolower(implode(' ', $e->validator->errors()->all())));
        }

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $customA = Unit::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Crate A',
            'code' => 'crate_a',
            'dimension' => 'package',
        ]);
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();
        $converter->createConversion($customA, $pcs, '12', $tenantA->id);

        $this->assertSame('24.0000', $converter->convert('2', $customA, $pcs, $tenantA->id));

        $this->expectException(ValidationException::class);
        $converter->convert('2', $customA, $pcs, $tenantB->id);
    }

    public function test_purchase_in_kg_and_consume_in_g_with_base_unit_storage_and_fractional_reorder(): void
    {
        $tenant = Tenant::factory()->create(['industry' => 'restaurant']);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $user = User::factory()->forTenant($tenant)->create();

        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $g = Unit::whereNull('tenant_id')->where('code', 'g')->firstOrFail();

        // Store fish in grams, purchase in kg at KES 800/kg (= KES 0.80/g)
        $fish = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Tilapia Fillet',
            'sku' => 'FISH-01',
            'unit_of_measure' => 'g',
            'item_type' => ProductItemType::RAW_MATERIAL->value,
            'consumption_policy' => ConsumptionPolicy::OWN_STOCK->value,
            'base_unit_id' => $g->id,
            'cost_price' => 0.80,
            'selling_price' => 0.00,
            'reorder_level' => '250.5000',
            'track_stock' => true,
        ]);

        $inventory = app(InventoryService::class);
        $receipt = $inventory->receiveStock(
            product: $fish,
            shop: $shop,
            quantity: '10',
            user: $user,
            unitCost: '800.00',
            unitId: $kg->id,
        );

        $this->assertSame('10000.0000', $inventory->getStockDecimal($fish, $shop));
        $this->assertSame('10000.0000', (string) $receipt->quantity);
        $this->assertSame($kg->id, (int) $receipt->unit_id);
        $this->assertSame('10.0000', (string) $receipt->quantity_in_unit);
        $this->assertSame('8000.0000', (string) $receipt->cost_total);

        $stock = InventoryStock::withoutGlobalScopes()->where('shop_id', $shop->id)->where('product_id', $fish->id)->firstOrFail();
        $this->assertSame('0.8000', (string) $stock->avg_cost);
        $this->assertSame('250.5000', (string) $fish->fresh()->reorder_level);

        // Consume 250 g
        $issue = $inventory->adjustStock($fish, $shop, '-250', StockMovementType::SALE, $user, 'Kitchen portion', unitId: $g->id);
        $this->assertSame('9750.0000', $inventory->getStockDecimal($fish, $shop));
        $this->assertSame('200.0000', (string) $issue->cost_total);
    }

    public function test_classification_and_consumption_policy_remain_independent_and_backfill_is_conservative(): void
    {
        $tenant = Tenant::factory()->create(['industry' => 'hotel']);
        TenantContext::setTenant($tenant);

        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();
        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();

        $water = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Bottled Water',
            'sku' => 'WTR-1',
            'item_type' => ProductItemType::FINISHED_GOOD->value,
            'consumption_policy' => ConsumptionPolicy::OWN_STOCK->value,
            'base_unit_id' => $pcs->id,
            'track_stock' => true,
        ]);
        $stew = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Fish Stew',
            'sku' => 'STEW-1',
            'item_type' => ProductItemType::COMPOSITE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'base_unit_id' => $pcs->id,
            'track_stock' => false,
        ]);
        $oilChange = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Oil Change',
            'sku' => 'SVC-OIL',
            'item_type' => ProductItemType::SERVICE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'track_stock' => false,
        ]);
        $consultation = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Consultation',
            'sku' => 'SVC-CON',
            'item_type' => ProductItemType::SERVICE->value,
            'consumption_policy' => ConsumptionPolicy::NONE->value,
            'track_stock' => false,
        ]);

        // Ambiguous legacy non-tracked product without unit='service' becomes non_stock + none (not service)
        $ambiguous = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Legacy Voucher',
            'sku' => 'LEG-1',
            'unit_of_measure' => 'piece',
            'track_stock' => false,
        ]);

        $this->assertSame('finished_good', $water->item_type);
        $this->assertSame('own_stock', $water->consumption_policy);
        $this->assertSame('composite', $stew->item_type);
        $this->assertSame('recipe', $stew->consumption_policy);
        $this->assertSame('service', $oilChange->item_type);
        $this->assertSame('recipe', $oilChange->consumption_policy);
        $this->assertSame('service', $consultation->item_type);
        $this->assertSame('none', $consultation->consumption_policy);
        $this->assertSame('non_stock', $ambiguous->item_type);
        $this->assertSame('none', $ambiguous->consumption_policy);
        $this->assertNotNull($kg->id);
    }
}
