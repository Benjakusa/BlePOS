<?php

namespace Tests\Feature;

use App\Models\CashierShift;
use App\Models\CatalogItem;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Register;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantAuditIssue;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\User;
use App\Notifications\WorkspaceAlert;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TenantPosAndShiftTest extends TestCase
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

    private function createCashierUser(Tenant $tenant, Shop $shop): User
    {
        $role = TenantRole::create([
            'tenant_id' => $tenant->id,
            'name' => 'Cashier',
            'slug' => 'cashier',
        ]);

        $permissions = [
            'pos.sale.create',
            'pos.sales.view',
            'pos.sale.void',
            'shifts.view',
            'shifts.manage',
            'shops.all.manage',
        ];

        foreach ($permissions as $p) {
            $perm = TenantPermission::firstOrCreate(['name' => $p], ['group' => 'pos', 'description' => $p]);
            $role->permissions()->attach($perm->id);
        }

        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id);

        return $user;
    }

    public function test_cashier_can_open_manage_and_close_shift(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);

        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $register = Register::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'name' => 'Main Till',
            'code' => 'TIL-01',
        ]);

        $cashier = $this->createCashierUser($tenant, $shop);

        // 0. Render create shift view
        $createViewResponse = $this->actingAs($cashier)->get(route('tenant.shifts.create'));
        $this->assertSame($shop->id, session('active_shop_id'));
        $this->assertSame(200, $createViewResponse->status(), $createViewResponse->getContent());
        $createViewResponse->assertSee('Open Work Shift');
        $createViewResponse->assertSee('Main Till');

        // 1. Open shift
        $openResponse = $this->actingAs($cashier)->post(route('tenant.shifts.store'), [
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'opening_float' => '2500.00',
            'notes' => 'Morning shift',
        ]);

        $shift = CashierShift::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('user_id', $cashier->id)->first();
        $this->assertNotNull($shift);
        $this->assertEquals('open', $shift->status);
        $this->assertEquals('2500.00', $shift->opening_float);
        $openResponse->assertRedirect(route('tenant.shifts.show', $shift));

        // 2. Cannot open second shift concurrently
        $secondOpen = $this->actingAs($cashier)->post(route('tenant.shifts.store'), [
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'opening_float' => '1000.00',
        ]);
        $secondOpen->assertStatus(422);

        // 3. Record cash-in / cash-out movement
        $this->actingAs($cashier)->post(route('tenant.shifts.cash-movement', $shift), [
            'type' => 'in',
            'amount' => '500.00',
            'reason' => 'Additional change added',
        ]);

        $shift = CashierShift::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->findOrFail($shift->id);
        $this->assertEquals('500.00', $shift->cash_in);
        $this->assertEquals('3000.00', $shift->expected_cash);

        // 4. Close shift with counted cash
        $closeResponse = $this->actingAs($cashier)->post(route('tenant.shifts.close', $shift), [
            'actual_cash' => '3050.00',
            'closing_notes' => 'Shift ended with +50 surplus',
        ]);

        $closeResponse->assertRedirect(route('tenant.shifts.show', $shift));
        $shift = CashierShift::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->findOrFail($shift->id);
        $this->assertEquals('closed', $shift->status);
        $this->assertEquals('3050.00', $shift->actual_cash);
        $this->assertEquals('50.00', $shift->variance);
        $this->assertDatabaseHas('tenant_audit_issues', [
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'rule_key' => 'cash.shift_variance',
            'subject_id' => (string) $shift->id,
            'status' => 'open',
        ]);
    }

    public function test_cash_shortage_creates_admin_only_actionable_audit_finding_without_adjusting_cash(): void
    {
        Notification::fake();
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Cash Review Till', 'code' => 'CRT-1']);
        $cashier = $this->createCashierUser($tenant, $shop);
        $adminRole = TenantRole::create(['tenant_id' => $tenant->id, 'name' => 'Tenant Administrator', 'slug' => 'audit-admin']);
        $adminPermission = TenantPermission::firstOrCreate(['name' => 'users.manage'], ['group' => 'administration', 'description' => 'Manage tenant users']);
        $shiftPermission = TenantPermission::firstOrCreate(['name' => 'shifts.view'], ['group' => 'cash management', 'description' => 'View cashier shifts']);
        $adminRole->permissions()->attach([$adminPermission->id, $shiftPermission->id]);
        $admin = User::factory()->forTenant($tenant)->create();
        $admin->roles()->attach($adminRole->id);
        $admin->shops()->attach($shop->id, ['is_primary' => true]);
        $shift = CashierShift::create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'register_id' => $register->id,
            'user_id' => $cashier->id, 'shift_number' => 'SH-SHORT-01', 'status' => 'open',
            'opening_float' => '1000.00', 'expected_cash' => '1000.00', 'opened_at' => now(),
        ]);

        $this->actingAs($cashier)->post(route('tenant.shifts.close', $shift), [
            'actual_cash' => '950.00', 'closing_notes' => 'Short by fifty; count reviewed.',
        ])->assertRedirect(route('tenant.shifts.show', $shift));

        $issue = TenantAuditIssue::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('rule_key', 'cash.shift_variance')->firstOrFail();
        $this->assertSame('cash', $issue->module);
        $this->assertSame('high', $issue->severity);
        $this->assertSame((string) $shift->id, $issue->subject_id);
        $this->assertSame('-50.00', $issue->evidence['variance']);
        $this->assertSame('950.00', (string) $shift->fresh()->actual_cash);
        $this->assertSame('-50.00', (string) $shift->fresh()->variance);

        Notification::assertSentTo($admin, WorkspaceAlert::class);
        Notification::assertNotSentTo($cashier, WorkspaceAlert::class);
        $this->actingAs($admin)->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.audit-issues.show', $issue))
            ->assertOk()->assertSee('id="resolution"', false)
            ->assertSee('Shift SH-SHORT-01')
            ->assertSee('Expected cash')->assertSee('KES 950.00')->assertSee('Closing Notes: Short by fifty; count reviewed.')
            ->assertSee('Open Z report')->assertSee('Start cash review')->assertSee('does not create a journal entry');
    }

    public function test_cash_shift_audit_reconciler_backfills_existing_variances_without_reopening_resolved_findings(): void
    {
        Notification::fake();
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Legacy Till', 'code' => 'LEG-1']);
        $cashier = $this->createCashierUser($tenant, $shop);
        $shift = CashierShift::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'register_id' => $register->id,
            'user_id' => $cashier->id, 'shift_number' => 'SH-LEGACY-01', 'status' => 'closed',
            'opening_float' => '1000.00', 'expected_cash' => '1000.00', 'actual_cash' => '900.00',
            'variance' => '-100.00', 'opened_at' => now()->subHour(), 'closed_at' => now(),
        ]);

        $this->assertSame(0, Artisan::call('audit:reconcile-cash-shifts', ['--tenant' => $tenant->id]));
        $issue = TenantAuditIssue::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('subject_id', (string) $shift->id)->firstOrFail();
        $this->assertSame('open', $issue->status);
        $issue->forceFill(['status' => 'resolved'])->save();

        $this->assertSame(0, Artisan::call('audit:reconcile-cash-shifts', ['--tenant' => $tenant->id]));
        $this->assertSame('resolved', $issue->fresh()->status);
    }

    public function test_cashier_can_process_sale_and_view_receipt(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);

        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $register = Register::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'name' => 'POS Register 1',
            'code' => 'REG-1',
        ]);

        $cashier = $this->createCashierUser($tenant, $shop);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Milk 500ml',
            'sku' => 'MLK-500',
            'cost_price' => 50.00,
            'selling_price' => 65.00,
            'tax_rate' => 16.00,
            'track_stock' => true,
        ]);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'selling_price' => 65, 'tax_rate' => 16, 'tax_type' => 'inclusive', 'is_active' => true]);

        // Stock initial quantity: 50
        InventoryStock::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => 50.0,
        ]);

        // Cashier opens shift
        $shift = CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $cashier->id,
            'shift_number' => 'SH-TEST-01',
            'status' => 'open',
            'opening_float' => '1000.00',
            'opened_at' => now(),
        ]);

        // A client cannot complete an underpaid sale or override the product price.
        $underpaid = $this->actingAs($cashier)->withHeader('Idempotency-Key', 'underpaid-test-0001')->postJson(route('tenant.pos.process'), [
            'shift_id' => $shift->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 0.01]],
            'payments' => [['method' => 'cash', 'amount' => 0.02]],
        ]);
        $underpaid->assertStatus(422);
        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(50.0, (float) InventoryStock::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('product_id', $product->id)->value('quantity'));

        // Process POS sale: server price for 2 packets of milk @ 65 = 130.
        $saleResponse = $this->actingAs($cashier)->withHeader('Idempotency-Key', 'cash-sale-test-0001')->postJson(route('tenant.pos.process'), [
            'shift_id' => $shift->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_price' => 0.01,
                    'tax_rate' => 0,
                ],
            ],
            'payments' => [
                [
                    'method' => 'cash',
                    'amount' => 150.00,
                ],
            ],
        ]);

        $saleResponse->assertOk();
        $saleResponse->assertJson([
            'success' => true,
            'grand_total' => '130.00',
            'change_due' => '20.00',
        ]);

        $saleId = $saleResponse->json('sale_id');
        $sale = Sale::withoutGlobalScopes()->where('tenant_id', $tenant->id)->find($saleId);
        $this->assertNotNull($sale);
        $this->assertEquals('completed', $sale->status);

        // Verify stock deducted from 50 to 48
        $currentStock = InventoryStock::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('product_id', $product->id)->first();
        $this->assertEquals(48.0, (float) $currentStock->quantity);

        // Verify shift cash_sales updated
        $shift = CashierShift::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->findOrFail($shift->id);
        $this->assertEquals('130.00', $shift->cash_sales);

        // Verify receipt view renders correctly
        $receiptResponse = $this->actingAs($cashier)->get(route('tenant.pos.receipt', $sale));
        $receiptResponse->assertOk();
        $receiptResponse->assertSee($sale->sale_number);
        $receiptResponse->assertSee('Milk 500ml');
        $receiptResponse->assertSee('130.00');

        // Test voiding the sale
        $voidResponse = $this->actingAs($cashier)->post(route('tenant.pos.void', $sale), [
            'void_reason' => 'Customer changed mind',
        ]);
        $voidResponse->assertRedirect(route('tenant.pos.sales'));

        $sale->refresh();
        $this->assertEquals('voided', $sale->status);

        // Verify stock was restored to 50
        $currentStock->refresh();
        $this->assertEquals(50.0, (float) $currentStock->quantity);
    }

    public function test_sale_requires_an_idempotency_key_and_duplicate_key_returns_the_original_sale(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Idempotent Till', 'code' => 'IDEM']);
        $cashier = $this->createCashierUser($tenant, $shop);
        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Tea',
            'sku' => 'TEA-IDEM',
            'cost_price' => '10.00',
            'selling_price' => '25.00',
            'track_stock' => false,
        ]);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'selling_price' => 25, 'tax_rate' => 16, 'tax_type' => 'inclusive', 'is_active' => true]);
        $shift = CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $cashier->id,
            'status' => 'open',
            'opening_float' => '100.00',
            'opened_at' => now(),
        ]);
        $payload = [
            'shift_id' => $shift->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => '25.00']],
        ];

        $this->actingAs($cashier)->postJson(route('tenant.pos.process'), $payload)->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);

        $first = $this->actingAs($cashier)->withHeader('Idempotency-Key', 'checkout-test-0001')
            ->postJson(route('tenant.pos.process'), $payload)->assertOk();
        $duplicate = $this->actingAs($cashier)->withHeader('Idempotency-Key', 'checkout-test-0001')
            ->postJson(route('tenant.pos.process'), $payload)->assertOk();

        $this->assertSame($first->json('sale_id'), $duplicate->json('sale_id'));
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_checkout_splits_cash_and_authorized_credit_and_tracks_the_exact_balance(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Split Till', 'code' => 'SPLIT']);
        $cashier = $this->createCashierUser($tenant, $shop);
        $creditPermission = TenantPermission::firstOrCreate(['name' => 'pos.sale.credit'], ['group' => 'pos', 'description' => 'Create credit sales']);
        $cashier->roles()->firstOrFail()->permissions()->syncWithoutDetaching([$creditPermission->id]);
        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Rice',
            'sku' => 'RICE-SPLIT',
            'cost_price' => '10.00',
            'selling_price' => '25.00',
            'track_stock' => false,
        ]);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'selling_price' => 25, 'tax_rate' => 0, 'tax_type' => 'none', 'is_active' => true]);
        $shift = CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $cashier->id,
            'status' => 'open',
            'opening_float' => '100.00',
            'opened_at' => now(),
        ]);

        $response = $this->actingAs($cashier)->withHeader('Idempotency-Key', 'cash-credit-split-0001')
            ->postJson(route('tenant.pos.process'), [
                'shift_id' => $shift->id,
                'shop_id' => $shop->id,
                'register_id' => $register->id,
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'payments' => [
                    ['method' => 'cash', 'amount' => '10.00'],
                    ['method' => 'credit', 'amount' => '15.00'],
                ],
            ])->assertOk();

        TenantContext::setTenant($tenant);
        $sale = Sale::findOrFail($response->json('sale_id'));
        $this->assertSame('25.00', (string) $sale->grand_total);
        $this->assertSame('10.00', (string) $sale->paid_total);
        $this->assertSame('credit', $sale->payment_status);
        $this->assertSame(['cash' => '10.00', 'credit' => '15.00'], $sale->payments()
            ->orderBy('payment_method')->pluck('amount', 'payment_method')->map(fn ($amount) => (string) $amount)->all());
        $this->assertSame('10.00', (string) $shift->fresh()->cash_sales);
    }

    public function test_checkout_calculates_inclusive_and_exclusive_tax_in_the_recorded_totals(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Tax Till', 'code' => 'TAX']);
        $cashier = $this->createCashierUser($tenant, $shop);
        $inclusive = Product::create(['tenant_id' => $tenant->id, 'name' => 'Inclusive item', 'sku' => 'TAX-IN', 'selling_price' => '100.00', 'track_stock' => false]);
        $exclusive = Product::create(['tenant_id' => $tenant->id, 'name' => 'Exclusive item', 'sku' => 'TAX-EX', 'selling_price' => '100.05', 'track_stock' => false]);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $inclusive->id, 'selling_price' => 100, 'tax_rate' => 16, 'tax_type' => 'inclusive', 'is_active' => true]);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $exclusive->id, 'selling_price' => '100.05', 'tax_rate' => 16, 'tax_type' => 'exclusive', 'is_active' => true]);
        $shift = CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $cashier->id,
            'status' => 'open',
            'opening_float' => '100.00',
            'opened_at' => now(),
        ]);

        $response = $this->actingAs($cashier)->withHeader('Idempotency-Key', 'tax-modes-checkout-0001')
            ->postJson(route('tenant.pos.process'), [
                'shift_id' => $shift->id,
                'shop_id' => $shop->id,
                'register_id' => $register->id,
                'items' => [
                    ['product_id' => $inclusive->id, 'quantity' => 1],
                    ['product_id' => $exclusive->id, 'quantity' => 1],
                ],
                'payments' => [['method' => 'cash', 'amount' => '216.06']],
            ])->assertOk();

        TenantContext::setTenant($tenant);
        $sale = Sale::findOrFail($response->json('sale_id'));
        $this->assertSame('200.05', (string) $sale->subtotal);
        $this->assertSame('29.80', (string) $sale->tax_total);
        $this->assertSame('216.06', (string) $sale->grand_total);
        $this->assertSame(['13.79', '16.01'], $sale->items()->orderBy('id')->pluck('tax_amount')->map(fn ($amount) => (string) $amount)->all());
    }

    public function test_discount_permission_does_not_allow_discount_above_the_configured_cap(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Discount Till', 'code' => 'DISC']);
        $cashier = $this->createCashierUser($tenant, $shop);
        $discountPermission = TenantPermission::firstOrCreate(['name' => 'pos.sale.discount'], ['group' => 'pos', 'description' => 'Apply discounts']);
        $cashier->roles()->firstOrFail()->permissions()->syncWithoutDetaching([$discountPermission->id]);
        config(['pos.max_discount_percent' => 10]);
        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Coffee',
            'sku' => 'COFFEE-DISC',
            'cost_price' => '30.00',
            'selling_price' => '100.00',
            'track_stock' => false,
        ]);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'selling_price' => 100, 'tax_rate' => 16, 'tax_type' => 'inclusive', 'is_active' => true]);
        $shift = CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $cashier->id,
            'status' => 'open',
            'opening_float' => '100.00',
            'opened_at' => now(),
        ]);

        $this->actingAs($cashier)->withHeader('Idempotency-Key', 'discount-over-cap-0001')
            ->postJson(route('tenant.pos.process'), [
                'shift_id' => $shift->id,
                'shop_id' => $shop->id,
                'register_id' => $register->id,
                'items' => [['product_id' => $product->id, 'quantity' => 1, 'discount' => '10.01']],
                'payments' => [['method' => 'cash', 'amount' => '89.99']],
            ])->assertUnprocessable();

        $this->assertDatabaseCount('sales', 0);
    }
}
