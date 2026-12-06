<?php

namespace Tests\Feature;

use App\Enums\ConsumptionPolicy;
use App\Enums\ProductItemType;
use App\Enums\StockMovementType;
use App\Models\CatalogItem;
use App\Models\GarageCustomer;
use App\Models\GarageJobCard;
use App\Models\GaragePart;
use App\Models\GarageVehicle;
use App\Models\Module;
use App\Models\PrintJob;
use App\Models\PrintQuote;
use App\Models\Product;
use App\Models\Register;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\TenantModuleEntitlement;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\Printing\PrintJobService;
use App\Services\RecipeService;
use App\Services\SaleService;
use App\Services\ShopContext;
use App\Services\TenantCapabilities;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryPhase6ServiceConsumptionAndCapabilitiesTest extends TestCase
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

    public function test_tenant_capabilities_resolve_defaults_entitlements_and_hybrid_overrides(): void
    {
        $caps = app(TenantCapabilities::class);

        $hotel = Tenant::factory()->create(['industry' => 'hotel']);
        $this->assertTrue($caps->allows($hotel, TenantCapabilities::RECIPES));
        $this->assertTrue($caps->allows($hotel, TenantCapabilities::DIRECT_SALES));
        $this->assertTrue($caps->allows($hotel, TenantCapabilities::SERVICE_CONSUMPTION));
        $this->assertFalse($caps->allows($hotel, TenantCapabilities::NEGATIVE_STOCK));

        // Retail can enable recipes + service consumption via tenant settings without changing industry
        $retail = Tenant::factory()->create([
            'industry' => 'retail',
            'settings' => [
                'capabilities' => [
                    TenantCapabilities::RECIPES => true,
                    TenantCapabilities::SERVICE_CONSUMPTION => true,
                ],
            ],
        ]);
        $this->assertTrue($caps->allows($retail, TenantCapabilities::DIRECT_SALES));
        $this->assertTrue($caps->allows($retail, TenantCapabilities::RECIPES));
        $this->assertTrue($caps->allows($retail, TenantCapabilities::SERVICE_CONSUMPTION));

        // Module entitlement grants capabilities (e.g. mod-pharmacy -> batch & expiry tracking)
        $hybrid = Tenant::factory()->create(['industry' => 'retail']);
        $pharmModule = Module::create([
            'slug' => 'mod-pharmacy',
            'name' => 'Pharmacy',
            'category' => 'Industry',
            'dependencies' => [],
            'is_active' => true,
        ]);
        TenantModuleEntitlement::create([
            'tenant_id' => $hybrid->id,
            'module_id' => $pharmModule->id,
            'status' => 'enabled',
            'enabled_at' => now(),
        ]);
        $this->assertTrue($caps->allows($hybrid, TenantCapabilities::BATCH_TRACKING));
        $this->assertTrue($caps->allows($hybrid, TenantCapabilities::EXPIRY_TRACKING));

        // Industry aliases work consistently
        $garageAlias = Tenant::factory()->create(['industry' => 'garage']);
        $this->assertTrue($caps->allows($garageAlias, TenantCapabilities::SERVICE_CONSUMPTION));
    }

    public function test_garage_job_card_consumes_service_recipe_and_direct_parts_via_shared_engine(): void
    {
        $tenant = Tenant::factory()->create(['industry' => 'auto-garage']);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        ShopContext::setShop($shop);

        $role = TenantRole::create(['tenant_id' => $tenant->id, 'name' => 'Advisor', 'slug' => 'advisor']);
        foreach (['garage.view', 'garage.job.manage', 'garage.part.manage'] as $permName) {
            $perm = TenantPermission::firstOrCreate(['name' => $permName], ['group' => 'garage', 'description' => $permName]);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id);

        $l = Unit::whereNull('tenant_id')->where('code', 'l')->firstOrFail();
        $ml = Unit::whereNull('tenant_id')->where('code', 'ml')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $inventory = app(InventoryService::class);
        $recipes = app(RecipeService::class);

        $engineOil = Product::create([
            'tenant_id' => $tenant->id,
            'name' => '5W30 Engine Oil',
            'sku' => 'GAR-OIL',
            'item_type' => ProductItemType::RAW_MATERIAL->value,
            'consumption_policy' => ConsumptionPolicy::OWN_STOCK->value,
            'base_unit_id' => $l->id,
            'cost_price' => 800,
            'track_stock' => true,
        ]);
        $oilFilter = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Oil Filter',
            'sku' => 'GAR-FLT',
            'item_type' => ProductItemType::RAW_MATERIAL->value,
            'consumption_policy' => ConsumptionPolicy::OWN_STOCK->value,
            'base_unit_id' => $pcs->id,
            'cost_price' => 600,
            'track_stock' => true,
        ]);
        $cleaner = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Engine Degreaser',
            'sku' => 'GAR-CLN',
            'item_type' => ProductItemType::RAW_MATERIAL->value,
            'consumption_policy' => ConsumptionPolicy::OWN_STOCK->value,
            'base_unit_id' => $l->id,
            'cost_price' => 400,
            'track_stock' => true,
        ]);

        $inventory->receiveStock($engineOil, $shop, '20', $user, unitCost: '800');
        $inventory->receiveStock($oilFilter, $shop, '10', $user, unitCost: '600');
        $inventory->receiveStock($cleaner, $shop, '5', $user, unitCost: '400');

        GaragePart::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'inventory_product_id' => $oilFilter->id,
            'name' => 'Oil Filter',
            'sku' => 'GAR-FLT',
            'reorder_level' => 2,
            'cost_price' => 600,
            'selling_price' => 900,
        ]);

        $oilChangeService = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Full Oil Change Service',
            'sku' => 'GAR-SVC-OIL',
            'item_type' => ProductItemType::SERVICE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'base_unit_id' => $pcs->id,
            'selling_price' => 6500,
            'track_stock' => false,
        ]);

        $recipes->createRecipe($oilChangeService, ['name' => 'Oil Change Standard', 'output_quantity' => 1, 'output_unit_id' => $pcs->id, 'activate' => true], [
            ['component_product_id' => $engineOil->id, 'quantity' => 4, 'unit_id' => $l->id],
            ['component_product_id' => $oilFilter->id, 'quantity' => 1, 'unit_id' => $pcs->id],
            ['component_product_id' => $cleaner->id, 'quantity' => 500, 'unit_id' => $ml->id],
        ], $user);

        $customer = GarageCustomer::create(['name' => 'John Driver', 'phone' => '0711000111']);
        $vehicle = GarageVehicle::create(['customer_id' => $customer->id, 'plate' => 'KDA 100B', 'make' => 'Subaru', 'model' => 'Forester']);
        $jobCard = GarageJobCard::create([
            'vehicle_id' => $vehicle->id,
            'customer_id' => $customer->id,
            'job_number' => 'JC-OIL-01',
            'status' => 'in_progress',
            'received_at' => now(),
        ]);

        // Execute service consumption with Idempotency-Key twice -> deducted once!
        $this->actingAs($user, 'web')
            ->withHeader('Idempotency-Key', 'garage-oil-01')
            ->post(route('tenant.garage.parts.consume', $jobCard), [
                'product_id' => $oilChangeService->id,
                'quantity_used' => 1,
            ])
            ->assertRedirect();

        $this->actingAs($user, 'web')
            ->withHeader('Idempotency-Key', 'garage-oil-01')
            ->post(route('tenant.garage.parts.consume', $jobCard), [
                'product_id' => $oilChangeService->id,
                'quantity_used' => 1,
            ])
            ->assertRedirect();

        $this->assertSame('16.0000', $inventory->getStockDecimal($engineOil, $shop));
        $this->assertSame('9.0000', $inventory->getStockDecimal($oilFilter, $shop));
        $this->assertSame('4.5000', $inventory->getStockDecimal($cleaner, $shop));

        $movements = StockMovement::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', GarageJobCard::class)
            ->where('reference_id', (string) $jobCard->id)
            ->where('type', StockMovementType::INTERNAL_USE->value)
            ->get();
        $this->assertCount(3, $movements);
        $this->assertSame(1, $movements->pluck('movement_group_id')->unique()->count());
    }

    public function test_printing_service_consumes_and_restores_materials_with_unit_conversion_and_grouping(): void
    {
        $tenant = Tenant::factory()->create(['industry' => 'printing-branding']);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        ShopContext::setShop($shop);
        $user = User::factory()->forTenant($tenant)->create();

        $l = Unit::whereNull('tenant_id')->where('code', 'l')->firstOrFail();
        $ml = Unit::whereNull('tenant_id')->where('code', 'ml')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $inventory = app(InventoryService::class);
        $paper = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'A3 Glossy Sheets',
            'sku' => 'PRT-A3',
            'base_unit_id' => $pcs->id,
            'cost_price' => 20,
            'track_stock' => true,
        ]);
        $ink = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Cyan Ink',
            'sku' => 'PRT-INK-C',
            'base_unit_id' => $l->id,
            'cost_price' => 2000,
            'track_stock' => true,
        ]);

        $inventory->receiveStock($paper, $shop, '100', $user, unitCost: '20');
        $inventory->receiveStock($ink, $shop, '2', $user, unitCost: '2000');

        $job = PrintJob::create([
            'customer_name' => 'Print Client',
            'customer_phone' => '0722000222',
            'title' => 'Brochures',
            'status' => PrintJob::STATUS_APPROVED,
            'quoted_total' => 500000,
            'deposit_required' => 100000,
            'deposit_paid' => 100000,
            'balance_due' => 400000,
            'total_amount' => 5000,
            'deposit_amount' => 1000,
        ]);
        PrintQuote::create([
            'job_id' => $job->id,
            'version' => 1,
            'subtotal' => 5000,
            'total' => 5000,
            'is_accepted' => true,
            'accepted_at' => now(),
        ]);

        $printService = app(PrintJobService::class);
        $printService->startProduction($job, [
            ['inventory_item_id' => $paper->id, 'quantity_used' => 50, 'wastage' => 5, 'unit_id' => $pcs->id],
            ['inventory_item_id' => $ink->id, 'quantity_used' => 250, 'wastage' => 0, 'unit_id' => $ml->id],
        ], $user);

        $this->assertSame('45.0000', $inventory->getStockDecimal($paper, $shop));
        $this->assertSame('1.7500', $inventory->getStockDecimal($ink, $shop));

        $movements = StockMovement::withoutGlobalScopes()
            ->where('reference_type', PrintJob::class)
            ->where('reference_id', (string) $job->id)
            ->get();
        $this->assertCount(2, $movements);
        $this->assertSame(1, $movements->pluck('movement_group_id')->unique()->count());

        // Cancel job -> restores exact 55 sheets and 0.2500 L ink
        $printService->cancel($job, 'Client cancelled print run', 0, $user);
        $this->assertSame('100.0000', $inventory->getStockDecimal($paper, $shop));
        $this->assertSame('2.0000', $inventory->getStockDecimal($ink, $shop));

        $this->artisan('inventory:verify-ledger', ['--tenant' => $tenant->id])->assertExitCode(0);
    }

    public function test_salon_service_recipe_and_zero_stock_service_work_in_same_pos_checkout(): void
    {
        $tenant = Tenant::factory()->create(['industry' => 'salon']);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        ShopContext::setShop($shop);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Desk 1', 'code' => 'SL1']);
        $stylist = User::factory()->forTenant($tenant)->create();

        $l = Unit::whereNull('tenant_id')->where('code', 'l')->firstOrFail();
        $ml = Unit::whereNull('tenant_id')->where('code', 'ml')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $inventory = app(InventoryService::class);
        $recipes = app(RecipeService::class);
        $saleService = app(SaleService::class);

        $cream = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Treatment Cream',
            'sku' => 'SLN-CRM',
            'item_type' => ProductItemType::RAW_MATERIAL->value,
            'consumption_policy' => ConsumptionPolicy::OWN_STOCK->value,
            'base_unit_id' => $l->id,
            'cost_price' => 1500,
            'track_stock' => true,
        ]);
        $inventory->receiveStock($cream, $shop, '2', $stylist, unitCost: '1500');

        $hairTreatment = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Keratin Hair Treatment',
            'sku' => 'SLN-TRT',
            'item_type' => ProductItemType::SERVICE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'base_unit_id' => $pcs->id,
            'selling_price' => 2500,
            'track_stock' => false,
        ]);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $hairTreatment->id, 'selling_price' => 2500, 'tax_rate' => 0, 'tax_type' => 'inclusive', 'is_active' => true]);
        $recipes->createRecipe($hairTreatment, ['name' => 'Treatment Dose', 'output_quantity' => 1, 'output_unit_id' => $pcs->id, 'activate' => true], [
            ['component_product_id' => $cream->id, 'quantity' => 100, 'unit_id' => $ml->id],
        ], $stylist);

        $haircut = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Dry Haircut',
            'sku' => 'SLN-CUT',
            'item_type' => ProductItemType::SERVICE->value,
            'consumption_policy' => ConsumptionPolicy::NONE->value,
            'base_unit_id' => $pcs->id,
            'selling_price' => 800,
            'track_stock' => false,
        ]);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $haircut->id, 'selling_price' => 800, 'tax_rate' => 0, 'tax_type' => 'inclusive', 'is_active' => true]);

        $sale = $saleService->createSale(
            shop: $shop,
            register: $register,
            user: $stylist,
            items: [
                ['product_id' => $hairTreatment->id, 'quantity' => 1],
                ['product_id' => $haircut->id, 'quantity' => 1],
            ],
            payments: [['method' => 'cash', 'amount' => 3300]],
            idempotencyKey: 'salon-svc-001'
        );

        $this->assertSame('completed', $sale->status);
        $this->assertSame('1.9000', $inventory->getStockDecimal($cream, $shop));
    }
}
