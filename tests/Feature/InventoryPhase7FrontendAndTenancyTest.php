<?php

namespace Tests\Feature;

use App\Enums\ConsumptionPolicy;
use App\Enums\ProductItemType;
use App\Models\CatalogItem;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\Register;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\RecipeService;
use App\Services\SaleService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryPhase7FrontendAndTenancyTest extends TestCase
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

    public function test_retail_product_form_stays_clean_while_hotel_shows_classification_and_recipes(): void
    {
        [$retailTenant, , $retailUser] = $this->bootstrapTenant('retail');
        $retailResp = $this->actingAs($retailUser, 'web')->get(route('tenant.inventory.products.create'));
        $retailResp->assertOk();
        $retailResp->assertDontSee('Inventory consumption policy');

        [$hotelTenant, $hotelShop, $hotelUser] = $this->bootstrapTenant('hotel');
        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $hotelResp = $this->actingAs($hotelUser, 'web')->get(route('tenant.inventory.products.create'));
        $hotelResp->assertOk();
        $hotelResp->assertSee('Inventory consumption policy');
        $hotelResp->assertSee('Item classification');

        // Creating a composite recipe product redirects to recipe creation
        $storeResp = $this->actingAs($hotelUser, 'web')->post(route('tenant.inventory.products.store'), [
            'name' => 'Fish Stew',
            'sku' => 'HTL-STEW-UI',
            'base_unit_id' => $pcs->id,
            'unit_of_measure' => 'pcs',
            'item_type' => ProductItemType::COMPOSITE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'cost_price' => 0,
            'selling_price' => 450,
            'reorder_level' => 0,
            'track_stock' => 0,
        ]);
        $stew = Product::withoutGlobalScopes()->where('tenant_id', $hotelTenant->id)->where('sku', 'HTL-STEW-UI')->firstOrFail();
        $storeResp->assertRedirect(route('tenant.inventory.recipes.create', ['product_id' => $stew->id]));
        $this->assertFalse($stew->track_stock);
        $this->assertSame('recipe', $stew->consumption_policy);
    }

    public function test_recipe_crud_cost_preview_versioning_and_availability_ui(): void
    {
        [$tenant, $shop, $user] = $this->bootstrapTenant('hotel');
        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $g = Unit::whereNull('tenant_id')->where('code', 'g')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $fish = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Nile Perch',
            'sku' => 'ING-PERCH',
            'item_type' => ProductItemType::RAW_MATERIAL->value,
            'consumption_policy' => ConsumptionPolicy::OWN_STOCK->value,
            'base_unit_id' => $kg->id,
            'cost_price' => 800,
            'track_stock' => true,
        ]);
        app(InventoryService::class)->receiveStock($fish, $shop, '2', $user, unitCost: '800');

        $stew = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Perch Stew',
            'sku' => 'MENU-PERCH',
            'item_type' => ProductItemType::COMPOSITE->value,
            'consumption_policy' => ConsumptionPolicy::RECIPE->value,
            'base_unit_id' => $pcs->id,
            'selling_price' => 450,
            'track_stock' => false,
        ]);
        CatalogItem::create([
            'tenant_id' => $tenant->id,
            'product_id' => $stew->id,
            'selling_price' => 450,
            'tax_rate' => 0,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);

        // Cost preview JSON endpoint
        $this->actingAs($user, 'web')
            ->postJson(route('tenant.inventory.recipes.preview-cost'), [
                'product_id' => $stew->id,
                'output_quantity' => 1,
                'lines' => [
                    ['component_product_id' => $fish->id, 'quantity' => 250, 'unit_id' => $g->id, 'wastage_percent' => 0],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('unit_cost', '200.00')
            ->assertJsonPath('gross_profit', '250.00');

        // Store recipe via HTTP
        $this->actingAs($user, 'web')->post(route('tenant.inventory.recipes.store'), [
            'product_id' => $stew->id,
            'name' => 'Perch Stew Standard',
            'recipe_type' => 'recipe',
            'output_quantity' => 1,
            'output_unit_id' => $pcs->id,
            'is_default' => 1,
            'activate' => 1,
            'lines' => [
                ['component_product_id' => $fish->id, 'quantity' => 250, 'unit_id' => $g->id, 'wastage_percent' => 0],
            ],
        ])->assertRedirect();

        $recipe = Recipe::withoutGlobalScopes()->where('product_id', $stew->id)->firstOrFail();

        // Recipe show & index pages render costing and 8 available servings (2 kg / 250 g = 8)
        $this->actingAs($user, 'web')
            ->get(route('tenant.inventory.recipes.show', ['recipe' => $recipe, 'shop_id' => $shop->id]))
            ->assertOk()
            ->assertSee('Perch Stew Standard')
            ->assertSee('200.00')
            ->assertSee('Nile Perch');

        $this->actingAs($user, 'web')
            ->get(route('tenant.inventory.recipes.index', ['shop_id' => $shop->id]))
            ->assertOk()
            ->assertSee('Perch Stew Standard')
            ->assertSee('Limit: Nile Perch');

        // Inventory index shows 8 servings & limiting ingredient + weighted avg cost
        $this->actingAs($user, 'web')
            ->get(route('tenant.inventory.index', ['shop_id' => $shop->id]))
            ->assertOk()
            ->assertSee('8 servings')
            ->assertSee('Limited by Nile Perch')
            ->assertSee('800.00');

        // POS Lookup shows available_quantity = 8 and limiting_ingredient = Nile Perch
        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['shop_id' => $shop->id, 'q' => 'Perch Stew']))
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('products.0.available_quantity', 8)
            ->assertJsonPath('products.0.limiting_ingredient.name', 'Nile Perch');

        // Create v2 via edit/versions endpoint -> v1 becomes superseded
        $this->actingAs($user, 'web')
            ->get(route('tenant.inventory.recipes.edit', $recipe))
            ->assertOk();

        $this->actingAs($user, 'web')
            ->post(route('tenant.inventory.recipes.versions.store', $recipe), [
                'output_quantity' => 1,
                'output_unit_id' => $pcs->id,
                'activate' => 1,
                'lines' => [
                    ['component_product_id' => $fish->id, 'quantity' => 500, 'unit_id' => $g->id, 'wastage_percent' => 0],
                ],
            ])
            ->assertRedirect(route('tenant.inventory.recipes.show', $recipe));

        TenantContext::setTenant($tenant);
        $this->assertSame(2, (int) $recipe->fresh()->activeVersion->version_number);

        // POS Lookup now reflects v2 -> 2 kg / 500 g = 4 servings
        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['shop_id' => $shop->id, 'q' => 'Perch Stew']))
            ->assertOk()
            ->assertJsonPath('products.0.available_quantity', 4);
    }

    public function test_tenant_cannot_access_or_use_another_tenants_recipes(): void
    {
        [$tenantA, $shopA, $userA] = $this->bootstrapTenant('hotel');
        [$tenantB, $shopB, $userB] = $this->bootstrapTenant('hotel');

        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();
        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();

        TenantContext::setTenant($tenantB);
        $ingB = Product::create(['tenant_id' => $tenantB->id, 'name' => 'Tenant B Meat', 'sku' => 'TB-MEAT', 'base_unit_id' => $kg->id, 'track_stock' => true]);
        $dishB = Product::create(['tenant_id' => $tenantB->id, 'name' => 'Tenant B Dish', 'sku' => 'TB-DISH', 'base_unit_id' => $pcs->id, 'item_type' => 'composite', 'consumption_policy' => 'recipe', 'track_stock' => false]);
        $recipeB = app(RecipeService::class)->createRecipe($dishB, ['name' => 'Secret Recipe B', 'activate' => true], [
            ['component_product_id' => $ingB->id, 'quantity' => 1, 'unit_id' => $kg->id],
        ], $userB);

        TenantContext::setTenant($tenantA);
        $this->actingAs($userA, 'web')->get(route('tenant.inventory.recipes.show', $recipeB))->assertNotFound();
        $this->actingAs($userA, 'web')->get(route('tenant.inventory.recipes.edit', $recipeB))->assertNotFound();
    }

    public function test_movements_ledger_supports_movement_group_filter_and_shows_cost_snapshot(): void
    {
        [$tenant, $shop, $user] = $this->bootstrapTenant('retail');
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Reg 1', 'code' => 'R1']);
        $prod = Product::create(['tenant_id' => $tenant->id, 'name' => 'Mineral Water', 'sku' => 'MW-1', 'cost_price' => 40, 'selling_price' => 80, 'track_stock' => true]);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $prod->id, 'selling_price' => 80, 'tax_rate' => 0, 'tax_type' => 'inclusive', 'is_active' => true]);

        app(InventoryService::class)->receiveStock($prod, $shop, 10, $user, unitCost: 40);
        $sale = app(SaleService::class)->createSale($shop, $register, $user, [['product_id' => $prod->id, 'quantity' => 2]], [['method' => 'cash', 'amount' => 160]], idempotencyKey: 'ui-mov-01');
        $groupId = $sale->items()->firstOrFail()->movement_group_id;

        $this->actingAs($user, 'web')
            ->get(route('tenant.inventory.movements', ['movement_group_id' => $groupId]))
            ->assertOk()
            ->assertSee('Mineral Water')
            ->assertSee('80.00');
    }

    /** @return array{0: Tenant, 1: Shop, 2: User} */
    private function bootstrapTenant(string $industry): array
    {
        $tenant = Tenant::factory()->create(['industry' => $industry]);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        ShopContext::setShop($shop);

        $role = TenantRole::create(['tenant_id' => $tenant->id, 'name' => 'Manager', 'slug' => 'mgr-'.uniqid()]);
        foreach (['inventory.view', 'inventory.receive', 'inventory.adjust', 'catalog.products.manage', 'pos.sale.create', 'shops.all.manage'] as $permName) {
            $perm = TenantPermission::firstOrCreate(['name' => $permName], ['group' => 'inventory', 'description' => $permName]);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id);

        return [$tenant, $shop, $user];
    }
}
