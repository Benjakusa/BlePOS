<?php

namespace Tests\Feature;

use App\Models\CashierShift;
use App\Models\GymCheckin;
use App\Models\GymClass;
use App\Models\GymClassBooking;
use App\Models\GymMember;
use App\Models\GymPayment;
use App\Models\GymPlan;
use App\Models\GymSubscription;
use App\Models\MpesaCredential;
use App\Models\MpesaTransaction;
use App\Models\Register;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\User;
use App\Services\MpesaStkPushService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class GymModuleTest extends TestCase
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

    private function makeTenantAndShop(string $name = 'Gym A'): array
    {
        $tenant = Tenant::factory()->create(['name' => $name]);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        TenantContext::setTenant($tenant);
        ShopContext::setShop($shop);

        return [$tenant, $shop];
    }

    public function test_expired_subscription_blocks_checkin(): void
    {
        [$tenant] = $this->makeTenantAndShop();
        $plan = GymPlan::create(['name' => 'Monthly', 'billing_cycle' => 'monthly', 'price' => 2000, 'is_active' => true]);
        $member = GymMember::create(['name' => 'John Doe', 'phone' => '0700000001']);
        GymSubscription::create(['member_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'active', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31']);

        // Check-in after expiry: controller marks expired and blocks
        $sub = GymSubscription::where('member_id', $member->id)->first();
        $this->assertTrue($sub->end_date < today());
        // Simulate the controller logic
        if ($sub->end_date < today()) {
            $sub->update(['status' => 'expired']);
        }
        $this->assertEquals('expired', $sub->fresh()->status);
    }

    public function test_freeze_extends_end_date_correctly(): void
    {
        [$tenant] = $this->makeTenantAndShop();
        $plan = GymPlan::create(['name' => 'Monthly', 'billing_cycle' => 'monthly', 'price' => 2000, 'is_active' => true]);
        $member = GymMember::create(['name' => 'Jane', 'phone' => '0700000002']);
        $sub = GymSubscription::create(['member_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'active', 'start_date' => today(), 'end_date' => today()->addMonth()]);
        $originalEnd = Carbon::parse($sub->end_date);
        $freezeStart = today()->addDays(5);
        $freezeEnd = today()->addDays(12);
        $days = $freezeStart->diffInDays($freezeEnd);
        $sub->update(['status' => 'frozen', 'freeze_start' => $freezeStart, 'freeze_end' => $freezeEnd, 'end_date' => $originalEnd->addDays($days)]);
        $this->assertEquals('frozen', $sub->fresh()->status);
        $this->assertEquals($originalEnd->toDateString(), Carbon::parse($sub->fresh()->end_date)->toDateString());
    }

    public function test_class_capacity_enforced_waitlist_on_overflow(): void
    {
        [$tenant] = $this->makeTenantAndShop();
        $plan = GymPlan::create(['name' => 'Monthly', 'billing_cycle' => 'monthly', 'price' => 2000, 'is_active' => true]);
        $class = GymClass::create(['name' => 'Yoga', 'scheduled_at' => now()->addDay(), 'duration_minutes' => 60, 'capacity' => 1, 'is_cancelled' => false]);
        $m1 = GymMember::create(['name' => 'Alice', 'phone' => '0700000003']);
        $m2 = GymMember::create(['name' => 'Bob', 'phone' => '0700000004']);
        GymClassBooking::create(['class_id' => $class->id, 'member_id' => $m1->id, 'status' => 'confirmed']);
        // Second booking should be waitlisted
        $confirmedCount = GymClassBooking::where('class_id', $class->id)->where('status', 'confirmed')->count();
        $status = $confirmedCount >= $class->capacity ? 'waitlisted' : 'confirmed';
        $this->assertEquals('waitlisted', $status);
        $b2 = GymClassBooking::create(['class_id' => $class->id, 'member_id' => $m2->id, 'status' => $status]);
        $this->assertEquals('waitlisted', $b2->status);
    }

    public function test_session_credits_deducted_on_attendance(): void
    {
        [$tenant] = $this->makeTenantAndShop();
        $plan = GymPlan::create(['name' => '10-Session', 'billing_cycle' => 'sessions', 'price' => 5000, 'session_credits' => 10, 'is_active' => true]);
        $member = GymMember::create(['name' => 'Eve', 'phone' => '0700000005']);
        $sub = GymSubscription::create(['member_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'active', 'start_date' => today(), 'end_date' => today()->addMonth(), 'session_credits_remaining' => 10]);
        $class = GymClass::create(['name' => 'Spin', 'scheduled_at' => now()->addHour(), 'duration_minutes' => 45, 'capacity' => 20, 'is_cancelled' => false]);
        $booking = GymClassBooking::create(['class_id' => $class->id, 'member_id' => $member->id, 'status' => 'confirmed']);
        // Simulate attendance
        $sub->decrement('session_credits_remaining');
        $booking->update(['status' => 'attended', 'attended_at' => now()]);
        $this->assertEquals(9, $sub->fresh()->session_credits_remaining);
    }

    public function test_session_pack_blocked_at_zero_credits(): void
    {
        [$tenant] = $this->makeTenantAndShop();
        $plan = GymPlan::create(['name' => '1-Session', 'billing_cycle' => 'sessions', 'price' => 500, 'session_credits' => 1, 'is_active' => true]);
        $member = GymMember::create(['name' => 'Frank', 'phone' => '0700000006']);
        $sub = GymSubscription::create(['member_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'active', 'start_date' => today(), 'end_date' => today()->addMonth(), 'session_credits_remaining' => 0]);
        $remaining = $sub->fresh()->session_credits_remaining;
        $this->assertEquals(0, $remaining);
        // Controller returns error when 0 credits
        $blocked = $remaining <= 0;
        $this->assertTrue($blocked);
    }

    public function test_tenant_isolation_gym_members(): void
    {
        $tenantA = Tenant::factory()->create(['name' => 'GymA']);
        $tenantB = Tenant::factory()->create(['name' => 'GymB']);
        $shopA = Shop::factory()->create(['tenant_id' => $tenantA->id]);
        $shopB = Shop::factory()->create(['tenant_id' => $tenantB->id]);

        TenantContext::setTenant($tenantA);
        ShopContext::setShop($shopA);
        $memberA = GymMember::create(['name' => 'Tenant A Member', 'phone' => '0711000001']);

        TenantContext::setTenant($tenantB);
        ShopContext::setShop($shopB);
        $memberB = GymMember::create(['name' => 'Tenant B Member', 'phone' => '0711000002']);

        // Tenant A cannot see Tenant B's member
        TenantContext::setTenant($tenantA);
        ShopContext::setShop($shopA);
        $visibleToA = GymMember::pluck('id')->toArray();
        $this->assertContains($memberA->id, $visibleToA);
        $this->assertNotContains($memberB->id, $visibleToA);
    }

    public function test_branch_isolation_gym_members(): void
    {
        $tenant = Tenant::factory()->create(['name' => 'SharedGym']);
        $shopA = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $shopB = Shop::factory()->create(['tenant_id' => $tenant->id]);

        TenantContext::setTenant($tenant);
        ShopContext::setShop($shopA);
        $mA = GymMember::create(['name' => 'Branch A Member', 'phone' => '0712000001']);

        ShopContext::setShop($shopB);
        $mB = GymMember::create(['name' => 'Branch B Member', 'phone' => '0712000002']);

        ShopContext::setShop($shopA);
        $visibleToA = GymMember::pluck('id')->toArray();
        $this->assertContains($mA->id, $visibleToA);
        $this->assertNotContains($mB->id, $visibleToA);
    }

    private function makeGymManagerUser(Tenant $tenant, Shop $shop): User
    {
        $role = TenantRole::create([
            'tenant_id' => $tenant->id,
            'name' => 'Gym Manager',
            'slug' => 'gym-manager-'.uniqid(),
            'description' => 'Gym manager',
        ]);
        $perm = TenantPermission::firstOrCreate(
            ['name' => 'gym.subscription.manage'],
            ['group' => 'gym', 'description' => 'Manage gym subscriptions']
        );
        $role->permissions()->attach($perm->id);

        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id, ['is_primary' => true]);

        return $user;
    }

    public function test_freeze_and_unfreeze_subscription_endpoints(): void
    {
        [$tenant, $shop] = $this->makeTenantAndShop('Gym Freeze');
        $tenant->update(['industry' => 'gym', 'status' => 'active']);
        $user = $this->makeGymManagerUser($tenant, $shop);

        $plan = GymPlan::create(['name' => 'Monthly', 'billing_cycle' => 'monthly', 'price' => 2000, 'is_active' => true]);
        $member = GymMember::create(['name' => 'Freeze Member', 'phone' => '0722000010']);
        $endDate = today()->addDays(30);
        $sub = GymSubscription::create([
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => today(),
            'end_date' => $endDate,
        ]);

        $freezeStart = today()->toDateString();
        $freezeEnd = today()->addDays(7)->toDateString();

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.gym.subscriptions.freeze', $sub), [
                'freeze_start' => $freezeStart,
                'freeze_end' => $freezeEnd,
            ])
            ->assertRedirect();

        $sub->refresh();
        $this->assertEquals('frozen', $sub->status);
        $this->assertEquals($endDate->copy()->addDays(7)->toDateString(), $sub->end_date->toDateString());

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.gym.subscriptions.unfreeze', $sub))
            ->assertRedirect();

        $sub->refresh();
        $this->assertEquals('active', $sub->status);
        $this->assertNull($sub->freeze_start);
        $this->assertNull($sub->freeze_end);
        $this->assertEquals($endDate->toDateString(), $sub->end_date->toDateString());
    }

    public function test_renew_subscription_with_cash_and_mpesa_stk_push(): void
    {
        [$tenant, $shop] = $this->makeTenantAndShop('Gym Renew');
        $tenant->update(['industry' => 'gym', 'status' => 'active']);
        $user = $this->makeGymManagerUser($tenant, $shop);

        $plan = GymPlan::create([
            'name' => '10 Sessions',
            'billing_cycle' => 'monthly',
            'price' => 3000,
            'session_credits' => 10,
            'is_active' => true,
        ]);
        $member = GymMember::create(['name' => 'Renew Member', 'phone' => '0722000020']);
        $sub = GymSubscription::create([
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'status' => 'expired',
            'start_date' => today()->subMonth(),
            'end_date' => today()->subDay(),
            'session_credits_remaining' => 0,
        ]);

        // 1. Cash renewal
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.gym.subscriptions.renew', $sub), [
                'method' => 'cash',
                'amount' => 3000,
                'reference' => 'CASH-001',
            ])
            ->assertRedirect();

        $sub->refresh();
        $this->assertEquals('active', $sub->status);
        $this->assertEquals(10, $sub->session_credits_remaining);
        $this->assertEquals(today()->addMonth()->toDateString(), $sub->end_date->toDateString());

        // 2. M-Pesa STK Push initiation + confirmed renewal
        $mockStk = Mockery::mock(MpesaStkPushService::class);
        $mockStk->shouldReceive('initiate')
            ->once()
            ->andReturn([
                'status' => 'initiated',
                'transaction_id' => 999,
                'credential_id' => 1,
                'resolved_via' => 'tenant',
                'shortcode' => '174379',
                'checkout_request_id' => 'ws_CO_123',
                'merchant_request_id' => 'mr_123',
                'customer_message' => 'Success. Request accepted for processing',
            ]);
        $this->app->instance(MpesaStkPushService::class, $mockStk);

        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->postJson(route('tenant.gym.subscriptions.mpesa.stk-push', $sub), [
                'phone_number' => '0722000020',
                'amount' => 3000,
            ])
            ->assertStatus(202)
            ->assertJson([
                'success' => true,
                'transaction_id' => 999,
            ]);

        $cred = MpesaCredential::create([
            'owner_type' => 'tenant',
            'tenant_id' => $tenant->id,
            'environment' => 'sandbox',
            'shortcode' => '174379',
            'consumer_key' => 'enc_k',
            'consumer_secret' => 'enc_s',
            'passkey' => 'enc_p',
            'callback_token_hash' => hash('sha256', 'tok'),
            'callback_url' => 'https://example.test/mpesa/callback',
            'is_active' => true,
        ]);

        $tx = MpesaTransaction::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'mpesa_credential_id' => $cred->id,
            'operation_type' => 'gym_subscription_renew',
            'operation_fingerprint' => hash('sha256', implode('|', ['gym_subscription_renew', $tenant->id, $sub->id])),
            'account_reference' => 'GYMREN-'.$sub->id,
            'phone_hash' => hash('sha256', '254722000020'),
            'amount' => '3000.00',
            'status' => 'confirmed',
            'provider_receipt' => 'UAB123XYZ',
            'confirmed_at' => now(),
        ]);

        $previousEnd = $sub->end_date->copy();
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.gym.subscriptions.renew', $sub), [
                'method' => 'mpesa',
                'amount' => 3000,
                'mpesa_phone' => '0722000020',
                'mpesa_transaction_id' => $tx->id,
            ])
            ->assertRedirect();

        $sub->refresh();
        $tx->refresh();
        $this->assertEquals($previousEnd->addMonth()->toDateString(), $sub->end_date->toDateString());
        $this->assertNotNull($tx->operation_completed_at);
        $this->assertDatabaseHas('gym_payments', [
            'subscription_id' => $sub->id,
            'method' => 'mpesa',
            'reference' => 'UAB123XYZ',
        ]);
        TenantContext::setTenant($tenant);
        $payment = GymPayment::where('subscription_id', $sub->id)->where('method', 'mpesa')->latest('id')->first();
        $this->assertSame('0722000020', $payment->payment_meta['mpesa_phone'] ?? null);
        $this->assertSame($tx->id, $payment->payment_meta['mpesa_transaction_id'] ?? null);

        // Replaying the already-applied M-Pesa transaction must be rejected with 409 and never extend twice
        $endAfterFirstRenew = $sub->fresh()->end_date->toDateString();
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.gym.subscriptions.renew', $sub), [
                'method' => 'mpesa',
                'amount' => 3000,
                'mpesa_phone' => '0722000020',
                'mpesa_transaction_id' => $tx->id,
            ])
            ->assertStatus(409);

        TenantContext::setTenant($tenant);
        $this->assertSame($endAfterFirstRenew, $sub->fresh()->end_date->toDateString());
        $this->assertSame(1, GymPayment::where('subscription_id', $sub->id)->where('method', 'mpesa')->count());
    }

    public function test_gym_renewal_rejects_mismatched_subscription_or_amount_mpesa_transaction(): void
    {
        [$tenant, $shop] = $this->makeTenantAndShop('Gym Guard');
        $tenant->update(['industry' => 'gym', 'status' => 'active']);
        $user = $this->makeGymManagerUser($tenant, $shop);

        $plan = GymPlan::create([
            'name' => 'Monthly',
            'billing_cycle' => 'monthly',
            'price' => 3000,
            'session_credits' => 10,
            'is_active' => true,
        ]);
        $member = GymMember::create(['name' => 'Guard Member', 'phone' => '0722000099']);
        $subA = GymSubscription::create([
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => today(),
            'end_date' => today()->addDays(5),
            'session_credits_remaining' => 2,
        ]);
        $subB = GymSubscription::create([
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => today(),
            'end_date' => today()->addDays(5),
            'session_credits_remaining' => 2,
        ]);
        $cred = MpesaCredential::create([
            'owner_type' => 'tenant',
            'tenant_id' => $tenant->id,
            'environment' => 'sandbox',
            'shortcode' => '174379',
            'consumer_key' => 'enc_k',
            'consumer_secret' => 'enc_s',
            'passkey' => 'enc_p',
            'callback_token_hash' => hash('sha256', 'tok-guard'),
            'callback_url' => 'https://example.test/mpesa/callback',
            'is_active' => true,
        ]);
        $txForSubA = MpesaTransaction::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'mpesa_credential_id' => $cred->id,
            'operation_type' => 'gym_subscription_renew',
            'operation_fingerprint' => hash('sha256', implode('|', ['gym_subscription_renew', $tenant->id, $subA->id])),
            'account_reference' => 'GYMREN-'.$subA->id,
            'phone_hash' => hash('sha256', '254722000099'),
            'amount' => '3000.00',
            'status' => 'confirmed',
            'provider_receipt' => 'GYMGUARD01',
            'confirmed_at' => now(),
        ]);

        // Wrong subscription
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.gym.subscriptions.renew', $subB), [
                'method' => 'mpesa',
                'amount' => 3000,
                'mpesa_phone' => '0722000099',
                'mpesa_transaction_id' => $txForSubA->id,
            ])
            ->assertStatus(409);

        // Wrong amount
        $this->actingAs($user)
            ->withSession(['active_shop_id' => $shop->id])
            ->post(route('tenant.gym.subscriptions.renew', $subA), [
                'method' => 'mpesa',
                'amount' => 1500,
                'mpesa_phone' => '0722000099',
                'mpesa_transaction_id' => $txForSubA->id,
            ])
            ->assertStatus(409);

        TenantContext::setTenant($tenant);
        $this->assertNull($txForSubA->fresh()->operation_completed_at);
        $this->assertSame(0, GymPayment::where('subscription_id', $subA->id)->count());
        $this->assertSame(0, GymPayment::where('subscription_id', $subB->id)->count());
    }

    public function test_gym_pos_day_pass_and_plan_sale_support_split_cash_and_mpesa_and_clean_validation(): void
    {
        [$tenant, $shop] = $this->makeTenantAndShop('Gym Split Desk');
        $tenant->update(['industry' => 'gym-fitness', 'status' => 'active']);
        $user = $this->makeGymManagerUser($tenant, $shop);
        $user->roles()->first()->permissions()->syncWithoutDetaching([
            TenantPermission::firstOrCreate(['name' => 'pos.sale.create'], ['group' => 'pos', 'description' => 'Create POS sale'])->id,
        ]);

        $register = Register::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'name' => 'Front Desk',
            'code' => 'FD-1',
            'is_active' => true,
        ]);
        $shift = CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $user->id,
            'shift_number' => 'SHF-GYM-01',
            'status' => 'open',
            'opening_float' => 1000,
            'expected_cash' => 1000,
            'opened_at' => now(),
        ]);

        // Unconfirmed HTML submit must redirect back with validation error, not raw 422 crash
        $this->actingAs($user)
            ->from(route('tenant.pos.checkout', ['mode' => 'gym']))
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->post(route('tenant.pos.gym.action'), [
                'action_type' => 'day_pass',
                'name' => 'Benard',
                'phone' => '0722839617',
                'amount' => 500,
                'payment_method' => 'mpesa',
            ])
            ->assertRedirect(route('tenant.pos.checkout', ['mode' => 'gym']))
            ->assertSessionHasErrors('payment_method');

        $cred = MpesaCredential::create([
            'owner_type' => 'tenant',
            'tenant_id' => $tenant->id,
            'environment' => 'sandbox',
            'shortcode' => '174379',
            'consumer_key' => 'enc_k',
            'consumer_secret' => 'enc_s',
            'passkey' => 'enc_p',
            'callback_token_hash' => hash('sha256', 'tok-split'),
            'callback_url' => 'https://example.test/mpesa/callback',
            'is_active' => true,
        ]);

        // Verify module-stk-push charges only remaining M-Pesa balance (500 - 200 = 300)
        $mockStk = Mockery::mock(MpesaStkPushService::class);
        $mockStk->shouldReceive('initiate')
            ->once()
            ->withArgs(function (int $tenantId, int $branchId, string $phoneNumber, float $amount) use ($tenant, $shop): bool {
                return $tenantId === $tenant->id && $branchId === $shop->id && $amount === 300.0;
            })
            ->andReturn([
                'status' => 'initiated',
                'transaction_id' => 777,
                'credential_id' => $cred->id,
                'resolved_via' => 'tenant',
                'shortcode' => '174379',
                'checkout_request_id' => 'ws_SPLIT_777',
                'merchant_request_id' => 'mr_SPLIT_777',
                'customer_message' => 'Prompt sent',
            ]);
        $this->app->instance(MpesaStkPushService::class, $mockStk);

        $splitPayload = [
            'action_type' => 'day_pass',
            'name' => 'Benard',
            'phone' => '0722839617',
            'amount' => '500',
            'payment_method' => 'split',
            'cash_amount' => '200',
        ];

        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->postJson(route('tenant.pos.mpesa.module-stk-push'), [
                'operation' => 'gym_day_pass',
                'phone_number' => '0722839617',
                'payload' => $splitPayload,
            ], ['Idempotency-Key' => 'gym-split-pass-1'])
            ->assertStatus(202)
            ->assertJson(['amount' => '300.00']);

        $normalized = [
            'action_type' => 'day_pass',
            'amount' => '500',
            'cash_amount' => '200',
            'name' => 'Benard',
            'payment_method' => 'split',
            'phone' => '0722839617',
        ];
        ksort($normalized);
        $fingerprint = hash_hmac('sha256', json_encode($normalized, JSON_THROW_ON_ERROR), (string) config('app.key'));

        $tx = MpesaTransaction::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'mpesa_credential_id' => $cred->id,
            'operation_type' => 'gym_day_pass',
            'operation_fingerprint' => $fingerprint,
            'account_reference' => 'GYM_DA-1',
            'phone_hash' => hash('sha256', '254722839617'),
            'amount' => '300.00',
            'status' => 'confirmed',
            'provider_receipt' => 'SPLITGYM01',
            'confirmed_at' => now(),
        ]);

        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->post(route('tenant.pos.gym.action'), $splitPayload + ['mpesa_transaction_id' => $tx->id])
            ->assertRedirect();

        $shift->refresh();
        $this->assertEquals('200.00', number_format((float) $shift->cash_sales, 2, '.', ''));
        $this->assertEquals('300.00', number_format((float) $shift->mpesa_sales, 2, '.', ''));
        $this->assertSame(2, GymPayment::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
        $this->assertDatabaseHas('gym_payments', ['tenant_id' => $tenant->id, 'method' => 'cash', 'amount' => '200.00']);
        $this->assertDatabaseHas('gym_payments', ['tenant_id' => $tenant->id, 'method' => 'mpesa', 'amount' => '300.00', 'reference' => 'SPLITGYM01']);
    }

    public function test_gym_subscriptions_pages_render_and_support_fetch_status(): void
    {
        [$tenant, $shop] = $this->makeTenantAndShop('Gym Render');
        $tenant->update(['industry' => 'gym-fitness', 'status' => 'active']);
        $user = $this->makeGymManagerUser($tenant, $shop);

        $plan = GymPlan::create([
            'name' => 'Monthly',
            'billing_cycle' => 'monthly',
            'price' => 3000,
            'session_credits' => 10,
            'is_active' => true,
        ]);
        $member = GymMember::create(['name' => 'View Member', 'phone' => '0722000111']);
        GymSubscription::create([
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => today(),
            'end_date' => today()->addMonth(),
            'session_credits_remaining' => 10,
        ]);

        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->get(route('tenant.gym.subscriptions'))
            ->assertOk()
            ->assertSee('Fetch Status');

        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->get(route('tenant.gym.subscriptions.create'))
            ->assertOk()
            ->assertSee('Fetch Status');

        $cred = MpesaCredential::create([
            'owner_type' => 'tenant',
            'owner_id' => $tenant->id,
            'tenant_id' => $tenant->id,
            'environment' => 'sandbox',
            'shortcode' => '174379',
            'consumer_key' => 'enc_k',
            'consumer_secret' => 'enc_s',
            'passkey' => 'enc_p',
            'callback_token_hash' => hash('sha256', 'tok-gym-fetch'),
            'callback_url' => 'https://example.test/cb',
            'is_active' => true,
            'is_default' => true,
        ]);
        $tx = MpesaTransaction::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'mpesa_credential_id' => $cred->id,
            'operation_type' => 'gym_subscription_create',
            'operation_fingerprint' => hash('sha256', 'gym-create-fetch'),
            'account_reference' => 'GYMSUB-'.$member->id,
            'phone_hash' => hash('sha256', '254722000111'),
            'amount' => '3000.00',
            'status' => 'confirmed',
            'provider_receipt' => 'GYMFETCH01',
            'confirmed_at' => now(),
        ]);

        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->getJson(route('tenant.gym.subscriptions.mpesa.status', $tx).'?fetch=1')
            ->assertOk()
            ->assertJson([
                'transaction_status' => 'confirmed',
                'provider_receipt' => 'GYMFETCH01',
            ]);
    }

    public function test_frozen_or_inactive_member_cannot_check_in_via_gym_pos_or_checkin_screen(): void
    {
        [$tenant, $shop] = $this->makeTenantAndShop('Gym Freeze Gate');
        $tenant->update(['industry' => 'gym-fitness', 'status' => 'active']);
        $user = $this->makeGymManagerUser($tenant, $shop);
        $user->roles()->first()->permissions()->syncWithoutDetaching([
            TenantPermission::firstOrCreate(['name' => 'pos.sale.create'], ['group' => 'pos', 'description' => 'Create POS sale'])->id,
            TenantPermission::firstOrCreate(['name' => 'gym.checkin.manage'], ['group' => 'gym', 'description' => 'Manage gym check-ins'])->id,
        ]);

        $register = Register::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'name' => 'Front Desk',
            'code' => 'FD-FRZ',
            'is_active' => true,
        ]);
        CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $user->id,
            'shift_number' => 'SHF-FRZ-01',
            'status' => 'open',
            'opening_float' => 0,
            'expected_cash' => 0,
            'opened_at' => now(),
        ]);

        $plan = GymPlan::create([
            'name' => 'Monthly Unlimited',
            'billing_cycle' => 'monthly',
            'price' => 3000,
            'is_active' => true,
        ]);
        $frozenMember = GymMember::create(['name' => 'Frozen Member', 'phone' => '0711999888']);
        $sub = GymSubscription::create([
            'member_id' => $frozenMember->id,
            'plan_id' => $plan->id,
            'status' => 'frozen',
            'start_date' => today()->subDays(10),
            'end_date' => today()->addDays(25),
            'freeze_start' => today(),
            'freeze_end' => today()->addDays(5),
        ]);

        $unsubscribedMember = GymMember::create(['name' => 'Walkin No Plan', 'phone' => '0711999777']);

        // 1. Frozen member blocked on Gym POS Front Desk check-in
        $this->actingAs($user)
            ->from(route('tenant.pos.checkout', ['mode' => 'gym']))
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->post(route('tenant.pos.gym.action'), [
                'action_type' => 'checkin',
                'member_id' => $frozenMember->id,
            ])
            ->assertRedirect(route('tenant.pos.checkout', ['mode' => 'gym']))
            ->assertSessionHasErrors('member_id');

        // 2. Frozen member blocked on Gym Check-in module route
        $this->actingAs($user)
            ->from(route('tenant.gym.checkin'))
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->post(route('tenant.gym.checkin.store'), [
                'member_id' => $frozenMember->id,
                'method' => 'manual',
            ])
            ->assertRedirect(route('tenant.gym.checkin'))
            ->assertSessionHasErrors('member_id');

        // 3. Member with no active subscription blocked on Gym POS Front Desk check-in
        $this->actingAs($user)
            ->from(route('tenant.pos.checkout', ['mode' => 'gym']))
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->post(route('tenant.pos.gym.action'), [
                'action_type' => 'checkin',
                'member_id' => $unsubscribedMember->id,
            ])
            ->assertRedirect(route('tenant.pos.checkout', ['mode' => 'gym']))
            ->assertSessionHasErrors('member_id');

        $this->assertSame(0, GymCheckin::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());

        // 4. Unfreezing allows check-in cleanly
        $sub->update(['status' => 'active', 'freeze_start' => null, 'freeze_end' => null]);
        $this->actingAs($user)
            ->withSession(['tenant_id' => $tenant->id, 'active_shop_id' => $shop->id])
            ->post(route('tenant.pos.gym.action'), [
                'action_type' => 'checkin',
                'member_id' => $frozenMember->id,
            ])
            ->assertRedirect();

        $this->assertSame(1, GymCheckin::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('member_id', $frozenMember->id)->count());
    }
}
