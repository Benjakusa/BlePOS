<?php

namespace Tests\Feature;

use App\Enums\ConsumptionPolicy;
use App\Enums\ProductItemType;
use App\Models\CatalogItem;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\RecipeService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryPhase3RecipeEngineTest extends TestCase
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

    public function test_create_fish_stew_recipe_convert_units_and_calculate_costing(): void
    {
        $tenant = Tenant::factory()->create(['industry' => 'hotel']);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $user = User::factory()->forTenant($tenant)->create();

        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $g = Unit::whereNull('tenant_id')->where('code', 'g')->firstOrFail();
        $l = Unit::whereNull('tenant_id')->where('code', 'l')->firstOrFail();
        $ml = Unit::whereNull('tenant_id')->where('code', 'ml')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $inventory = app(InventoryService::class);
        $recipes = app(RecipeService::class);

        $fish = $this->ingredient($tenant->id, 'Fish', 'ING-FISH', $kg->id, '800.00');
        $oil = $this->ingredient($tenant->id, 'Cooking Oil', 'ING-OIL', $l->id, '300.00');
        $tomatoes = $this->ingredient($tenant->id, 'Tomatoes', 'ING-TOM', $kg->id, '120.00');
        $onions = $this->ingredient($tenant->id, 'Onions', 'ING-ONI', $kg->id, '100.00');
        $spices = $this->ingredient($tenant->id, 'Spices', 'ING-SPC', $kg->id, '1000.00');
        $salt = $this->ingredient($tenant->id, 'Salt', 'ING-SLT', $kg->id, '50.00');

        $inventory->receiveStock($fish, $shop, '10', $user, unitCost: '800.00');
        $inventory->receiveStock($oil, $shop, '5', $user, unitCost: '300.00');
        $inventory->receiveStock($tomatoes, $shop, '5', $user, unitCost: '120.00');
        $inventory->receiveStock($onions, $shop, '3', $user, unitCost: '100.00');
        $inventory->receiveStock($spices, $shop, '1', $user, unitCost: '1000.00');
        $inventory->receiveStock($salt, $shop, '1', $user, unitCost: '50.00');

        $fishStew = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Fish Stew',
            'sku' => 'MENU-STEW',
            'item_type' => ProductItemType::COMPOSITE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'base_unit_id' => $pcs->id,
            'selling_price' => 450.00,
            'track_stock' => false,
        ]);
        CatalogItem::create([
            'tenant_id' => $tenant->id,
            'product_id' => $fishStew->id,
            'selling_price' => 450.00,
            'tax_rate' => 0.00,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);

        $recipe = $recipes->createRecipe($fishStew, [
            'name' => 'Fish Stew Standard',
            'output_quantity' => 1,
            'output_unit_id' => $pcs->id,
            'activate' => true,
        ], [
            ['component_product_id' => $fish->id, 'quantity' => 250, 'unit_id' => $g->id],
            ['component_product_id' => $oil->id, 'quantity' => 30, 'unit_id' => $ml->id],
            ['component_product_id' => $tomatoes->id, 'quantity' => 100, 'unit_id' => $g->id],
            ['component_product_id' => $onions->id, 'quantity' => 50, 'unit_id' => $g->id],
            ['component_product_id' => $spices->id, 'quantity' => 10, 'unit_id' => $g->id],
            ['component_product_id' => $salt->id, 'quantity' => 5, 'unit_id' => $g->id],
        ], $user);

        // Cost per serving:
        // Fish: 0.250 * 800 = 200.00
        // Oil:  0.030 * 300 = 9.00
        // Tom:  0.100 * 120 = 12.00
        // Oni:  0.050 * 100 = 5.00
        // Spc:  0.010 * 1000 = 10.00
        // Slt:  0.005 * 50 = 0.25
        // Total = 236.25
        $breakdown1 = $recipes->calculateRequirements($recipe->activeVersion, 1, $shop);
        $this->assertSame('236.25', $breakdown1['total_cost']);
        $this->assertSame('450.00', $breakdown1['selling_price']);
        $this->assertSame('213.75', $breakdown1['gross_profit']);
        $this->assertSame('52.50', $breakdown1['ingredient_cost_percentage']);

        // 4 servings check:
        $breakdown4 = $recipes->calculateRequirements($recipe->activeVersion, 4, $shop);
        $byProd = collect($breakdown4['aggregated_components'])->keyBy('component_product_id');
        $this->assertSame('1.0000', $byProd[$fish->id]['base_quantity']);
        $this->assertSame('0.1200', $byProd[$oil->id]['base_quantity']);
        $this->assertSame('0.4000', $byProd[$tomatoes->id]['base_quantity']);
        $this->assertSame('0.2000', $byProd[$onions->id]['base_quantity']);
        $this->assertSame('0.0400', $byProd[$spices->id]['base_quantity']);
        $this->assertSame('0.0200', $byProd[$salt->id]['base_quantity']);
        $this->assertSame('945.00', $breakdown4['total_cost']);

        // Available servings: Fish = 10/0.25 = 40, Oil = 5/0.03 = 166, Tom = 5/0.1 = 50, Oni = 3/0.05 = 60...
        // Limiting ingredient is Fish (40 servings).
        $availabilityProduct = Product::query()
            ->with([
                'defaultRecipe.activeVersion.lines.componentProduct.baseUnit',
                'defaultRecipe.activeVersion.lines.unit',
            ])
            ->findOrFail($fishStew->id);
        $costStockQueries = [];
        DB::listen(function ($query) use (&$costStockQueries): void {
            if (str_contains(strtolower($query->sql), 'inventory_stocks')) {
                $costStockQueries[] = $query->sql;
            }
        });
        $recipes->calculateRequirements(
            $availabilityProduct->defaultRecipe->activeVersion,
            '1',
            $shop,
            includeOptional: false,
            includeCosts: true,
        );
        $this->assertCount(6, $costStockQueries, 'The costed recipe path reads stock once per component.');

        $stockQueries = [];
        DB::listen(function ($query) use (&$stockQueries): void {
            if (str_contains(strtolower($query->sql), 'inventory_stocks')) {
                $stockQueries[] = $query->sql;
            }
        });
        $availability = $recipes->calculateAvailableServings($availabilityProduct, $shop);
        $this->assertSame(40, $availability['available_servings']);
        $this->assertSame($fish->id, $availability['limiting_ingredient']['product_id']);
        $this->assertCount(1, $stockQueries, 'Availability should read component stock in one query and skip per-component cost queries.');
    }

    public function test_recipe_wastage_yield_and_version_immutability(): void
    {
        $tenant = Tenant::factory()->create(['industry' => 'restaurant']);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $user = User::factory()->forTenant($tenant)->create();

        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $g = Unit::whereNull('tenant_id')->where('code', 'g')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $potato = $this->ingredient($tenant->id, 'Potatoes', 'POT-01', $kg->id, '100.00');
        app(InventoryService::class)->receiveStock($potato, $shop, '10', $user, unitCost: '100.00');

        $fries = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Chips Portion',
            'sku' => 'MENU-CHIPS',
            'item_type' => ProductItemType::COMPOSITE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'base_unit_id' => $pcs->id,
            'selling_price' => 150.00,
            'track_stock' => false,
        ]);

        $recipes = app(RecipeService::class);
        // Yield = 2 portions per batch; 500g potatoes + 20% peeling wastage = 600g per 2 portions = 300g per portion
        $recipe = $recipes->createRecipe($fries, [
            'name' => 'Chips Batch',
            'output_quantity' => 2,
            'output_unit_id' => $pcs->id,
            'activate' => true,
        ], [
            ['component_product_id' => $potato->id, 'quantity' => 500, 'unit_id' => $g->id, 'wastage_percent' => 20],
        ], $user);

        $v1 = $recipe->activeVersion;
        $req1 = $recipes->calculateRequirements($v1, 1, $shop);
        $this->assertSame('0.3000', $req1['aggregated_components'][0]['base_quantity']);
        $this->assertSame('30.00', $req1['total_cost']);

        // Activated version is immutable
        try {
            $v1->update(['output_quantity' => 5]);
            $this->fail('Expected DomainException on mutating activated RecipeVersion.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('activated recipe version', strtolower($e->getMessage()));
        }

        try {
            RecipeLine::create([
                'tenant_id' => $tenant->id,
                'recipe_version_id' => $v1->id,
                'component_product_id' => $potato->id,
                'quantity' => 100,
                'unit_id' => $g->id,
            ]);
            $this->fail('Expected DomainException on adding line to activated RecipeVersion.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('activated recipe version', strtolower($e->getMessage()));
        }

        // Create and activate v2 (reduced portion to 250g net with 0% wastage for 1 portion)
        $v2 = $recipes->createVersion($recipe, ['output_quantity' => 1], [
            ['component_product_id' => $potato->id, 'quantity' => 250, 'unit_id' => $g->id, 'wastage_percent' => 0],
        ], $user, activate: true);

        $this->assertSame(2, (int) $v2->version_number);
        $this->assertSame('superseded', $v1->fresh()->status);
        $this->assertSame('active', $v2->fresh()->status);
        $this->assertSame($v2->id, $recipe->fresh()->active_version_id);
        // Old version lines preserved intact
        $this->assertSame('500.0000', (string) $v1->lines()->firstOrFail()->quantity);
    }

    public function test_circular_recipes_invalid_units_and_cross_tenant_components_are_rejected(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        TenantContext::setTenant($tenantA);

        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $ml = Unit::whereNull('tenant_id')->where('code', 'ml')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $prodA = Product::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Sauce A',
            'sku' => 'SAUCE-A',
            'item_type' => ProductItemType::COMPOSITE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'base_unit_id' => $kg->id,
            'track_stock' => false,
        ]);
        $prodB = Product::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Dish B',
            'sku' => 'DISH-B',
            'item_type' => ProductItemType::COMPOSITE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'base_unit_id' => $pcs->id,
            'track_stock' => false,
        ]);
        $prodOtherTenant = Product::create([
            'tenant_id' => $tenantB->id,
            'name' => 'Secret Spice B',
            'sku' => 'TB-SPC',
            'base_unit_id' => $kg->id,
            'track_stock' => true,
        ]);

        $recipes = app(RecipeService::class);

        // 1. Self-reference A -> A
        try {
            $recipes->createRecipe($prodA, ['name' => 'Self'], [
                ['component_product_id' => $prodA->id, 'quantity' => 1, 'unit_id' => $kg->id],
            ]);
            $this->fail('Expected self-reference rejection.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('itself', strtolower(implode(' ', $e->validator->errors()->all())));
        }

        // 2. Transitive cycle: Dish B uses Sauce A; now Sauce A cannot use Dish B
        $recipes->createRecipe($prodB, ['name' => 'B uses A', 'activate' => true], [
            ['component_product_id' => $prodA->id, 'quantity' => 0.2, 'unit_id' => $kg->id],
        ]);
        try {
            $recipes->createRecipe($prodA, ['name' => 'A uses B'], [
                ['component_product_id' => $prodB->id, 'quantity' => 1, 'unit_id' => $pcs->id],
            ]);
            $this->fail('Expected circular recipe rejection.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('circular', strtolower(implode(' ', $e->validator->errors()->all())));
        }

        // 3. Invalid cross-dimensional unit (ml on kg product)
        $flour = $this->ingredient($tenantA->id, 'Wheat Flour', 'FLR-A', $kg->id, '80');
        try {
            $recipes->createRecipe($prodA, ['name' => 'Bad Unit'], [
                ['component_product_id' => $flour->id, 'quantity' => 100, 'unit_id' => $ml->id],
            ]);
            $this->fail('Expected incompatible unit rejection.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('unit', strtolower(implode(' ', $e->validator->errors()->all())));
        }

        // 4. Cross-tenant component reference
        try {
            $recipes->createRecipe($prodA, ['name' => 'Cross Tenant'], [
                ['component_product_id' => $prodOtherTenant->id, 'quantity' => 1, 'unit_id' => $kg->id],
            ]);
            $this->fail('Expected cross-tenant component rejection.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('does not belong', strtolower(implode(' ', $e->validator->errors()->all())));
        }
    }

    private function ingredient(int $tenantId, string $name, string $sku, int $baseUnitId, string $cost): Product
    {
        return Product::create([
            'tenant_id' => $tenantId,
            'name' => $name,
            'sku' => $sku,
            'item_type' => ProductItemType::RAW_MATERIAL->value,
            'consumption_policy' => ConsumptionPolicy::OWN_STOCK->value,
            'base_unit_id' => $baseUnitId,
            'cost_price' => $cost,
            'track_stock' => true,
        ]);
    }
}
