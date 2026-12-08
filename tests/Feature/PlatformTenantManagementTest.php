<?php

namespace Tests\Feature;

use App\Models\IndustryTemplate;
use App\Models\Module;
use App\Models\Plan;
use App\Models\PlatformRole;
use App\Models\PlatformSession;
use App\Models\PlatformUser;
use App\Models\ProvisioningRun;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use Database\Seeders\ModuleCatalogueSeeder;
use Database\Seeders\PlatformRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformTenantManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformRoleSeeder::class);
    }

    private function createPlatformAdmin(string $roleSlug = 'platform-operations-administrator'): array
    {
        $user = PlatformUser::factory()->create(['mfa_confirmed_at' => now()]);
        $role = PlatformRole::query()->where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        $sessionId = Str::random(40);
        PlatformSession::create([
            'platform_user_id' => $user->id,
            'session_hash' => hash('sha256', $sessionId),
            'session_identifier' => $sessionId,
            'logged_in_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addHours(8),
        ]);

        return [$user, $sessionId];
    }

    private function submitTenantUpdate(Tenant $tenant, PlatformUser $admin, string $sessionId, array $overrides = [])
    {
        $payload = array_merge([
            'name' => $tenant->name,
            'trading_name' => $tenant->trading_name,
            'code' => $tenant->code,
            'slug' => $tenant->slug,
            'kra_pin' => $tenant->kra_pin,
            'registration_number' => $tenant->registration_number,
            'business_type' => $tenant->business_type,
            'industry' => $tenant->industry,
            'owner_name' => $tenant->owner_name,
            'owner_email' => $tenant->owner_email,
            'owner_phone' => $tenant->owner_phone,
            'country' => $tenant->country,
            'county' => $tenant->county,
            'city' => $tenant->city,
            'currency' => $tenant->currency,
            'timezone' => $tenant->timezone,
            'domain' => $tenant->primaryDomain()?->domain ?? $tenant->slug.'.sangopos.co.ke',
            'address' => $tenant->address,
        ], $overrides);

        return $this->actingAs($admin, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
                'platform_step_up_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->put(route('platform.tenants.update', $tenant), $payload);
    }

    public function test_platform_operator_can_list_and_filter_tenants(): void
    {
        [$admin, $sessionId] = $this->createPlatformAdmin();

        $activeTenant = Tenant::factory()->create(['name' => 'Active Pharmacy', 'status' => 'active']);
        $suspendedTenant = Tenant::factory()->create(['name' => 'Suspended Grocery', 'status' => 'suspended']);

        $response = $this->actingAs($admin, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->get(route('platform.tenants.index', ['status' => 'active']));

        $response->assertOk();
        $response->assertSee('Active Pharmacy');
        $response->assertDontSee('Suspended Grocery');
    }

    public function test_platform_operator_can_view_tenant_details(): void
    {
        [$admin, $sessionId] = $this->createPlatformAdmin();
        $tenant = Tenant::factory()->create(['name' => 'Downtown Supermarket']);

        $response = $this->actingAs($admin, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->get(route('platform.tenants.show', $tenant));

        $response->assertOk();
        $response->assertSee('Downtown Supermarket');
    }

    public function test_user_without_tenant_permission_cannot_view_tenants(): void
    {
        // Support agent has platform.tenants.view, but let's test a user with an empty custom role
        $user = PlatformUser::factory()->create(['mfa_confirmed_at' => now()]);
        $emptyRole = PlatformRole::create([
            'name' => 'Empty Role',
            'slug' => 'empty-role',
            'description' => 'No permissions',
        ]);
        $user->roles()->attach($emptyRole->id);

        $sessionId = Str::random(40);
        PlatformSession::create([
            'platform_user_id' => $user->id,
            'session_hash' => hash('sha256', $sessionId),
            'session_identifier' => $sessionId,
            'logged_in_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addHours(8),
        ]);

        $response = $this->actingAs($user, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->get(route('platform.tenants.index'));

        $response->assertForbidden();
    }

    public function test_platform_admin_can_suspend_and_reactivate_tenant_with_audit(): void
    {
        [$admin, $sessionId] = $this->createPlatformAdmin('super-administrator');
        $tenant = Tenant::factory()->create(['status' => 'active']);

        // 1. Suspend tenant
        $suspendResponse = $this->actingAs($admin, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
                'platform_step_up_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->post(route('platform.tenants.suspend', $tenant), [
                'reason' => 'Non-payment of subscription dues after grace period expired.',
            ]);

        $suspendResponse->assertRedirect();
        $this->assertEquals('suspended', $tenant->fresh()->status);
        $this->assertDatabaseHas('platform_audit_log', [
            'action' => 'platform.tenants.suspend',
            'target_id' => (string) $tenant->id,
        ]);

        // 2. Reactivate tenant
        $reactivateResponse = $this->actingAs($admin, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
                'platform_step_up_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->post(route('platform.tenants.reactivate', $tenant), [
                'reason' => 'Outstanding dues cleared and confirmed via M-Pesa.',
            ]);

        $reactivateResponse->assertRedirect();
        $this->assertEquals('active', $tenant->fresh()->status);
        $this->assertDatabaseHas('platform_audit_log', [
            'action' => 'platform.tenants.reactivate',
            'target_id' => (string) $tenant->id,
        ]);
    }

    public function test_platform_operator_can_retry_failed_provisioning_run(): void
    {
        [$admin, $sessionId] = $this->createPlatformAdmin();
        $tenant = Tenant::factory()->create(['status' => 'provisioning_failed']);

        $run = ProvisioningRun::create([
            'tenant_id' => $tenant->id,
            'run_identifier' => 'PRV-FAILED-01',
            'status' => 'failed',
            'current_step' => 2,
            'total_steps' => 30,
            'payload' => [
                'legal_name' => $tenant->name,
                'code' => $tenant->code,
                'owner_name' => $tenant->owner_name,
                'owner_email' => $tenant->owner_email,
                'domain' => 'retry-success.blepos.co.ke',
            ],
        ]);

        for ($i = 1; $i <= 30; $i++) {
            $run->steps()->create([
                'step_number' => $i,
                'name' => 'Step '.$i,
                'status' => $i === 1 ? 'completed' : ($i === 2 ? 'failed' : 'pending'),
            ]);
        }

        $response = $this->actingAs($admin, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
                'platform_step_up_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->post(route('platform.provisioning.retry', $run), [
                'reason' => 'Domain conflict resolved; triggering retry.',
            ]);

        $response->assertRedirect();
        $this->assertEquals('completed', $run->fresh()->status);
        $this->assertEquals('trial', $tenant->fresh()->status);
        $this->assertDatabaseHas('platform_audit_log', [
            'action' => 'platform.provisioning.retry',
            'target_id' => (string) $run->id,
        ]);
    }

    public function test_platform_onboarding_autogenerates_tenant_number_slug_and_domain(): void
    {
        $this->seed(ModuleCatalogueSeeder::class);
        [$admin, $sessionId] = $this->createPlatformAdmin('super-administrator');
        $existingTenant = Tenant::factory()->create(['code' => '998877']);
        $plan = Plan::query()->first() ?? Plan::query()->create([
            'name' => 'Starter Recurring',
            'code' => 'starter-test',
            'description' => 'Starter test plan',
            'monthly_price' => 2500,
            'annual_price' => 25000,
            'pricing_model' => 'recurring',
            'currency' => 'KES',
            'max_shops' => 5,
            'max_users' => 20,
            'max_registers' => 5,
            'is_active' => true,
        ]);
        $industry = IndustryTemplate::query()->where('is_active', true)->firstOrFail();
        $coreModule = Module::query()->where('is_active', true)->where('is_core', true)->firstOrFail();

        $createResponse = $this->actingAs($admin, 'platform')
            ->withSession(['platform_mfa_verified_at' => now()->timestamp])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->get(route('platform.tenants.create'));

        $createResponse->assertOk();
        $createResponse->assertSee('Generated Tenant Number');
        $createResponse->assertSee('Generated Tenant Domain');

        $storeResponse = $this->actingAs($admin, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
                'platform_step_up_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->post(route('platform.tenants.store'), [
                'legal_name' => 'Serena Lakeside Resort Ltd',
                'code' => $existingTenant->code, // Simulates a stale pre-filled autogenerated code
                'industry' => $industry->slug,
                'plan_code' => $plan->code,
                'owner_name' => 'Grace Wanjiku',
                'owner_email' => 'grace@serenalakeside.co.ke',
                'initial_shop_name' => 'Resort Main Branch',
                'initial_shop_code' => 'MAIN',
                'module_slugs' => [$coreModule->slug],
                'password' => 'StrongPass#2026!',
                'password_confirmation' => 'StrongPass#2026!',
            ]);

        $storeResponse->assertRedirect();

        $createdTenant = Tenant::query()->where('owner_email', 'grace@serenalakeside.co.ke')->firstOrFail();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $createdTenant->code);
        $this->assertNotSame($existingTenant->code, $createdTenant->code);
        $this->assertSame('serena-lakeside-resort-ltd', $createdTenant->slug);
        $this->assertSame('serena-lakeside-resort-ltd.sangopos.co.ke', $createdTenant->primaryDomain()?->domain);
    }

    public function test_platform_admin_sees_edit_buttons_and_can_update_tenant_onboarding_data(): void
    {
        $this->seed(ModuleCatalogueSeeder::class);
        [$admin, $sessionId] = $this->createPlatformAdmin('platform-operations-administrator');

        $tenant = Tenant::factory()->create([
            'name' => 'Old Bistro Name',
            'trading_name' => 'Old Bistro',
            'code' => '112233',
            'slug' => 'old-bistro',
            'industry' => 'restaurant',
            'owner_name' => 'Peter Kamau',
            'owner_email' => 'peter@oldbistro.co.ke',
            'owner_phone' => '+254700000111',
        ]);
        TenantDomain::query()->create([
            'tenant_id' => $tenant->id,
            'domain' => 'old-bistro.sangopos.co.ke',
            'is_primary' => true,
            'is_verified' => true,
        ]);
        $shop = Shop::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Old Main Branch',
            'code' => 'OLDMAIN',
        ]);
        $owner = User::factory()->forTenant($tenant)->create([
            'name' => 'Peter Kamau',
            'email' => 'peter@oldbistro.co.ke',
            'phone' => '+254700000111',
        ]);

        // Index and show pages both display Edit Tenant links
        $indexResponse = $this->actingAs($admin, 'platform')
            ->withSession(['platform_mfa_verified_at' => now()->timestamp])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->get(route('platform.tenants.index'));
        $indexResponse->assertOk();
        $indexResponse->assertSee(route('platform.tenants.edit', $tenant));

        $showResponse = $this->actingAs($admin, 'platform')
            ->withSession(['platform_mfa_verified_at' => now()->timestamp])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->get(route('platform.tenants.show', $tenant));
        $showResponse->assertOk();
        $showResponse->assertSee(route('platform.tenants.edit', $tenant));

        $editResponse = $this->actingAs($admin, 'platform')
            ->withSession(['platform_mfa_verified_at' => now()->timestamp])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->get(route('platform.tenants.edit', $tenant));
        $editResponse->assertOk();
        $editResponse->assertSee('Save Tenant Changes');
        $editResponse->assertSee('Old Main Branch');
        $editResponse->assertSee('value="restaurant"', false);
        $editResponse->assertSee('readonly', false);

        $updateResponse = $this->actingAs($admin, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
                'platform_step_up_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId)
            ->put(route('platform.tenants.update', $tenant), [
                'name' => 'New Horizon Hotel Ltd',
                'trading_name' => 'New Horizon Hotel',
                'code' => '445566',
                'slug' => 'new-horizon-hotel',
                'kra_pin' => 'P059876543Z',
                'registration_number' => 'PVT-2026-9988',
                'business_type' => 'hospitality',
                'industry' => 'restaurant',
                'owner_name' => 'Grace Wambui',
                'owner_email' => 'grace@newhorizon.co.ke',
                'owner_phone' => '+254711999888',
                'country' => 'KEN',
                'county' => 'Mombasa',
                'city' => 'Mombasa',
                'currency' => 'KES',
                'timezone' => 'Africa/Nairobi',
                'domain' => 'new-horizon-hotel.sangopos.co.ke',
                'address' => 'Nyali Beach Road',
                'shops' => [
                    $shop->id => [
                        'name' => 'Nyali Flagship Branch',
                        'code' => 'NYALI01',
                    ],
                ],
            ]);

        $updateResponse->assertRedirect(route('platform.tenants.show', $tenant));

        $tenant->refresh();
        $owner->refresh();
        $shop->refresh();

        $this->assertSame('New Horizon Hotel Ltd', $tenant->name);
        $this->assertSame('445566', $tenant->code);
        $this->assertSame('new-horizon-hotel', $tenant->slug);
        $this->assertSame('restaurant', $tenant->industry);
        $this->assertSame('new-horizon-hotel.sangopos.co.ke', $tenant->primaryDomain()?->domain);
        $this->assertSame('Grace Wambui', $owner->name);
        $this->assertSame('grace@newhorizon.co.ke', $owner->email);
        $this->assertSame('Nyali Flagship Branch', $shop->name);
        $this->assertSame('NYALI01', $shop->code);
    }

    public function test_partial_shop_code_update_rejects_a_code_used_by_an_existing_sibling(): void
    {
        [$admin, $sessionId] = $this->createPlatformAdmin();
        $tenant = Tenant::factory()->create(['industry' => 'restaurant']);
        $first = Shop::factory()->create(['tenant_id' => $tenant->id, 'code' => 'FRONT']);
        $second = Shop::factory()->create(['tenant_id' => $tenant->id, 'code' => 'BACK']);

        $response = $this->submitTenantUpdate($tenant, $admin, $sessionId, [
            'shops' => [$first->id => ['name' => $first->name, 'code' => 'BACK']],
        ]);

        $response->assertSessionHasErrors('shops');
        $this->assertSame('FRONT', $first->fresh()->code);
        $this->assertSame('BACK', $second->fresh()->code);
    }

    public function test_shop_codes_are_unique_case_insensitively_against_sibling_shops(): void
    {
        [$admin, $sessionId] = $this->createPlatformAdmin();
        $tenant = Tenant::factory()->create(['industry' => 'restaurant']);
        $first = Shop::factory()->create(['tenant_id' => $tenant->id, 'code' => 'FRONT']);
        Shop::factory()->create(['tenant_id' => $tenant->id, 'code' => 'BACK']);

        $response = $this->submitTenantUpdate($tenant, $admin, $sessionId, [
            'shops' => [$first->id => ['name' => $first->name, 'code' => 'back']],
        ]);

        $response->assertSessionHasErrors('shops');
        $this->assertSame('FRONT', $first->fresh()->code);
    }

    public function test_shop_codes_must_be_unique_within_a_partial_update_payload(): void
    {
        [$admin, $sessionId] = $this->createPlatformAdmin();
        $tenant = Tenant::factory()->create(['industry' => 'restaurant']);
        $first = Shop::factory()->create(['tenant_id' => $tenant->id, 'code' => 'FRONT']);
        $second = Shop::factory()->create(['tenant_id' => $tenant->id, 'code' => 'BACK']);

        $response = $this->submitTenantUpdate($tenant, $admin, $sessionId, [
            'shops' => [
                $first->id => ['name' => $first->name, 'code' => 'NEW'],
                $second->id => ['name' => $second->name, 'code' => 'new'],
            ],
        ]);

        $response->assertSessionHasErrors('shops');
        $this->assertSame('FRONT', $first->fresh()->code);
        $this->assertSame('BACK', $second->fresh()->code);
    }

    public function test_shop_code_can_be_unchanged_for_its_own_shop_and_is_normalized(): void
    {
        [$admin, $sessionId] = $this->createPlatformAdmin();
        $tenant = Tenant::factory()->create(['industry' => 'restaurant']);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id, 'code' => 'FRONT']);

        $response = $this->submitTenantUpdate($tenant, $admin, $sessionId, [
            'shops' => [$shop->id => ['name' => $shop->name, 'code' => 'front']],
        ]);

        $response->assertRedirect(route('platform.tenants.show', $tenant));
        $this->assertSame('FRONT', $shop->fresh()->code);
    }

    public function test_platform_tenant_edit_rejects_industry_changes(): void
    {
        [$admin, $sessionId] = $this->createPlatformAdmin();
        $tenant = Tenant::factory()->create(['industry' => 'restaurant']);

        $response = $this->submitTenantUpdate($tenant, $admin, $sessionId, ['industry' => 'hotel']);

        $response->assertSessionHasErrors('industry');
        $this->assertSame('restaurant', $tenant->fresh()->industry);
    }
}
