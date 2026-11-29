<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\User;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndustryDashboardAndNavigationScopingTest extends TestCase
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

    private function createTenantUser(string $industry, array $permissionNames = []): array
    {
        $tenant = Tenant::factory()->create([
            'status' => 'active',
            'industry' => $industry,
            'owner_email' => 'owner-'.$industry.'@sango.test',
            'owner_name' => 'Owner '.ucfirst($industry),
        ]);

        $shop = Shop::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => ucfirst($industry).' Main Hub',
            'code' => strtoupper(substr($industry, 0, 3)).'-01',
        ]);

        $role = TenantRole::create([
            'tenant_id' => $tenant->id,
            'name' => 'Administrator',
            'slug' => 'admin-'.$industry,
        ]);

        foreach ($permissionNames as $permName) {
            $perm = TenantPermission::firstOrCreate(
                ['name' => $permName],
                ['group' => 'general', 'description' => $permName]
            );
            $role->permissions()->attach($perm->id);
        }

        $user = User::factory()->forTenant($tenant)->create([
            'email' => $tenant->owner_email,
        ]);
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id, ['is_primary' => true]);

        return [$tenant, $shop, $user];
    }

    public function test_gym_tenant_dashboard_and_navigation_excludes_retail_links(): void
    {
        $gymPermissions = [
            'pos.sale.create',
            'pos.sales.view',
            'gym.view',
            'gym.checkin.manage',
            'gym.member.manage',
            'gym.subscription.manage',
            'gym.class.manage',
            'gym.trainer.manage',
            // Even if staff happens to have catalog/inventory/shifts permissions, the industry blueprint must hide retail
            'catalog.products.manage',
            'catalog.categories.manage',
            'inventory.view',
            'inventory.receive',
            'shifts.manage',
            'shifts.view',
        ];

        [$tenant, $shop, $user] = $this->createTenantUser('gym-fitness', $gymPermissions);

        $response = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->get(route('tenant.dashboard'));

        $response->assertOk();

        // 1. Must see Gym Quick Business Operations
        $response->assertSee('Member Check-in');
        $response->assertSee('Members Roster');
        $response->assertSee('Membership Plans');
        $response->assertSee('Fitness Classes');
        $response->assertSee('Trainers');
        $response->assertSee('Front Desk Terminal');

        // 2. Must NOT see retail links in Quick Business Operations
        $response->assertDontSee('>Open New Shift<', false);
        $response->assertDontSee('>Add Product<', false);
        $response->assertDontSee('>Receive Delivery<', false);
        $response->assertDontSee('>Stock Movements Audit<', false);

        // 3. Must NOT see retail catalog or inventory in navigation
        $response->assertDontSee(route('tenant.products.index'));
        $response->assertDontSee(route('tenant.categories.index'));
        $response->assertDontSee(route('tenant.inventory.index'));
        $response->assertDontSee(route('tenant.inventory.receive'));
        $response->assertDontSee(route('tenant.inventory.movements'));

        // 4. Must see Gym vertical links in sidebar
        $response->assertSee(route('tenant.gym.index'));
        $response->assertSee(route('tenant.gym.checkin'));
        $response->assertSee(route('tenant.gym.members'));
        $response->assertSee(route('tenant.gym.plans'));
        $response->assertSee(route('tenant.gym.subscriptions'));
        $response->assertSee(route('tenant.gym.classes'));
        $response->assertSee(route('tenant.gym.trainers'));
    }

    public function test_fleet_tenant_dashboard_and_navigation_excludes_retail_links(): void
    {
        $fleetPermissions = [
            'pos.sale.create',
            'pos.sales.view',
            'fleet.view',
            'fleet.booking.manage',
            'fleet.vehicle.manage',
            'fleet.maintenance.manage',
            'catalog.products.manage',
            'inventory.view',
            'inventory.receive',
            'shifts.manage',
            'shifts.view',
        ];

        [$tenant, $shop, $user] = $this->createTenantUser('car-hire-fleet', $fleetPermissions);

        $response = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->get(route('tenant.dashboard'));

        $response->assertOk();

        // 1. Must see Fleet Quick Operations
        $response->assertSee('New Booking');
        $response->assertSee('Fleet Bookings');
        $response->assertSee('Fleet Terminal');
        $response->assertSee('Drivers Roster');
        $response->assertSee('Maintenance Log');

        // 2. Must NOT see retail operations
        $response->assertDontSee('>Open New Shift<', false);
        $response->assertDontSee('>Add Product<', false);
        $response->assertDontSee('>Receive Delivery<', false);
        $response->assertDontSee('>Stock Movements Audit<', false);

        // 3. Must NOT see retail catalog or inventory in navigation
        $response->assertDontSee(route('tenant.products.index'));
        $response->assertDontSee(route('tenant.categories.index'));
        $response->assertDontSee(route('tenant.inventory.index'));
        $response->assertDontSee(route('tenant.inventory.receive'));

        // 4. Must see Fleet vertical links in sidebar
        $response->assertSee(route('tenant.fleet.index'));
        $response->assertSee(route('tenant.fleet.bookings'));
        $response->assertSee(route('tenant.fleet.vehicles'));
        $response->assertSee(route('tenant.fleet.drivers'));
        $response->assertSee(route('tenant.fleet.maintenance'));
    }

    public function test_retail_tenant_shows_retail_quick_operations_and_navigation(): void
    {
        $retailPermissions = [
            'pos.sale.create',
            'pos.sales.view',
            'catalog.products.manage',
            'catalog.categories.manage',
            'inventory.view',
            'inventory.receive',
            'shifts.manage',
            'shifts.view',
        ];

        [$tenant, $shop, $user] = $this->createTenantUser('retail', $retailPermissions);

        $response = $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id])
            ->get(route('tenant.dashboard'));

        $response->assertOk();

        // 1. Retail operations visible
        $response->assertSee('POS Checkout');
        $response->assertSee('Open New Shift');
        $response->assertSee('Add Product');
        $response->assertSee('Receive Delivery');
        $response->assertSee('Stock Movements Audit');

        // 2. Navigation has Catalog and Inventory
        $response->assertSee(route('tenant.products.index'));
        $response->assertSee(route('tenant.categories.index'));
        $response->assertSee(route('tenant.inventory.index'));
        $response->assertSee(route('tenant.inventory.receive'));

        // 3. Must NOT see Gym or Fleet verticals
        $response->assertDontSee(route('tenant.gym.index'));
        $response->assertDontSee(route('tenant.fleet.index'));
    }
}
