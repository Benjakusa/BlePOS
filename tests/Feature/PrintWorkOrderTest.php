<?php

namespace Tests\Feature;

use App\Models\CashierShift;
use App\Models\Client;
use App\Models\InventoryStock;
use App\Models\MpesaCredential;
use App\Models\MpesaTransaction;
use App\Models\PrintDesignRate;
use App\Models\PrintJob;
use App\Models\PrintJobPayment;
use App\Models\PrintPricingRule;
use App\Models\Product;
use App\Models\Register;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\User;
use App\Services\MpesaStkPushService;
use App\Services\Printing\Exceptions\PrintJobTransitionException;
use App\Services\Printing\PrintFiscalizationService;
use App\Services\Printing\PrintJobPaymentService;
use App\Services\Printing\PrintJobService;
use App\Services\Printing\PrintPricingService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class PrintWorkOrderTest extends TestCase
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

    private function createPrintingTenantUser(array $permissions = []): array
    {
        $tenant = Tenant::factory()->create(['industry' => 'printing', 'status' => 'active']);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);

        $role = TenantRole::create([
            'tenant_id' => $tenant->id,
            'name' => 'Print Role',
            'slug' => 'print-role-'.uniqid(),
        ]);
        foreach ($permissions as $p) {
            $perm = TenantPermission::firstOrCreate(['name' => $p], ['group' => 'Printing', 'description' => $p]);
            $role->permissions()->attach($perm->id);
        }

        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id, ['is_primary' => true]);

        TenantContext::setTenant($tenant);
        ShopContext::setShop($shop);
        app(PrintPricingService::class)->seedDefaultRulesForTenant($tenant->id);

        return [$tenant, $shop, $user];
    }

    public function test_server_side_price_enforcement_rejects_client_prices(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser(['print.create', 'print.view']);

        // Rejects client-supplied unit_price
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.printing.jobs.store'), [
                'client_name' => 'Acme Ltd',
                'client_phone' => '0712345678',
                'title' => 'Promo Banner',
                'items' => [[
                    'item_type' => 'banner',
                    'description' => '2x1m banner',
                    'quantity' => 1,
                    'unit_price' => 100,
                    'specs' => ['width_cm' => 200, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
                ]],
            ])
            ->assertSessionHasErrors('items.0.unit_price');

        // Without price succeeds and computes 2sqm * 85000 = 170000
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.printing.jobs.store'), [
                'client_name' => 'Acme Ltd',
                'client_phone' => '0712345678',
                'title' => 'Promo Banner',
                'items' => [[
                    'item_type' => 'banner',
                    'description' => '2x1m banner',
                    'quantity' => 1,
                    'specs' => ['width_cm' => 200, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
                ]],
            ])
            ->assertRedirect();

        $job = PrintJob::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(170000, $job->quoted_total);
        $this->assertMatchesRegularExpression('/^PJ-\d{4}-\d{6}$/', $job->job_number);
    }

    public function test_override_requires_permission_and_records_breakdown(): void
    {
        [$tenant, $shop, $noPermUser] = $this->createPrintingTenantUser(['print.create', 'print.view']);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Test', 'phone' => '0711111111']);

        $job = app(PrintJobService::class)->create($tenant->id, $shop->id, $client->id, 'Mugs', [[
            'item_type' => 'mug',
            'description' => 'Branded mug',
            'quantity' => 2,
            'specs' => ['wrap' => 'partial'],
        ]], actor: $noPermUser);

        $item = $job->items->first();

        $this->actingAs($noPermUser)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.printing.jobs.items.override-price', [$job, $item]), [
                'new_total_kes' => 900,
                'reason' => 'VIP discount',
            ])
            ->assertStatus(403);

        TenantContext::setTenant($tenant);
        $perm = TenantPermission::firstOrCreate(['name' => 'print.override_price'], ['group' => 'Printing', 'description' => 'Override']);
        $noPermUser->roles->first()->permissions()->attach($perm->id);

        $this->actingAs($noPermUser)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.printing.jobs.items.override-price', [$job, $item]), [
                'new_total_kes' => 900,
                'reason' => 'VIP discount',
            ])
            ->assertRedirect();

        $item->refresh();
        $this->assertSame(90000, $item->line_total);
        $this->assertSame('VIP discount', $item->pricing_breakdown['override']['reason']);
    }

    public function test_lifecycle_transitions_materials_mpesa_deposit_and_etims_completion(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser([
            'print.view', 'print.create', 'print.approve', 'print.production', 'print.complete', 'print.cancel',
        ]);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Jane Client', 'phone' => '0722334455']);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Vinyl Roll',
            'sku' => 'VINYL-'.uniqid(),
            'cost_price' => 200,
            'selling_price' => 400,
            'track_stock' => true,
        ]);
        InventoryStock::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id, 'quantity' => 10]);

        $svc = app(PrintJobService::class);
        $job = $svc->create($tenant->id, $shop->id, $client->id, 'Event Banner', [[
            'item_type' => 'banner',
            'description' => 'Vinyl 2x1',
            'quantity' => 1,
            'specs' => ['width_cm' => 200, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
        ]], actor: $user);

        // Invalid transition: cannot move to finishing from quoted
        try {
            $svc->moveToFinishing($job, $user);
            $this->fail('Expected PrintJobTransitionException');
        } catch (PrintJobTransitionException $e) {
            $this->assertSame('invalid_transition', $e->errorCode);
        }

        // Approve requiring 50% deposit (85000 minor = KES 850)
        $job = $svc->approve($job, 85000, $user);

        // M-Pesa deposit initiation + callback confirmation
        $cred = MpesaCredential::create([
            'owner_type' => 'tenant',
            'tenant_id' => $tenant->id,
            'environment' => 'sandbox',
            'shortcode' => '174379',
            'consumer_key' => 'k',
            'consumer_secret' => 's',
            'passkey' => 'p',
            'callback_token_hash' => hash('sha256', 'cb-tok'),
            'callback_url' => 'https://example.test/cb',
            'is_active' => true,
        ]);

        $tx = MpesaTransaction::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'mpesa_credential_id' => $cred->id,
            'operation_type' => 'print_job_deposit',
            'operation_fingerprint' => 'pj:'.$job->id.':deposit:uuid1',
            'account_reference' => $job->job_number,
            'phone_hash' => hash('sha256', '254722334455'),
            'amount' => '850.00',
            'status' => 'pending',
        ]);

        PrintJobPayment::create([
            'tenant_id' => $tenant->id,
            'print_job_id' => $job->id,
            'kind' => 'deposit',
            'method' => 'mpesa',
            'amount' => 85000,
            'mpesa_transaction_id' => $tx->id,
            'status' => 'pending',
        ]);

        $tx->update(['status' => 'confirmed', 'provider_receipt' => 'DEP123', 'confirmed_at' => now()]);
        $paySvc = app(PrintJobPaymentService::class);
        $paySvc->confirm($tx, 'DEP123');
        // Idempotent duplicate confirmation
        $paySvc->confirm($tx, 'DEP123');

        $job->refresh();
        $this->assertSame(85000, $job->deposit_paid);
        $this->assertSame(PrintJob::STATUS_IN_PRODUCTION, $job->status);

        // Consume materials (2 units) -> stock drops from 10 to 8
        $svc->recordMaterialConsumption($job, [[
            'inventory_item_id' => $product->id,
            'quantity_used' => 2,
            'unit' => 'sqm',
        ]], $user);
        $this->assertSame(8.0, (float) InventoryStock::withoutGlobalScopes()->where('product_id', $product->id)->value('quantity'));

        // Finishing -> Ready
        $job = $svc->moveToFinishing($job, $user);
        $job = $svc->markReady($job, true, 'Looks sharp', $user);

        // Release blocked while balance_due > 0
        try {
            $svc->markCollected($job, null, $user);
            $this->fail('Expected balance_outstanding exception when releasing unpaid job');
        } catch (PrintJobTransitionException $e) {
            $this->assertSame('balance_outstanding', $e->errorCode);
        }

        // Pay final balance and release -> Collected
        $job = $svc->markCollected($job->fresh(), ['method' => 'cash', 'amount_minor' => 85000], $user);

        // Enable eTIMS -> complete() blocked until fiscal_status = issued
        $tenant->forceFill(['etims_enabled' => true])->save();
        config()->set('services.etims.enabled', true);
        try {
            $svc->complete($job, $user);
            $this->fail('Expected fiscalization_pending exception');
        } catch (PrintJobTransitionException $e) {
            $this->assertSame('fiscalization_pending', $e->errorCode);
        }

        // Fiscalize & complete
        app(PrintFiscalizationService::class)->submit($job->fresh());
        $job = $svc->complete($job->fresh(), $user);
        $this->assertSame(PrintJob::STATUS_COMPLETED, $job->status);
        $this->assertSame('issued', $job->fiscal_status);
    }

    public function test_cancel_restores_materials_and_cross_tenant_is_blocked(): void
    {
        [$tenantA, $shopA, $userA] = $this->createPrintingTenantUser(['print.view', 'print.cancel', 'print.approve', 'print.production']);
        [$tenantB, $shopB, $userB] = $this->createPrintingTenantUser(['print.view']);

        $clientA = Client::create(['tenant_id' => $tenantA->id, 'name' => 'Client A', 'phone' => '0733000001']);
        $product = Product::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Sticker Roll',
            'sku' => 'STICKER-'.uniqid(),
            'cost_price' => 100,
            'selling_price' => 250,
            'track_stock' => true,
        ]);
        InventoryStock::create(['tenant_id' => $tenantA->id, 'shop_id' => $shopA->id, 'product_id' => $product->id, 'quantity' => 5]);

        $svc = app(PrintJobService::class);
        $jobA = $svc->create($tenantA->id, $shopA->id, $clientA->id, 'Stickers', [[
            'item_type' => 'sticker',
            'description' => 'Die cut',
            'quantity' => 1,
            'specs' => ['width_cm' => 100, 'height_cm' => 100],
        ]], actor: $userA);

        $jobA = $svc->approve($jobA, 0, $userA);
        $jobA = $svc->startProduction($jobA, [['inventory_item_id' => $product->id, 'quantity_used' => 2, 'unit' => 'sqm']], $userA);
        $this->assertSame(3.0, (float) InventoryStock::withoutGlobalScopes()->where('product_id', $product->id)->value('quantity'));

        // Cross-tenant access blocked (404)
        $this->actingAs($userB)
            ->withSession(['active_shop_id' => $shopB->id])
            ->get(route('tenant.printing.jobs.show', $jobA))
            ->assertStatus(404);

        // Cancel restores inventory back to 5
        TenantContext::setTenant($tenantA);
        ShopContext::setShop($shopA);
        $svc->cancel($jobA->fresh(), 'Client cancelled', 0, $userA);
        $this->assertSame(5.0, (float) InventoryStock::withoutGlobalScopes()->where('product_id', $product->id)->value('quantity'));
    }

    public function test_mpesa_stk_push_endpoint_and_offline_mpesa_block(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser(['print.view', 'print.create', 'print.payment.record']);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'STK Client', 'phone' => '0712345678']);

        $job = app(PrintJobService::class)->create($tenant->id, $shop->id, $client->id, 'Banner STK', [[
            'item_type' => 'banner',
            'description' => 'Vinyl 2x1',
            'quantity' => 1,
            'specs' => ['width_cm' => 200, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
        ]], actor: $user);

        // Offline payment endpoint rejects method=mpesa (must use STK push + callback)
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.printing.jobs.payments.store', $job), [
                'kind' => 'deposit',
                'method' => 'mpesa',
                'amount_kes' => 500,
            ])
            ->assertSessionHasErrors('method');

        $cred = MpesaCredential::create([
            'owner_type' => 'tenant',
            'tenant_id' => $tenant->id,
            'environment' => 'sandbox',
            'shortcode' => '174379',
            'consumer_key' => 'k',
            'consumer_secret' => 's',
            'passkey' => 'p',
            'callback_token_hash' => hash('sha256', 'cb-stk'),
            'callback_url' => 'https://example.test/cb',
            'is_active' => true,
        ]);

        $tx = MpesaTransaction::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'mpesa_credential_id' => $cred->id,
            'operation_type' => 'print_job_deposit',
            'operation_fingerprint' => 'pj:'.$job->id.':deposit:test-stk',
            'account_reference' => $job->job_number,
            'phone_hash' => hash('sha256', '254712345678'),
            'amount' => '500.00',
            'status' => 'pending',
        ]);

        // STK push endpoint initiates STK and creates pending payment
        $mockStk = Mockery::mock(MpesaStkPushService::class);
        $mockStk->shouldReceive('initiate')->once()->andReturn([
            'status' => 'initiated',
            'transaction_id' => $tx->id,
            'credential_id' => $cred->id,
            'resolved_via' => 'tenant',
            'shortcode' => '174379',
            'checkout_request_id' => 'ws_CO_777',
            'merchant_request_id' => 'mr_777',
            'customer_message' => 'STK sent to 254712345678',
        ]);
        $this->app->instance(MpesaStkPushService::class, $mockStk);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.printing.jobs.mpesa.stk-push', $job), [
                'kind' => 'deposit',
                'amount_kes' => 500,
                'phone_number' => '0712345678',
            ])
            ->assertStatus(202)
            ->assertJson(['success' => true, 'status' => 'initiated', 'transaction_id' => $tx->id]);
    }

    public function test_paid_print_job_rejects_a_repeated_payment_attempt(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser(['print.view', 'print.create', 'print.payment.record']);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Paid Client', 'phone' => '0712345678']);
        $job = app(PrintJobService::class)->create($tenant->id, $shop->id, $client->id, 'Paid banner', [[
            'item_type' => 'banner',
            'description' => 'Vinyl banner',
            'quantity' => 1,
            'specs' => ['width_cm' => 100, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
        ]], actor: $user);
        $job = app(PrintJobService::class)->approve($job, 'full', 0, $user);
        PrintJobPayment::create([
            'tenant_id' => $tenant->id,
            'print_job_id' => $job->id,
            'kind' => 'full',
            'method' => 'cash',
            'amount' => $job->quoted_total,
            'status' => 'paid',
            'paid_at' => now(),
            'recorded_by' => $user->id,
        ]);
        app(PrintJobPaymentService::class)->recomputeJobTotals($job);

        try {
            app(PrintJobPaymentService::class)->recordOfflinePayment(
                $job->fresh(), 'full', 'cash', (int) $job->quoted_total, $user
            );
            $this->fail('A fully paid print job must reject a duplicate payment.');
        } catch (PrintJobTransitionException $e) {
            $this->assertSame('payment_exceeds_balance', $e->errorCode);
        }

        $this->assertSame(1, PrintJobPayment::withoutGlobalScopes()->where('print_job_id', $job->id)->where('status', 'paid')->count());
    }

    public function test_print_job_split_payment_records_cash_and_leaves_balance_for_mpesa(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser(['print.view', 'print.create', 'print.payment.record']);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Split Client', 'phone' => '0712345678']);
        $job = app(PrintJobService::class)->create($tenant->id, $shop->id, $client->id, 'Split banner', [[
            'item_type' => 'banner',
            'description' => 'Vinyl banner',
            'quantity' => 1,
            'specs' => ['width_cm' => 100, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
        ]], actor: $user);
        $job = app(PrintJobService::class)->approve($job, 'deposit', 40000, $user);
        $register = Register::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'name' => 'Print Register',
            'code' => 'PRINT-'.uniqid(),
            'is_active' => true,
        ]);
        CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $user->id,
            'shift_number' => 'SH-PRINT-'.uniqid(),
            'status' => 'open',
            'opening_float' => '0.00',
            'cash_sales' => '0.00',
            'mpesa_sales' => '0.00',
            'card_sales' => '0.00',
            'opened_at' => now(),
        ]);

        $response = $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.printing.jobs.payments.store', $job), [
                'kind' => 'deposit',
                'method' => 'split',
                'amount_kes' => 100,
            ]);

        $job->refresh();
        $cashPayment = PrintJobPayment::withoutGlobalScopes()->where('print_job_id', $job->id)->firstOrFail();
        $response->assertRedirect(route('tenant.printing.jobs.payments.receipt', [$job, $cashPayment]))
            ->assertSessionHas('success');
        $this->assertSame('cash', $cashPayment->method);
        $this->assertSame(10000, $cashPayment->amount);
        $this->assertSame(10000, $job->deposit_paid);
        $this->assertSame($job->quoted_total - 10000, $job->balance_due);

        $this->get(route('tenant.printing.jobs.payments.receipt', [$job, $cashPayment]))
            ->assertOk()
            ->assertSee($cashPayment->customer_receipt_number)
            ->assertSee('Amount received')
            ->assertSee('Balance remaining');
    }

    public function test_open_pay_page_renders_for_an_approved_job(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser([
            'print.view', 'print.create', 'print.approve', 'print.payment.record',
        ]);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Pay Page Client', 'phone' => '0712345678']);
        $job = app(PrintJobService::class)->create($tenant->id, $shop->id, $client->id, 'Pay page banner', [[
            'item_type' => 'banner',
            'description' => 'Vinyl banner',
            'quantity' => 1,
            'specs' => ['width_cm' => 100, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
        ]], actor: $user);
        $job = app(PrintJobService::class)->approve($job, 'deposit', 40000, $user);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.printing.jobs.show', $job))
            ->assertOk()
            ->assertSee('Pay Deposit / Balance')
            ->assertSee('Record Payment')
            ->assertSee('M-Pesa (STK Push)')
            ->assertSee('data-pj-async-form');
    }

    public function test_print_job_action_buttons_return_json_partial_for_instant_updates(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser([
            'print.view', 'print.create', 'print.approve', 'print.production', 'print.payment.record', 'print.complete',
        ]);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Fast Action Client', 'phone' => '0712345678']);
        $job = app(PrintJobService::class)->create($tenant->id, $shop->id, $client->id, 'Fast Action Banner', [[
            'item_type' => 'banner',
            'description' => 'Vinyl banner',
            'quantity' => 1,
            'specs' => ['width_cm' => 100, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
        ]], actor: $user);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.printing.jobs.approve', $job), [
                'payment_plan' => 'deposit',
                'deposit_required_kes' => 200,
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'status' => PrintJob::STATUS_APPROVED]);

        $response = $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.printing.jobs.start', $job), [
                'stages' => ['printing'],
            ]);

        $response->assertStatus(409)
            ->assertJson(['success' => false, 'error_code' => 'deposit_not_met']);
    }

    public function test_print_job_unknown_stk_outcome_returns_202_and_keeps_payment_pending(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser(['print.view', 'print.create', 'print.payment.record']);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'STK Client', 'phone' => '0712345678']);

        $job = app(PrintJobService::class)->create($tenant->id, $shop->id, $client->id, 'Banner STK Unknown', [[
            'item_type' => 'banner',
            'description' => 'Vinyl 2x1',
            'quantity' => 1,
            'specs' => ['width_cm' => 200, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
        ]], actor: $user);

        $cred = MpesaCredential::create([
            'owner_type' => 'tenant',
            'tenant_id' => $tenant->id,
            'environment' => 'sandbox',
            'shortcode' => '174379',
            'consumer_key' => 'k',
            'consumer_secret' => 's',
            'passkey' => 'p',
            'callback_token_hash' => hash('sha256', 'cb-stk-unknown'),
            'callback_url' => 'https://example.test/cb',
            'is_active' => true,
        ]);

        $txUnknown = MpesaTransaction::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'mpesa_credential_id' => $cred->id,
            'operation_type' => 'print_job_deposit',
            'operation_fingerprint' => 'pj:'.$job->id.':deposit:test-unknown',
            'account_reference' => $job->job_number,
            'phone_hash' => hash('sha256', '254712345678'),
            'amount' => '500.00',
            'status' => 'unknown',
        ]);
        $mockStkUnknown = Mockery::mock(MpesaStkPushService::class);
        $mockStkUnknown->shouldReceive('initiate')->once()->andReturn([
            'status' => 'unknown',
            'transaction_id' => $txUnknown->id,
            'credential_id' => $cred->id,
            'resolved_via' => 'tenant',
            'shortcode' => '174379',
            'checkout_request_id' => null,
            'merchant_request_id' => null,
            'customer_message' => 'Safaricom has not confirmed the request result.',
        ]);
        $this->app->instance(MpesaStkPushService::class, $mockStkUnknown);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.printing.jobs.mpesa.stk-push', $job), [
                'kind' => 'deposit',
                'amount_kes' => 500,
                'phone_number' => '0712345678',
            ], ['Idempotency-Key' => 'pj-unknown-test-001'])
            ->assertStatus(202)
            ->assertJson(['success' => false, 'status' => 'unknown', 'transaction_id' => $txUnknown->id]);

        $this->assertDatabaseHas('print_job_payments', [
            'mpesa_transaction_id' => $txUnknown->id,
            'status' => 'pending',
        ]);
    }

    public function test_tenant_can_configure_printing_design_and_material_prices(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser([
            'print.view', 'print.create', 'print.manage_pricing', 'print.material.manage',
        ]);
        $tenant->update(['owner_email' => $user->email]);

        // Configure tenant-specific banner rate + graphic design fee
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.printing.pricing-rules'))
            ->assertOk()
            ->assertSee('mounting')
            ->assertSee('diary')
            ->assertSee('book')
            ->assertSee('Add or Edit Printing Rate')
            ->assertSee('Add or Edit Graphic Design Rate');

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->post(route('tenant.printing.pricing-rules.store'), [
                'item_type' => 'A1 Poster',
                'pricing_model' => 'per_sqm',
                'base_rate_kes' => 900,
                'effective_from' => today()->toDateString(),
                'active' => true,
            ])
            ->assertRedirect();
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->post(route('tenant.printing.design-rates.store'), [
                'item_type' => 'A1 Poster',
                'design_rate_kes' => 400,
                'effective_from' => today()->toDateString(),
                'active' => true,
            ])
            ->assertRedirect();
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.printing.jobs.create'))
            ->assertOk()
            ->assertSee('A1 Poster');
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.printing.jobs.quote.preview'), [
                'items' => [[
                    'item_type' => 'A1 Poster',
                    'quantity' => 1,
                    'artwork_status' => 'design_needed',
                    'specs' => ['width_cm' => 100, 'height_cm' => 100],
                ]],
            ])
            ->assertOk()
            ->assertJson(['quoted_total_kes' => '1300.00']);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->post(route('tenant.printing.pricing-rules.store'), [
                'item_type' => 'banner',
                'pricing_model' => 'per_sqm',
                'base_rate_kes' => 1200,
                'min_charge_kes' => 500,
                'mounting_rate_kes' => 350,
                'effective_from' => today()->toDateString(),
                'active' => true,
            ])
            ->assertRedirect();

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->post(route('tenant.printing.design-rates.store'), [
                'item_type' => 'banner',
                'design_rate_kes' => 750,
                'effective_from' => today()->toDateString(),
                'active' => true,
            ])
            ->assertRedirect();

        $savedBannerRule = PrintPricingRule::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('item_type', 'banner')
            ->firstOrFail();
        $this->assertSame(14000, $savedBannerRule->spec_modifiers['material']['mesh']);
        $this->assertSame(35000, $savedBannerRule->finishing_rates['mounting']);
        $savedDesignRate = PrintDesignRate::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('item_type', 'banner')->firstOrFail();
        $this->assertSame(75000, $savedDesignRate->rate);

        // Quote preview with design_needed: 2x1m * 1200 + 750 = 3150.00
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.printing.jobs.quote.preview'), [
                'items' => [[
                    'item_type' => 'banner',
                    'quantity' => 1,
                    'artwork_status' => 'design_needed',
                    'specs' => ['width_cm' => 200, 'height_cm' => 100, 'sides' => 'single'],
                ]],
            ])
            ->assertOk()
            ->assertJson(['quoted_total_kes' => '3150.00']);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.printing.jobs.quote.preview'), [
                'items' => [[
                    'item_type' => 'banner',
                    'description' => 'Mounted banner',
                    'quantity' => 1,
                    'specs' => [
                        'width_cm' => 200,
                        'height_cm' => 100,
                        'finishing' => ['mounting'],
                    ],
                ]],
            ])
            ->assertOk()
            ->assertJson(['quoted_total_kes' => '2750.00']);

        // Per-client custom design fee override: 2x1m * 1200 + 1500 = 3900.00
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.printing.jobs.quote.preview'), [
                'items' => [[
                    'item_type' => 'banner',
                    'quantity' => 1,
                    'artwork_status' => 'design_needed',
                    'design_fee_kes' => 1500,
                    'specs' => ['width_cm' => 200, 'height_cm' => 100, 'sides' => 'single'],
                ]],
            ])
            ->assertOk()
            ->assertJson(['quoted_total_kes' => '3900.00']);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.printing.materials'))
            ->assertRedirect(route('tenant.inventory.index'));
    }

    public function test_only_tenant_owner_can_change_or_delete_printing_rate_configuration(): void
    {
        [$tenant, $shop, $staff] = $this->createPrintingTenantUser([
            'print.manage_pricing', 'print.material.manage',
        ]);
        $rule = PrintPricingRule::where('item_type', 'banner')->firstOrFail();
        $this->actingAs($staff)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->post(route('tenant.printing.pricing-rules.store'), [
                'item_type' => 'banner',
                'pricing_model' => 'per_sqm',
                'base_rate_kes' => 1200,
                'effective_from' => today()->toDateString(),
            ])
            ->assertForbidden();

        $this->actingAs($staff)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->delete(route('tenant.printing.pricing-rules.destroy', $rule))
            ->assertForbidden();

        $designRate = PrintDesignRate::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('item_type', 'banner')->firstOrFail();
        $this->actingAs($staff)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->post(route('tenant.printing.design-rates.store'), [
                'item_type' => 'banner',
                'design_rate_kes' => 900,
                'effective_from' => today()->toDateString(),
            ])
            ->assertForbidden();
        $this->actingAs($staff)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->delete(route('tenant.printing.design-rates.destroy', $designRate))
            ->assertForbidden();

        $this->assertFalse($rule->fresh()->trashed());
        $this->assertFalse($designRate->fresh()->trashed());
    }

    public function test_tenant_owner_can_delete_printing_rate_without_default_reappearing(): void
    {
        [$tenant, $shop, $owner] = $this->createPrintingTenantUser([
            'print.manage_pricing', 'print.material.manage',
        ]);
        $tenant->update(['owner_email' => $owner->email]);
        $rule = PrintPricingRule::where('item_type', 'mounting')->firstOrFail();
        $designRate = PrintDesignRate::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('item_type', 'mounting')->firstOrFail();
        $this->actingAs($owner)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->delete(route('tenant.printing.pricing-rules.destroy', $rule))
            ->assertRedirect();
        $this->actingAs($owner)
            ->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->delete(route('tenant.printing.design-rates.destroy', $designRate))
            ->assertRedirect();
        $this->assertSoftDeleted('print_pricing_rules', ['id' => $rule->id]);
        $this->assertSoftDeleted('print_design_rates', ['id' => $designRate->id]);
        $this->actingAs($owner)->withSession(['active_shop_id' => $shop->id, 'tenant_step_up_at' => now()->timestamp])
            ->get(route('tenant.printing.pricing-rules'))->assertOk();
        $this->assertSoftDeleted('print_pricing_rules', ['id' => $rule->id]);
    }

    public function test_tenant_admin_can_edit_and_delete_print_jobs_while_non_admin_is_forbidden(): void
    {
        [$tenant, $shop, $staff] = $this->createPrintingTenantUser(['print.view', 'print.create']);
        $ownerRole = TenantRole::create([
            'tenant_id' => $tenant->id,
            'name' => 'Business Owner',
            'slug' => 'owner',
            'is_system' => true,
        ]);
        $admin = User::factory()->forTenant($tenant)->create();
        $admin->roles()->attach($ownerRole->id);
        $admin->shops()->attach($shop->id, ['is_primary' => true]);

        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Edit Delete Client', 'phone' => '0712345678']);
        $job = app(PrintJobService::class)->create($tenant->id, $shop->id, $client->id, 'Initial Title', [[
            'item_type' => 'banner',
            'description' => 'Vinyl 2x1',
            'quantity' => 1,
            'specs' => ['width_cm' => 200, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
        ]], actor: $admin);

        // Non-admin staff cannot edit or delete
        $this->actingAs($staff)->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.printing.jobs.edit', $job))
            ->assertForbidden();
        $this->actingAs($staff)->withSession(['active_shop_id' => $shop->id])
            ->delete(route('tenant.printing.jobs.destroy', $job))
            ->assertForbidden();

        // Tenant admin can edit and delete
        $this->actingAs($admin)->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.printing.jobs.edit', $job))
            ->assertOk()
            ->assertSee('Initial Title');

        $this->actingAs($admin)->withSession(['active_shop_id' => $shop->id])
            ->put(route('tenant.printing.jobs.update', $job), [
                'client_id' => $client->id,
                'title' => 'Updated Banner Title',
                'items' => [[
                    'item_type' => 'banner',
                    'description' => 'Updated Vinyl 2x2',
                    'quantity' => 2,
                    'specs' => ['width_cm' => 200, 'height_cm' => 100, 'material' => 'vinyl', 'sides' => 'single'],
                ]],
            ])
            ->assertRedirect(route('tenant.printing.jobs.show', $job));

        $job->refresh();
        $this->assertSame('Updated Banner Title', $job->title);
        $this->assertSame(340000, $job->quoted_total);

        $this->actingAs($admin)->withSession(['active_shop_id' => $shop->id])
            ->delete(route('tenant.printing.jobs.destroy', $job))
            ->assertRedirect(route('tenant.printing.jobs'));

        $this->assertSoftDeleted('print_jobs', ['id' => $job->id]);
    }

    public function test_custom_item_type_added_via_other_persists_for_future_selections(): void
    {
        [$tenant, $shop, $user] = $this->createPrintingTenantUser(['print.view', 'print.create', 'print.job.create']);
        $client = Client::create(['tenant_id' => $tenant->id, 'name' => 'Custom Type Client', 'phone' => '0712345679']);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.printing.jobs.quote.preview'), [
                'items' => [[
                    'item_type' => 'other',
                    'custom_item_type' => 'Roll-Up Stand',
                    'quantity' => 2,
                ]],
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.printing.jobs.store'), [
                'client_id' => $client->id,
                'title' => 'Trade Show Stands',
                'items' => [[
                    'item_type' => 'other',
                    'custom_item_type' => 'Roll-Up Stand',
                    'description' => 'Aluminium roll-up stand',
                    'quantity' => 2,
                ]],
            ])
            ->assertRedirect(route('tenant.printing.jobs'));

        $job = PrintJob::withoutGlobalScopes()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('Roll-Up Stand', $job->items()->firstOrFail()->item_type);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->get(route('tenant.printing.jobs.create'))
            ->assertOk()
            ->assertSee('Roll-Up Stand');
    }
}
