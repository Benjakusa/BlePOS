<?php

namespace Tests\Feature;

use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosBarcodeLookupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    /**
     * @param  list<string>  $permissionNames
     */
    private function createUser(Tenant $tenant, Shop $shop, array $permissionNames = ['pos.sale.create']): User
    {
        $role = TenantRole::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Cashier',
            'slug' => 'cashier-'.$tenant->id,
        ]);

        foreach ($permissionNames as $permissionName) {
            $permission = TenantPermission::query()->firstOrCreate(
                ['name' => $permissionName],
                ['group' => 'pos', 'description' => $permissionName],
            );
            $role->permissions()->attach($permission->id);
        }

        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id);

        return $user;
    }

    private function createCatalogProduct(
        Tenant $tenant,
        Category $category,
        array $productOverrides = [],
        array $catalogOverrides = [],
        ?Shop $stockShop = null,
        ?string $stockQty = null,
        string $reservedQty = '0.0000',
    ): Product {
        $product = Product::query()->create(array_merge([
            'tenant_id' => $tenant->id,
            'name' => 'Sample Product',
            'sku' => 'SKU-DEFAULT',
            'barcode' => '616000000001',
            'cost_price' => '50.00',
            'selling_price' => '100.00',
            'tax_rate' => '16.00',
            'tax_type' => 'inclusive',
            'track_stock' => true,
            'is_active' => true,
        ], $productOverrides));

        CatalogItem::query()->create(array_merge([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'category_id' => $category->id,
            'selling_price' => $product->selling_price,
            'tax_rate' => $product->tax_rate,
            'tax_type' => $product->tax_type,
            'is_active' => true,
        ], $catalogOverrides));

        if ($stockShop !== null && $stockQty !== null) {
            InventoryStock::query()->create([
                'tenant_id' => $tenant->id,
                'shop_id' => $stockShop->id,
                'product_id' => $product->id,
                'quantity' => $stockQty,
                'reserved_quantity' => $reservedQty,
                'avg_cost' => $product->cost_price,
            ]);
        }

        return $product;
    }

    public function test_pos_lookup_supports_barcode_sku_manual_search_category_and_failure_reasons(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);

        $shopA = Shop::factory()->create(['tenant_id' => $tenant->id, 'code' => 'SH-A']);
        $shopB = Shop::factory()->create(['tenant_id' => $tenant->id, 'code' => 'SH-B']);
        $user = $this->createUser($tenant, $shopA);

        $drinks = Category::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Beverages',
            'slug' => 'beverages',
        ]);
        $snacks = Category::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Snacks',
            'slug' => 'snacks',
        ]);

        $soda = $this->createCatalogProduct(
            tenant: $tenant,
            category: $drinks,
            productOverrides: [
                'name' => 'Sparkling Mango Soda',
                'sku' => 'DRK-MANGO-330',
                'barcode' => '616111000111',
                'selling_price' => '80.00',
            ],
            stockShop: $shopA,
            stockQty: '12.0000',
        );

        $chips = $this->createCatalogProduct(
            tenant: $tenant,
            category: $snacks,
            productOverrides: [
                'name' => 'Salted Cassava Chips',
                'sku' => 'SNK-CASSAVA-50',
                'barcode' => '616111000222',
                'selling_price' => '60.00',
            ],
            stockShop: $shopA,
            stockQty: '5.0000',
        );

        $outOfStock = $this->createCatalogProduct(
            tenant: $tenant,
            category: $snacks,
            productOverrides: [
                'name' => 'Roasted Peanuts',
                'sku' => 'SNK-PEANUT-100',
                'barcode' => '616111000333',
                'selling_price' => '50.00',
            ],
            stockShop: $shopA,
            stockQty: '2.0000',
            reservedQty: '2.0000',
        );

        // Inactive product must never be returned even if stock exists.
        $this->createCatalogProduct(
            tenant: $tenant,
            category: $snacks,
            productOverrides: [
                'name' => 'Discontinued Biscuit',
                'sku' => 'SNK-DISC-01',
                'barcode' => '616111000444',
                'is_active' => false,
            ],
            stockShop: $shopA,
            stockQty: '10.0000',
        );

        // 1. Exact barcode scan via ?code=
        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['code' => $soda->barcode, 'shop_id' => $shopA->id]))
            ->assertOk()
            ->assertJson([
                'found' => true,
                'product' => [
                    'id' => $soda->id,
                    'sku' => 'DRK-MANGO-330',
                    'barcode' => '616111000111',
                ],
            ]);

        // 2. Exact SKU scan (case-insensitive) via ?code= and ?barcode=
        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['code' => 'drk-mango-330', 'shop_id' => $shopA->id]))
            ->assertOk()
            ->assertJson([
                'found' => true,
                'product' => [
                    'id' => $soda->id,
                    'sku' => 'DRK-MANGO-330',
                ],
            ]);

        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['barcode' => 'SNK-CASSAVA-50', 'shop_id' => $shopA->id]))
            ->assertOk()
            ->assertJson([
                'found' => true,
                'product' => [
                    'id' => $chips->id,
                    'sku' => 'SNK-CASSAVA-50',
                ],
            ]);

        // 3. Manual search by name LIKE + category filter
        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['q' => 'Cassava', 'category_id' => $snacks->id, 'shop_id' => $shopA->id]))
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $chips->id);

        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['q' => 'Cassava', 'category_id' => $drinks->id, 'shop_id' => $shopA->id]))
            ->assertOk()
            ->assertJsonPath('found', false)
            ->assertJsonCount(0, 'products');

        // 4. Out-of-stock tracked product returns explicit out_of_stock reason
        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['code' => $outOfStock->barcode, 'shop_id' => $shopA->id]))
            ->assertOk()
            ->assertJson([
                'found' => false,
                'reason' => 'out_of_stock',
                'product_name' => 'Roasted Peanuts',
            ]);

        // 5. Inactive or unknown codes return not_found
        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['code' => '616111000444', 'shop_id' => $shopA->id]))
            ->assertOk()
            ->assertJson(['found' => false, 'reason' => 'not_found']);

        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['code' => 'UNKNOWN-999', 'shop_id' => $shopA->id]))
            ->assertOk()
            ->assertJson(['found' => false, 'reason' => 'not_found']);

        // 6. Shop isolation: user cannot query a shop they are not assigned to
        $this->actingAs($user, 'web')
            ->getJson(route('tenant.products.lookup', ['code' => $soda->barcode, 'shop_id' => $shopB->id]))
            ->assertForbidden();
    }

    public function test_pos_lookup_enforces_cross_tenant_and_branch_stock_isolation(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        TenantContext::setTenant($tenantA);
        $shopA = Shop::factory()->create(['tenant_id' => $tenantA->id, 'code' => 'TA-1']);
        $shopA2 = Shop::factory()->create(['tenant_id' => $tenantA->id, 'code' => 'TA-2']);
        $categoryA = Category::query()->create(['tenant_id' => $tenantA->id, 'name' => 'General', 'slug' => 'general-a']);
        $productA = $this->createCatalogProduct(
            tenant: $tenantA,
            category: $categoryA,
            productOverrides: [
                'name' => 'Tenant A Flour',
                'sku' => 'TA-FLOUR',
                'barcode' => '616999000111',
            ],
            stockShop: $shopA,
            stockQty: '10.0000',
        );
        $userA = $this->createUser($tenantA, $shopA);
        $userA->shops()->attach($shopA2->id);

        TenantContext::setTenant($tenantB);
        $shopB = Shop::factory()->create(['tenant_id' => $tenantB->id, 'code' => 'TB-1']);
        $userB = $this->createUser($tenantB, $shopB);

        // Tenant B user cannot look up Tenant A's barcode or SKU
        $this->actingAs($userB, 'web')
            ->getJson(route('tenant.products.lookup', ['code' => $productA->barcode, 'shop_id' => $shopB->id]))
            ->assertOk()
            ->assertJson(['found' => false, 'reason' => 'not_found']);

        // Tenant A's product has stock in shopA only, so scanning at shopA2 reports out_of_stock
        $this->actingAs($userA, 'web')
            ->getJson(route('tenant.products.lookup', ['code' => $productA->sku, 'shop_id' => $shopA2->id]))
            ->assertOk()
            ->assertJson([
                'found' => false,
                'reason' => 'out_of_stock',
                'product_name' => 'Tenant A Flour',
            ]);
    }
}
