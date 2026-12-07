<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CatalogItem;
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

class TenantCatalogTest extends TestCase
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

    private function createTenantUserWithPermissions(Tenant $tenant, array $permissionNames): User
    {
        $role = TenantRole::create([
            'tenant_id' => $tenant->id,
            'name' => 'Manager',
            'slug' => 'manager',
        ]);

        foreach ($permissionNames as $permName) {
            $perm = TenantPermission::firstOrCreate([
                'name' => $permName,
            ], [
                'group' => 'catalog',
                'description' => $permName,
            ]);
            $role->permissions()->attach($perm->id);
        }

        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    public function test_tenant_user_can_view_and_create_categories(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);

        $user = $this->createTenantUserWithPermissions($tenant, ['catalog.categories.manage']);

        $response = $this->actingAs($user)->get(route('tenant.categories.index'));
        $response->assertOk();
        $response->assertSee('Categories');

        $storeResponse = $this->actingAs($user)->post(route('tenant.categories.store'), [
            'name' => 'Beverages & Soft Drinks',
            'slug' => 'beverages',
            'description' => 'Cold drinks and sodas',
            'sort_order' => 1,
            'is_active' => 1,
        ]);

        $storeResponse->assertRedirect(route('tenant.categories.index'));
        $this->assertDatabaseHas('categories', [
            'tenant_id' => $tenant->id,
            'name' => 'Beverages & Soft Drinks',
            'slug' => 'beverages',
        ]);
    }

    public function test_tenant_cannot_see_or_modify_other_tenant_categories(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        TenantContext::setTenant($tenantA);
        $userA = $this->createTenantUserWithPermissions($tenantA, ['catalog.categories.manage']);

        TenantContext::setTenant($tenantB);
        $categoryB = Category::create([
            'tenant_id' => $tenantB->id,
            'name' => 'Tenant B Secret Category',
            'slug' => 'tenant-b-secret',
        ]);

        TenantContext::setTenant($tenantA);
        $response = $this->actingAs($userA)->get(route('tenant.categories.index'));
        $response->assertOk();
        $response->assertDontSee('Tenant B Secret Category');

        // Attempt to edit Category B as User A should result in 404 (due to TenantScope) or 403
        $editResponse = $this->actingAs($userA)->get(route('tenant.categories.edit', $categoryB));
        $this->assertTrue(in_array($editResponse->status(), [403, 404]));
    }

    public function test_catalogue_rejects_an_inventory_product_owned_by_another_tenant(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        TenantContext::setTenant($tenantA);
        $userA = $this->createTenantUserWithPermissions($tenantA, ['catalog.products.manage']);

        TenantContext::setTenant($tenantB);
        $productB = Product::create([
            'tenant_id' => $tenantB->id,
            'name' => 'Tenant B Private Stock',
            'sku' => 'TENANT-B-STOCK',
            'cost_price' => 100,
            'selling_price' => 150,
            'track_stock' => true,
        ]);

        TenantContext::setTenant($tenantA);
        $response = $this->actingAs($userA)->post(route('tenant.products.store'), [
            'product_id' => $productB->id,
            'selling_price' => 150,
            'tax_rate' => 16,
            'tax_type' => 'inclusive',
            'is_active' => 1,
            'etims_item_class_code' => '99010000',
            'etims_item_type_code' => '2',
        ]);

        $response->assertSessionHasErrors('product_id');
        $this->assertDatabaseMissing('catalog_items', ['tenant_id' => $tenantA->id, 'product_id' => $productB->id]);
    }

    public function test_tenant_user_can_create_and_lookup_products(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);

        $user = $this->createTenantUserWithPermissions($tenant, [
            'catalog.products.manage',
            'catalog.categories.manage',
            'inventory.receive',
        ]);

        $category = Category::create([
            'tenant_id' => $tenant->id,
            'name' => 'Grain & Flour',
            'slug' => 'grain-flour',
        ]);

        $storeResponse = $this->actingAs($user)->post(route('tenant.inventory.products.store'), [
            'name' => 'Pembe Maize Flour 2kg',
            'sku' => 'PEMBE-2KG',
            'barcode' => '616110123456',
            'category_id' => $category->id,
            'cost_price' => 170.00,
            'selling_price' => 210.00,
            'tax_rate' => 16.00,
            'track_stock' => 1,
        ]);

        $storeResponse->assertRedirect(route('tenant.inventory.index'));
        $this->assertDatabaseHas('products', [
            'tenant_id' => $tenant->id,
            'sku' => 'PEMBE-2KG',
            'barcode' => '616110123456',
        ]);

        // Tracked products must have available stock before the POS can find them.
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $user->shops()->attach($shop->id);
        TenantContext::setTenant($tenant);
        InventoryStock::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'product_id' => Product::query()->where('sku', 'PEMBE-2KG')->value('id'),
            'quantity' => 10,
        ]);

        $unlistedLookup = $this->actingAs($user)->getJson(route('tenant.products.lookup', [
            'barcode' => '616110123456', 'shop_id' => $shop->id,
        ]));
        $unlistedLookup->assertOk()->assertJson(['found' => false]);

        $inventoryProductId = Product::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('sku', 'PEMBE-2KG')->value('id');
        $catalogueResponse = $this->actingAs($user)->post(route('tenant.products.store'), [
            'product_id' => $inventoryProductId,
            'category_id' => $category->id,
            'selling_price' => 215,
            'tax_rate' => 16,
            'tax_type' => 'inclusive',
            'is_active' => 1,
            'etims_item_class_code' => '99010000',
            'etims_item_type_code' => '2',
        ]);
        $catalogueResponse->assertRedirect(route('tenant.products.index'));
        $this->assertDatabaseHas('catalog_items', [
            'tenant_id' => $tenant->id,
            'product_id' => $inventoryProductId,
            'selling_price' => '215.00',
        ]);

        // Test barcode lookup endpoint for POS checkout
        $lookupResponse = $this->actingAs($user)->get(route('tenant.products.lookup', [
            'barcode' => '616110123456',
            'shop_id' => $shop->id,
        ]));

        $lookupResponse->assertOk();
        $lookupResponse->assertJson([
            'found' => true,
            'product' => [
                'name' => 'Pembe Maize Flour 2kg',
                'sku' => 'PEMBE-2KG',
                'selling_price' => '215.00',
            ],
        ]);
    }
}
