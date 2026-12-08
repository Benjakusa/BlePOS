<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\User;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DiningTableBulkCreationTest extends TestCase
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

    /** @return array{0: Tenant, 1: Shop, 2: User} */
    private function createHospitalityManager(string $industry): array
    {
        $tenant = Tenant::factory()->create([
            'industry' => $industry,
            'business_type' => $industry === 'hotel' ? 'hospitality' : $industry,
        ]);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Main Dining Hall']);

        $role = TenantRole::create([
            'tenant_id' => $tenant->id,
            'name' => 'Manager',
            'slug' => 'manager',
        ]);

        foreach (['pos.sale.create', 'users.manage'] as $permissionName) {
            $permission = TenantPermission::firstOrCreate(
                ['name' => $permissionName],
                ['group' => 'operations', 'description' => $permissionName],
            );
            $role->permissions()->attach($permission->id);
        }

        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id, ['is_primary' => true]);

        return [$tenant, $shop, $user];
    }

    public function test_restaurant_creates_multiple_sequentially_numbered_tables_from_one_to_max(): void
    {
        [$tenant, $shop, $user] = $this->createHospitalityManager('restaurant');

        $indexResponse = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'shop_id' => $shop->id])
            ->get(route('tenant.tables.index'));

        $indexResponse->assertOk();
        $indexResponse->assertSee('Floor Plan &amp; Table Management', false);
        $indexResponse->assertSee('aria-label="Floor Plan & Tables"', false);
        $indexResponse->assertSee('Create Numbered Tables');

        $firstBatchResponse = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'shop_id' => $shop->id])
            ->post(route('tenant.tables.store'), [
                'shop_id' => $shop->id,
                'number_of_tables' => 5,
                'tables' => [
                    1 => ['seating_capacity' => 2, 'color' => '#15803d'],
                    2 => ['seating_capacity' => 4, 'color' => '#2563eb'],
                    3 => ['seating_capacity' => 6, 'color' => '#dc2626'],
                    4 => ['seating_capacity' => 4, 'color' => '#d97706'],
                    5 => ['seating_capacity' => 8, 'color' => '#7c3aed'],
                ],
                'zone' => 'Main Dining',
                'status' => 'available',
            ]);

        $firstBatchResponse->assertRedirect(route('tenant.tables.index'));
        $firstBatchResponse->assertSessionHas('success', 'Added 5 table(s), numbered 1 through 5.');

        TenantContext::setTenant($tenant);
        $tables = DiningTable::query()->where('shop_id', $shop->id)->orderBy('code')->get();
        $this->assertCount(5, $tables);
        $this->assertSame(['Table 1', 'Table 2', 'Table 3', 'Table 4', 'Table 5'], $tables->pluck('name')->all());
        $this->assertSame(['T-000001', 'T-000002', 'T-000003', 'T-000004', 'T-000005'], $tables->pluck('code')->all());
        $this->assertSame([2, 4, 6, 4, 8], $tables->pluck('seating_capacity')->all());

        // Second batch continues sequentially without colliding with 1..5
        $secondBatchResponse = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'shop_id' => $shop->id])
            ->post(route('tenant.tables.store'), [
                'shop_id' => $shop->id,
                'number_of_tables' => 3,
                'tables' => [
                    1 => ['seating_capacity' => 4, 'color' => '#15803d'],
                    2 => ['seating_capacity' => 4, 'color' => '#15803d'],
                    3 => ['seating_capacity' => 6, 'color' => '#15803d'],
                ],
                'zone' => 'VIP Lounge',
                'status' => 'available',
            ]);

        $secondBatchResponse->assertRedirect(route('tenant.tables.index'));
        $secondBatchResponse->assertSessionHas('success', 'Added 3 table(s), numbered 6 through 8.');

        TenantContext::setTenant($tenant);
        $allTables = DiningTable::query()->where('shop_id', $shop->id)->orderBy('code')->get();
        $this->assertCount(8, $allTables);
        $this->assertSame('Table 6', $allTables[5]->name);
        $this->assertSame('Table 8', $allTables[7]->name);
    }

    public function test_hotel_supports_bulk_table_creation_with_default_table_options(): void
    {
        [$tenant, $shop, $user] = $this->createHospitalityManager('hotel');

        $indexResponse = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'shop_id' => $shop->id])
            ->get(route('tenant.tables.index'));

        $indexResponse->assertOk();
        $indexResponse->assertSee('Floor Plan &amp; Table Management', false);
        $indexResponse->assertSee('aria-label="Floor Plan & Tables"', false);

        $response = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'shop_id' => $shop->id])
            ->post(route('tenant.tables.store'), [
                'shop_id' => $shop->id,
                'number_of_tables' => 4,
                'seating_capacity' => 6,
                'color' => '#2563eb',
                'zone' => 'Terrace & Garden',
                'status' => 'available',
            ]);

        $response->assertRedirect(route('tenant.tables.index'));
        $response->assertSessionHas('success', 'Added 4 table(s), numbered 1 through 4.');

        TenantContext::setTenant($tenant);
        $tables = DiningTable::query()->where('shop_id', $shop->id)->orderBy('code')->get();
        $this->assertCount(4, $tables);
        $this->assertSame(['Table 1', 'Table 2', 'Table 3', 'Table 4'], $tables->pluck('name')->all());
        $this->assertSame(['T-000001', 'T-000002', 'T-000003', 'T-000004'], $tables->pluck('code')->all());
        $this->assertSame(['#2563EB', '#2563EB', '#2563EB', '#2563EB'], $tables->pluck('color')->all());
    }
}
