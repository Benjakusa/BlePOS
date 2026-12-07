<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\TenantAuditIssue;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\User;
use App\Notifications\WorkspaceAlert;
use App\Services\InventoryService;
use App\Services\TenantAuditIssueActionRegistry;
use App\Services\TenantAuditIssueService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantInventoryAuditIssueTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_movement_check_creates_an_issue_for_a_balance_mismatch(): void
    {
        [$tenant, $shop, $user, $product] = $this->makeWorkspace(['inventory.view', 'inventory.adjust', 'users.manage']);
        $inventory = app(InventoryService::class);
        $inventory->receiveStock($product, $shop, '15', $user, 'Opening count');
        InventoryStock::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('product_id', $product->id)->update(['quantity' => '20.0000']);

        $inventory->adjustStock($product, $shop, '-1', 'damage', $user, 'Damaged unit');

        $issue = TenantAuditIssue::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('inventory.quantity_mismatch', $issue->rule_key);
        $this->assertSame('19.0000', $issue->evidence['stock_quantity']);
        $this->assertSame('14.0000', $issue->evidence['ledger_quantity']);
        $this->assertSame('open', $issue->status);
    }

    public function test_repeated_detection_groups_one_issue_and_reopens_a_resolved_issue(): void
    {
        [$tenant, $shop] = $this->makeWorkspace(['inventory.view']);
        $service = app(TenantAuditIssueService::class);
        $evidence = ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => 55, 'kind' => 'quantity_mismatch', 'stock_quantity' => '20.0000', 'ledger_quantity' => '15.0000'];

        $first = $service->reportInventoryDiscrepancy($evidence, 'inventory.quantity_mismatch', 'Stock mismatch', 'Count needs review.');
        $second = $service->reportInventoryDiscrepancy($evidence, 'inventory.quantity_mismatch', 'Stock mismatch', 'Count needs review.');
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, TenantAuditIssue::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());

        $first->forceFill(['status' => 'resolved'])->save();
        $reopened = $service->reportInventoryDiscrepancy($evidence, 'inventory.quantity_mismatch', 'Stock mismatch', 'Count needs review.');

        $this->assertSame('open', $reopened->fresh()->status);
        $this->assertTrue($reopened->events()->where('event_name', 'reopened')->exists());
    }

    public function test_audit_notifications_are_sent_to_tenant_administrators_only(): void
    {
        [$tenant, $shop, $admin] = $this->makeWorkspace(['inventory.view', 'users.manage']);
        $staff = $this->makeUserWithPermissions($tenant, $shop, ['inventory.view']);
        $issue = app(TenantAuditIssueService::class)->reportInventoryDiscrepancy([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => 120,
            'kind' => 'quantity_mismatch', 'stock_quantity' => '4.0000', 'ledger_quantity' => '2.0000',
        ], 'inventory.quantity_mismatch', 'Stock mismatch', 'Review the count.');

        app(TenantAuditIssueService::class)->notifyAdministratorsOfIssue($issue);

        Notification::assertSentTo($admin, WorkspaceAlert::class);
        Notification::assertNotSentTo($staff, WorkspaceAlert::class);
    }

    public function test_notification_poll_exposes_new_audit_alerts_for_the_live_in_app_popup(): void
    {
        [$tenant, $shop, $admin] = $this->makeWorkspace(['inventory.view', 'users.manage']);
        $notificationId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $notificationId,
            'type' => WorkspaceAlert::class,
            'notifiable_type' => User::class,
            'notifiable_id' => $admin->id,
            'data' => json_encode([
                'title' => 'Stock balance needs review',
                'message' => 'The stock balance does not match the movement history.',
                'url' => route('tenant.audit-issues.show', 321).'#resolution',
                'kind' => 'audit_issue',
                'severity' => 'high',
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)->withSession(['active_shop_id' => $shop->id])
            ->getJson(route('tenant.notifications.poll'))
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('popups.0.kind', 'audit_issue')
            ->assertJsonPath('popups.0.title', 'Stock balance needs review');

        $this->actingAs($admin)->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.notifications.read', $notificationId))
            ->assertRedirect(route('tenant.audit-issues.show', 321).'#resolution');
    }

    public function test_scheduled_reconciliation_promotes_verifier_findings_to_tenant_issues(): void
    {
        [$tenant, $shop, $user, $product] = $this->makeWorkspace(['inventory.view', 'users.manage']);
        app(InventoryService::class)->receiveStock($product, $shop, '15', $user, 'Opening count');
        InventoryStock::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('product_id', $product->id)->update(['quantity' => '20.0000']);

        $exitCode = Artisan::call('audit:reconcile-inventory', ['--tenant' => $tenant->id]);
        $this->assertSame(0, $exitCode, Artisan::output());

        $this->assertDatabaseHas('tenant_audit_issues', [
            'tenant_id' => $tenant->id,
            'rule_key' => 'inventory.quantity_mismatch',
            'status' => 'open',
        ]);

        InventoryStock::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('product_id', $product->id)->update(['quantity' => '15.0000']);
        $exitCode = Artisan::call('audit:reconcile-inventory', ['--tenant' => $tenant->id]);
        $this->assertSame(0, $exitCode, Artisan::output());
        $issue = TenantAuditIssue::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('resolved', $issue->status);
        $this->assertTrue($issue->events()->where('event_name', 'verified_resolved')->exists());
    }

    public function test_issue_routes_cannot_expose_another_tenant(): void
    {
        [$tenantA, $shopA, $userA] = $this->makeWorkspace(['inventory.view', 'users.manage']);
        $tenantB = Tenant::factory()->create(['industry' => 'retail', 'status' => 'active']);
        $shopB = Shop::factory()->create(['tenant_id' => $tenantB->id]);
        $foreignIssue = app(TenantAuditIssueService::class)->reportInventoryDiscrepancy([
            'tenant_id' => $tenantB->id, 'shop_id' => $shopB->id, 'product_id' => 987,
            'kind' => 'quantity_mismatch', 'stock_quantity' => '3.0000', 'ledger_quantity' => '1.0000',
        ], 'inventory.quantity_mismatch', 'Foreign issue', 'Must not be visible.');

        $this->actingAs($userA)->withSession(['active_shop_id' => $shopA->id])
            ->get(route('tenant.audit-issues.show', $foreignIssue))
            ->assertNotFound();
    }

    public function test_audit_dashboard_and_resolution_are_restricted_to_tenant_administrators(): void
    {
        [$tenant, $shop, $admin, $product] = $this->makeWorkspace(['inventory.view', 'users.manage']);
        $staff = $this->makeUserWithPermissions($tenant, $shop, ['inventory.view']);
        $issue = app(TenantAuditIssueService::class)->reportInventoryDiscrepancy([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id,
            'kind' => 'quantity_mismatch', 'stock_quantity' => '4.0000', 'ledger_quantity' => '2.0000',
        ], 'inventory.quantity_mismatch', 'Stock mismatch', 'Review the count.');

        $this->actingAs($admin)->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.audit-issues.show', $issue))->assertOk();
        $this->actingAs($staff)->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.audit-issues.index'))->assertForbidden();
        $this->actingAs($staff)->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.audit-issues.investigate', $issue), ['note' => 'I checked the shelf.'])->assertForbidden();

        $notificationId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $notificationId, 'type' => WorkspaceAlert::class, 'notifiable_type' => User::class,
            'notifiable_id' => $staff->id, 'data' => json_encode([
                'title' => 'Stock warning', 'message' => 'Audit finding', 'url' => route('tenant.audit-issues.show', $issue),
                'kind' => 'audit_issue', 'severity' => 'high',
            ], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($staff)->withSession(['active_shop_id' => $shop->id])
            ->getJson(route('tenant.notifications.poll'))->assertOk()->assertJsonPath('unread_count', 0)->assertJsonCount(0, 'popups');
        $this->actingAs($staff)->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.notifications.read', $notificationId))->assertForbidden();
    }

    public function test_supported_audit_rules_have_registered_investigation_actions(): void
    {
        [$tenant, $shop] = $this->makeWorkspace(['inventory.view', 'users.manage']);
        $issue = app(TenantAuditIssueService::class)->reportInventoryDiscrepancy([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => 123,
        ], 'inventory.quantity_mismatch', 'Stock mismatch', 'Review the count.');
        $registry = app(TenantAuditIssueActionRegistry::class);

        foreach ([
            'inventory.quantity_mismatch', 'inventory.missing_stock_row',
            'inventory.movement_math_mismatch', 'inventory.chain_gap',
            'inventory.reservation_mismatch', 'inventory.duplicate_void_movement',
            'inventory.missing_sale_movement', 'cash.shift_variance',
        ] as $ruleKey) {
            $action = $registry->for($issue->forceFill(['rule_key' => $ruleKey]));
            $this->assertTrue($action['supported'], $ruleKey);
            $this->assertSame(route('tenant.audit-issues.show', $issue).'#resolution', $action['url']);
            $this->assertNotSame('', $action['label']);
            $this->assertNotSame('', $action['guidance']);
        }
    }

    public function test_tenant_admin_can_apply_a_confirmed_stock_count_and_it_is_verified_against_the_ledger(): void
    {
        [$tenant, $shop, $proposer, $product] = $this->makeWorkspace(['inventory.view', 'inventory.adjust', 'users.manage']);
        app(InventoryService::class)->receiveStock($product, $shop, '15', $proposer, 'Opening count');
        InventoryStock::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('product_id', $product->id)->update(['quantity' => '20.0000']);

        $issue = app(TenantAuditIssueService::class)->reportInventoryDiscrepancy([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id,
            'kind' => 'quantity_mismatch', 'stock_quantity' => '20.0000', 'ledger_quantity' => '15.0000',
        ], 'inventory.quantity_mismatch', 'Stock mismatch', 'Count needs review.');
        $this->actingAs($proposer)->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.audit-issues.show', $issue))
            ->assertOk()->assertSee('id="resolution"', false)
            ->assertSee('Stock Quantity')->assertSee('Ledger Quantity')
            ->assertSee('Physical count (');

        $this->actingAs($proposer)->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.audit-issues.correction.apply', $issue), [
                'actual_quantity' => '18.0000', 'version' => $issue->fresh()->version,
            ])->assertRedirect(route('tenant.audit-issues.show', $issue).'#resolution');

        $freshIssue = $issue->fresh();
        $this->assertSame('resolved', $freshIssue->status);
        $this->assertDatabaseMissing('tenant_audit_issue_events', ['issue_id' => $issue->id, 'event_name' => 'correction_failed']);

        $stock = InventoryStock::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('product_id', $product->id)->firstOrFail();
        $ledger = StockMovement::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('product_id', $product->id)->sum('quantity');
        $this->assertSame('18.0000', (string) $stock->quantity);
        $this->assertSame('18.0000', number_format((float) $ledger, 4, '.', ''));
        $this->assertSame('resolved', $issue->fresh()->status);
        $this->assertDatabaseHas('tenant_audit_issue_events', ['issue_id' => $issue->id, 'event_name' => 'correction_applied']);
        $correctionMovement = StockMovement::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)->where('reference_type', 'TenantAuditIssue')->where('reference_id', (string) $issue->id)
            ->firstOrFail();
        $this->assertSame('3.0000', (string) $correctionMovement->quantity);
        $this->assertSame('15.0000', (string) $correctionMovement->balance_before);
        $this->assertSame('18.0000', (string) $correctionMovement->balance_after);
        $resolvedEvent = $issue->fresh()->events()->where('event_name', 'resolved')->firstOrFail();
        $this->assertSame('20.0000', $resolvedEvent->details['previous_quantity']);
        $this->assertSame('18.0000', $resolvedEvent->details['corrected_quantity']);
        $this->assertContains($correctionMovement->id, $resolvedEvent->details['stock_movement_ids']);
    }

    public function test_verified_count_records_missing_opening_balance_without_rewriting_stock(): void
    {
        [$tenant, $shop, $proposer, $product] = $this->makeWorkspace(['inventory.view', 'inventory.adjust', 'users.manage']);
        InventoryStock::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id, 'quantity' => '79.0000',
        ]);
        $saleAt = now()->subMinute();
        StockMovement::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id,
            'user_id' => $proposer->id, 'type' => 'sale', 'quantity' => '-1.0000',
            'balance_before' => '80.0000', 'balance_after' => '79.0000',
            'reference_type' => 'Sale', 'reference_id' => '11', 'reason' => 'POS Sale',
            'created_at' => $saleAt, 'updated_at' => $saleAt,
        ]);
        $issue = app(TenantAuditIssueService::class)->reportInventoryDiscrepancy([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id,
            'kind' => 'quantity_mismatch', 'stock_quantity' => '79.0000', 'ledger_quantity' => '-1.0000',
        ], 'inventory.quantity_mismatch', 'Stock balance does not match its movement history', 'Verify the physical count.');
        app(TenantAuditIssueService::class)->transition($issue, $proposer, 'investigating', 'Physical count completed and movement history reviewed.');
        $this->actingAs($proposer)->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.audit-issues.show', $issue))
            ->assertOk()->assertSee('Affected product movement history')->assertSee('POS Sale');

        $this->actingAs($proposer)->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.audit-issues.correction.apply', $issue), [
                'actual_quantity' => '79.0000', 'version' => $issue->fresh()->version,
            ])->assertRedirect();

        $this->assertSame('79.0000', (string) InventoryStock::withoutGlobalScopes()->where('product_id', $product->id)->value('quantity'));
        $this->assertSame('79.0000', number_format((float) StockMovement::withoutGlobalScopes()->where('product_id', $product->id)->sum('quantity'), 4, '.', ''));
        $opening = StockMovement::withoutGlobalScopes()->where('product_id', $product->id)->where('reference_type', 'TenantAuditIssue')->firstOrFail();
        $this->assertSame('80.0000', (string) $opening->quantity);
        $this->assertSame('0.0000', (string) $opening->balance_before);
        $this->assertSame('80.0000', (string) $opening->balance_after);
        $this->assertTrue($opening->created_at->lt($saleAt));
        $this->assertSame('resolved', $issue->fresh()->status);
    }

    public function test_audit_event_history_is_database_append_only(): void
    {
        [$tenant] = $this->makeWorkspace(['inventory.view']);
        $id = DB::table('tenant_audit_events')->insertGetId([
            'tenant_id' => $tenant->id,
            'event_name' => 'stock.received',
            'outcome' => 'succeeded',
            'method' => 'POST',
            'correlation_id' => (string) Str::uuid(),
            'occurred_at' => now(),
        ]);

        DB::beginTransaction();
        try {
            DB::table('tenant_audit_events')->where('id', $id)->update(['event_name' => 'rewritten']);
            $this->fail('The database must reject edits to audit events.');
        } catch (QueryException) {
            DB::rollBack();
            $this->assertDatabaseHas('tenant_audit_events', ['id' => $id, 'event_name' => 'stock.received']);
        }
    }

    public function test_mutating_route_capture_records_success_and_validation_rejection_with_correlation(): void
    {
        [$tenant, $shop, $user, $product] = $this->makeWorkspace(['inventory.view', 'inventory.adjust']);
        app(InventoryService::class)->receiveStock($product, $shop, '5', $user, 'Opening count');
        $correlationId = (string) Str::uuid();

        $this->actingAs($user)->withSession(['active_shop_id' => $shop->id])
            ->withHeader('X-Correlation-ID', $correlationId)
            ->post(route('tenant.inventory.adjust.store'), [
                'product_id' => $product->id, 'shop_id' => $shop->id,
                'quantity' => '-1', 'type' => 'damage', 'reason' => 'Test damaged item',
            ])->assertRedirect();

        $this->actingAs($user)->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.inventory.adjust.store'), [
                'product_id' => $product->id, 'shop_id' => $shop->id,
                'quantity' => '0', 'type' => 'damage', 'reason' => 'Invalid zero damage',
            ])->assertSessionHasErrors('quantity');

        $this->assertDatabaseHas('tenant_audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $user->id,
            'route_name' => 'tenant.inventory.adjust.store',
            'outcome' => 'succeeded',
            'correlation_id' => $correlationId,
        ]);
        $this->assertDatabaseHas('tenant_audit_events', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $user->id,
            'route_name' => 'tenant.inventory.adjust.store',
            'outcome' => 'rejected',
        ]);
    }

    /** @return array{Tenant, Shop, User, Product} */
    private function makeWorkspace(array $permissions): array
    {
        Notification::fake();
        $tenant = Tenant::factory()->create(['industry' => 'retail', 'status' => 'active']);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->makeUserWithPermissions($tenant, $shop, $permissions);
        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Audit Test Product',
            'sku' => 'AUD-'.strtoupper(substr((string) Str::uuid(), 0, 8)),
            'cost_price' => 10,
            'selling_price' => 20,
            'track_stock' => true,
        ]);

        return [$tenant, $shop, $user, $product];
    }

    private function makeUserWithPermissions(Tenant $tenant, Shop $shop, array $permissions): User
    {
        $role = TenantRole::create(['tenant_id' => $tenant->id, 'name' => 'Audit role', 'slug' => 'audit-'.strtolower(substr((string) Str::uuid(), 0, 8))]);
        foreach ($permissions as $name) {
            $permission = TenantPermission::firstOrCreate(['name' => $name], ['group' => 'Inventory', 'description' => $name]);
            $role->permissions()->attach($permission->id);
        }
        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id, ['is_primary' => true]);

        return $user;
    }
}
