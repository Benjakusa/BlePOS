<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TenantStepUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_owner_is_redirected_to_step_up_when_unconfirmed(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'step-up-test-tenant',
            'owner_email' => 'owner@example.com',
        ]);
        $owner = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'owner@example.com',
            'password' => Hash::make('Secret123!'),
        ]);

        // Attempt a step-up protected action with expired/no step-up
        $response = $this->actingAs($owner, 'web')
            ->withSession(['tenant_step_up_at' => null])
            ->post(route('tenant.mpesa.store'), [
                'owner_type' => 'tenant',
                'environment' => 'sandbox',
                'shortcode' => '174379',
                'consumer_key' => 'key123',
                'consumer_secret' => 'secret123',
                'passkey' => 'passkey123',
            ]);

        $response->assertRedirect(route('tenant.step-up'));
    }

    public function test_tenant_owner_can_confirm_identity_and_is_redirected_with_input(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'step-up-test-tenant',
            'owner_email' => 'owner@example.com',
        ]);
        $owner = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'owner@example.com',
            'password' => Hash::make('Secret123!'),
            'totp_secret' => null,
            'mfa_confirmed_at' => null,
        ]);

        $createUrl = route('tenant.mpesa.create');

        $this->actingAs($owner, 'web')
            ->from($createUrl)
            ->withSession(['tenant_step_up_at' => null])
            ->post(route('tenant.mpesa.store'), [
                'owner_type' => 'tenant',
                'environment' => 'sandbox',
                'shortcode' => '174379',
                'consumer_key' => 'key123',
            ])
            ->assertRedirect(route('tenant.step-up'));

        // Confirm step up
        $confirmResponse = $this->actingAs($owner, 'web')
            ->post(route('tenant.step-up.store'), [
                'password' => 'Secret123!',
            ]);

        $confirmResponse->assertRedirect($createUrl);
        $confirmResponse->assertSessionHas('_old_input.shortcode', '174379');
        $this->assertNotNull(session('tenant_step_up_at'));
    }

    public function test_staff_with_sensitive_permissions_must_also_complete_step_up(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'step-up-test-tenant-2',
            'owner_email' => 'owner2@example.com',
        ]);
        $cashier = User::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => 'cashier@example.com',
            'password' => Hash::make('Secret123!'),
        ]);
        $role = TenantRole::create(['tenant_id' => $tenant->id, 'name' => 'Reports Manager', 'slug' => 'reports-manager']);
        $permission = TenantPermission::firstOrCreate(
            ['name' => 'reports.sales.view'],
            ['group' => 'Reports', 'description' => 'View reports.'],
        );
        $role->permissions()->attach($permission->id);
        $cashier->roles()->attach($role->id);

        $this->assertFalse($cashier->isTenantOwner());
        $this->actingAs($cashier, 'web')
            ->withSession(['tenant_step_up_at' => null])
            ->post(route('tenant.analytics.export'), ['export_type' => 'sales'])
            ->assertRedirect(route('tenant.step-up'));
    }

    public function test_sensitive_tenant_routes_have_step_up_middleware(): void
    {
        foreach ([
            'tenant.analytics.export',
            'tenant.roles.destroy',
            'tenant.categories.destroy',
            'tenant.products.destroy',
            'tenant.mpesa.store',
            'tenant.mpesa.update',
            'tenant.mpesa.destroy',
            'tenant.pos.void',
            'tenant.tables.destroy',
            'tenant.subscription.pay',
        ] as $routeName) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Expected route {$routeName} to exist.");
            $this->assertContains('tenant.step-up', $route->gatherMiddleware(), "Expected {$routeName} to require step-up.");
        }
    }
}
