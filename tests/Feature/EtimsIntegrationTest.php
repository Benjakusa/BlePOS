<?php

namespace Tests\Feature;

use App\Jobs\SubmitEtimsInvoiceJob;
use App\Models\Product;
use App\Models\Register;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Etims\EtimsService;
use App\Services\Etims\TenantDigitaxCredentialResolver;
use App\Services\TenantContext;
use Database\Seeders\RestaurantTenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Uzapoint\Digitax\Callbacks\CallbackToken;

class EtimsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Shop $shop;

    private Register $register;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::clear();
        TenantContext::allowAllTenants();
        $this->seed(RestaurantTenantSeeder::class);
        $this->tenant = Tenant::withoutGlobalScopes()->where('slug', 'savanna-bistro-grill')->firstOrFail();
        TenantContext::setTenant($this->tenant);
        $this->shop = Shop::query()->where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->register = Register::query()->create([
            'tenant_id' => $this->tenant->id,
            'shop_id' => $this->shop->id,
            'name' => 'eTIMS Test Register',
            'code' => 'ETIMS-TEST',
            'is_active' => true,
        ]);
        $this->owner = User::query()->where('tenant_id', $this->tenant->id)->where('email', 'restaurant.owner@blepos.co.ke')->firstOrFail();
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_tenant_admin_verifies_and_saves_encrypted_digitax_settings(): void
    {
        Http::fake([
            'https://api.digitax.tech/ke/v2/etims-info' => Http::response([
                'business_id' => 'dt-business-123',
                'tax_pin' => $this->tenant->kra_pin,
                'branch_office_id' => '00',
                'business_name' => 'Savanna Bistro',
            ]),
        ]);
        $session = ['active_shop_id' => $this->shop->id, 'tenant_id' => $this->tenant->id, 'tenant_step_up_at' => now()->timestamp];
        $payload = [
            'kra_pin' => $this->tenant->kra_pin,
            'branch_id' => '00',
            'digitax_business_id' => 'dt-business-123',
            'api_key' => 'tenant-secret-api-key',
            'mode' => 'sandbox',
        ];

        $this->actingAs($this->owner, 'web')->withSession($session)
            ->postJson(route('tenant.settings.etims.verify'), $payload)
            ->assertOk()->assertJsonPath('success', true);

        $this->actingAs($this->owner, 'web')
            ->put(route('tenant.settings.etims.update'), $payload + ['etims_enabled' => '1'])
            ->assertRedirect();

        $fresh = $this->tenant->fresh();
        $this->assertTrue($fresh->etims_enabled);
        $this->assertSame('tenant-secret-api-key', $fresh->etims_api_key);
        $this->assertNotSame('tenant-secret-api-key', $fresh->getRawOriginal('etims_api_key'));
        $this->assertSame(64, strlen((string) $fresh->etims_callback_token_hash));
    }

    public function test_tenant_etims_api_key_is_not_saved_as_step_up_old_input(): void
    {
        $response = $this->actingAs($this->owner, 'web')
            ->withSession([
                'active_shop_id' => $this->shop->id,
                'tenant_id' => $this->tenant->id,
                'tenant_step_up_at' => null,
            ])
            ->put(route('tenant.settings.etims.update'), [
                'etims_enabled' => '1',
                'kra_pin' => $this->tenant->kra_pin,
                'branch_id' => '00',
                'digitax_business_id' => 'digitax-business-a',
                'api_key' => 'tenant-sensitive-api-key',
                'mode' => 'sandbox',
            ]);

        $response->assertRedirect(route('tenant.step-up'));
        $response->assertSessionMissing('tenant_step_up_old_input.api_key');
    }

    public function test_tenant_etims_api_key_is_not_flashed_after_validation_failure(): void
    {
        $this->actingAs($this->owner, 'web')
            ->withSession([
                'active_shop_id' => $this->shop->id,
                'tenant_id' => $this->tenant->id,
                'tenant_step_up_at' => now()->timestamp,
            ])
            ->from(route('tenant.settings.etims.edit'))
            ->put(route('tenant.settings.etims.update'), [
                'etims_enabled' => '1',
                'kra_pin' => 'invalid',
                'branch_id' => '00',
                'digitax_business_id' => 'digitax-business-a',
                'api_key' => 'tenant-sensitive-api-key',
                'mode' => 'sandbox',
            ])
            ->assertRedirect(route('tenant.settings.etims.edit'))
            ->assertSessionMissing('_old_input.api_key');
    }

    public function test_tenant_settings_redirect_http_requests_to_https_when_enforced(): void
    {
        config(['platform.security.force_https' => true]);

        $this->actingAs($this->owner, 'web')
            ->withSession([
                'active_shop_id' => $this->shop->id,
                'tenant_id' => $this->tenant->id,
            ])
            ->get('http://localhost'.route('tenant.settings.etims.edit', [], false))
            ->assertStatus(308)
            ->assertRedirect('https://localhost'.route('tenant.settings.etims.edit', [], false));
    }

    public function test_digitax_credentials_are_resolved_per_tenant(): void
    {
        $otherTenant = Tenant::factory()->create();
        $this->tenant->forceFill([
            'etims_enabled' => true,
            'etims_mode' => 'sandbox',
            'etims_digitax_business_id' => 'digitax-business-a',
            'etims_api_key' => 'tenant-a-secret',
        ])->save();
        $otherTenant->forceFill([
            'etims_enabled' => true,
            'etims_mode' => 'production',
            'etims_digitax_business_id' => 'digitax-business-b',
            'etims_api_key' => 'tenant-b-secret',
        ])->save();

        $resolver = app(TenantDigitaxCredentialResolver::class);
        $tenantA = $resolver->resolve((int) $this->tenant->id);
        $tenantB = $resolver->resolve((int) $otherTenant->id);

        $this->assertSame('tenant-a-secret', $tenantA?->apiKey);
        $this->assertSame('digitax-business-a', $tenantA?->digitaxBusinessId);
        $this->assertSame('test', $tenantA?->environment);
        $this->assertSame('tenant-b-secret', $tenantB?->apiKey);
        $this->assertSame('digitax-business-b', $tenantB?->digitaxBusinessId);
        $this->assertSame('live', $tenantB?->environment);
    }

    public function test_invalid_pin_is_rejected_before_digitax_verification(): void
    {
        $this->actingAs($this->owner, 'web')->withSession([
            'active_shop_id' => $this->shop->id,
            'tenant_id' => $this->tenant->id,
        ])->postJson(route('tenant.settings.etims.verify'), [
            'kra_pin' => 'INVALID',
            'branch_id' => '00',
            'digitax_business_id' => 'digitax-business-a',
            'api_key' => 'tenant-secret',
            'mode' => 'sandbox',
        ])->assertUnprocessable()->assertJsonValidationErrors('kra_pin');

        Http::assertNothingSent();
    }

    public function test_disabling_etims_retains_that_tenants_credentials(): void
    {
        $this->tenant->forceFill([
            'etims_enabled' => true,
            'etims_api_key' => 'tenant-secret-api-key',
            'etims_digitax_business_id' => 'digitax-business-a',
        ])->save();

        $this->actingAs($this->owner, 'web')->withSession([
            'active_shop_id' => $this->shop->id,
            'tenant_id' => $this->tenant->id,
            'tenant_step_up_at' => now()->timestamp,
        ])->post(route('tenant.settings.etims.disable'))->assertRedirect();

        $this->assertFalse($this->tenant->fresh()->etims_enabled);
        $this->assertSame('tenant-secret-api-key', $this->tenant->fresh()->etims_api_key);
    }

    public function test_issue_invoice_returns_null_for_a_tenant_that_has_not_enabled_etims(): void
    {
        $sale = Sale::query()->create([
            'tenant_id' => $this->tenant->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'user_id' => $this->owner->id,
            'sale_number' => 'SL-ETIMS-DISABLED-001',
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);

        $this->assertNull(app(EtimsService::class)->issueInvoice((int) $this->tenant->id, $sale));
        $this->assertSame('completed', $sale->fresh()->status);
    }

    public function test_digitax_failure_is_recorded_without_reverting_the_completed_sale(): void
    {
        $this->tenant->forceFill([
            'etims_enabled' => true,
            'etims_mode' => 'sandbox',
            'etims_digitax_business_id' => 'digitax-business-a',
            'etims_api_key' => 'tenant-a-secret',
        ])->save();
        $sale = Sale::query()->create([
            'tenant_id' => $this->tenant->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'user_id' => $this->owner->id,
            'sale_number' => 'SL-ETIMS-FAILURE-001',
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);
        Http::fake([
            '*/sale/digitax-business-a/SL-ETIMS-FAILURE-001' => Http::response(['message' => 'not found'], 404),
            '*/sales-with-items' => Http::response(['message' => 'DigiTax unavailable'], 500),
        ]);

        $result = app(EtimsService::class)->issueInvoice((int) $this->tenant->id, $sale);

        $this->assertFalse($result->success);
        $this->assertSame('pending', $sale->fresh()->etims_status);
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertNotEmpty($sale->fresh()->etims_error);
    }

    public function test_digitax_429_retry_after_is_returned_for_the_queue_job_delay(): void
    {
        $this->enableDigitax();
        $sale = $this->makeReplaySale('SL-ETIMS-429-001');
        Http::fake([
            '*/sale/digitax-business-a/SL-ETIMS-429-001' => Http::response(['message' => 'not found'], 404),
            '*/sales-with-items' => Http::response(['message' => 'slow down'], 429, ['Retry-After' => '60']),
        ]);

        $result = app(EtimsService::class)->issueInvoice((int) $this->tenant->id, $sale);

        $this->assertTrue($result->retryable);
        $this->assertSame(60, $result->retryAfterSeconds);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/sales-with-items'));
    }

    public function test_replay_finds_existing_digitax_invoice_without_dispatching_a_second_submission(): void
    {
        $this->enableDigitax();
        $sale = $this->makeReplaySale('SL-ETIMS-REPLAY-FOUND-001');
        Bus::fake();
        Http::fake([
            '*/sale/digitax-business-a/SL-ETIMS-REPLAY-FOUND-001' => Http::response([
                'id' => 'digitax-existing-1',
                'status' => 'complete',
                'receipt_number' => 'KRA-EXISTING-1',
            ]),
        ]);

        $this->artisan('etims:replay-failed-submissions')->assertSuccessful();

        $this->assertSame('KRA-EXISTING-1', $sale->fresh()->etims_receipt_number);
        $this->assertSame(1, $sale->fresh()->etims_replay_attempts);
        Bus::assertNothingDispatched();
        Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/SL-ETIMS-REPLAY-FOUND-001'));
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_replay_dispatches_only_after_lookup_misses_and_alerts_at_the_configured_cap(): void
    {
        $this->enableDigitax();
        config(['digitax.replay_max_attempts' => 1, 'digitax.replay_interval_minutes' => 1]);
        $sale = $this->makeReplaySale('SL-ETIMS-REPLAY-MISS-001');
        Bus::fake();
        Http::fake([
            '*/sale/digitax-business-a/SL-ETIMS-REPLAY-MISS-001' => Http::response(['message' => 'not found'], 404),
        ]);

        $this->artisan('etims:replay-failed-submissions')->assertSuccessful();

        $sale->refresh();
        $this->assertSame(1, $sale->etims_replay_attempts);
        $this->assertNotNull($sale->etims_replay_alerted_at);
        Bus::assertDispatched(SubmitEtimsInvoiceJob::class, fn ($job): bool => $job->queue === 'etims');
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_completed_sale_is_submitted_once_and_digitax_fields_are_saved(): void
    {
        $this->tenant->forceFill([
            'etims_enabled' => true,
            'etims_mode' => 'sandbox',
            'etims_digitax_business_id' => 'dt-business-123',
            'etims_api_key' => 'tenant-secret-api-key',
            'etims_callback_token' => CallbackToken::generate(),
        ])->save();
        $product = Product::query()->where('tenant_id', $this->tenant->id)->firstOrFail();
        $sale = Sale::query()->create([
            'tenant_id' => $this->tenant->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'user_id' => $this->owner->id,
            'sale_number' => 'SL-ETIMS-TEST-001',
            'status' => 'completed',
            'payment_status' => 'paid',
            'subtotal' => '100.00',
            'tax_total' => '13.79',
            'grand_total' => '100.00',
            'paid_total' => '100.00',
        ]);
        SaleItem::query()->create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => 'Fiscal test item',
            'quantity' => '1.0000',
            'unit_price' => '100.00',
            'tax_rate' => '16.00',
            'tax_amount' => '13.79',
            'total_price' => '100.00',
            'etims_tax_type_code' => 'B',
            'etims_item_class_code' => '99010000',
            'etims_item_type_code' => '2',
        ]);
        Http::fake([
            'https://api.digitax.tech/ke/v2/sale/dt-business-123/SL-ETIMS-TEST-001' => Http::response(['message' => 'not found'], 404),
            'https://api.digitax.tech/ke/v2/sales-with-items' => Http::response([
                'id' => 'digitax-sale-789',
                'status' => 'complete',
                'receipt_number' => 'KRA-12345',
                'etims_url' => 'https://verify.example/receipt/12345',
            ]),
        ]);

        $result = app(EtimsService::class)->issueInvoice((int) $this->tenant->id, $sale);

        $this->assertTrue($result->success);
        $this->assertSame('complete', $sale->fresh()->etims_status);
        $this->assertSame('KRA-12345', $sale->fresh()->etims_receipt_number);
        $this->assertSame('digitax-sale-789', $sale->fresh()->digitax_sale_id);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/sales-with-items')
            && data_get($request->data(), 'trader_invoice_number') === $sale->sale_number
            && data_get($request->data(), 'items.0.item_tax_type_code') === 'B');

        $this->actingAs($this->owner, 'web')->withSession([
            'active_shop_id' => $this->shop->id,
            'tenant_id' => $this->tenant->id,
        ])->get(route('tenant.pos.receipt', $sale))
            ->assertOk()
            ->assertSee('KRA PIN: '.$this->tenant->kra_pin)
            ->assertSee('KRA-12345')
            ->assertSee('eTIMS receipt QR code')
            ->assertSee('https://verify.example/receipt/12345');
    }

    public function test_digitax_callback_updates_only_the_sale_in_its_tenant(): void
    {
        $token = CallbackToken::generate();
        $this->tenant->forceFill([
            'etims_enabled' => true,
            'etims_digitax_business_id' => 'dt-business-123',
            'etims_api_key' => 'tenant-secret-api-key',
            'etims_callback_token' => $token,
            'etims_callback_token_hash' => CallbackToken::hash($token),
        ])->save();
        $sale = Sale::query()->create([
            'tenant_id' => $this->tenant->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'user_id' => $this->owner->id,
            'sale_number' => 'SL-ETIMS-CALLBACK-001',
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);

        $this->postJson(route('digitax.callback', ['token' => $token]), [
            'event' => 'sale.sync',
            'data' => [
                'id' => 'digitax-sale-callback-1',
                'trader_invoice_number' => $sale->sale_number,
                'queue_status' => 'COMPLETED',
                'receipt_number' => 'KRA-CALLBACK-1',
                'etims_url' => 'https://verify.example/receipt/callback-1',
            ],
        ])->assertOk()->assertJsonPath('status', 'complete');

        $this->assertSame('KRA-CALLBACK-1', $sale->fresh()->etims_receipt_number);
        $this->assertSame('digitax-sale-callback-1', $sale->fresh()->digitax_sale_id);
    }

    private function enableDigitax(): void
    {
        $this->tenant->forceFill([
            'etims_enabled' => true,
            'etims_mode' => 'sandbox',
            'etims_digitax_business_id' => 'digitax-business-a',
            'etims_api_key' => 'tenant-a-secret',
        ])->save();
    }

    private function makeReplaySale(string $saleNumber): Sale
    {
        return Sale::query()->create([
            'tenant_id' => $this->tenant->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'user_id' => $this->owner->id,
            'sale_number' => $saleNumber,
            'status' => 'completed',
            'payment_status' => 'paid',
            'etims_status' => 'failed',
        ]);
    }
}
