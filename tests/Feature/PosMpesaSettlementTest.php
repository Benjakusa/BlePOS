<?php

namespace Tests\Feature;

use App\Jobs\ReconcileMpesaTransactionJob;
use App\Models\CashierShift;
use App\Models\CatalogItem;
use App\Models\InventoryStock;
use App\Models\MpesaCredential;
use App\Models\MpesaTransaction;
use App\Models\PosHeldOrder;
use App\Models\Product;
use App\Models\Register;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\UnmatchedMpesaCallback;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\MpesaEncryptionService;
use App\Services\MpesaStkPushService;
use App\Services\SaleService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Database\Seeders\MpesaSandboxSeeder;
use Database\Seeders\RestaurantTenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PosMpesaSettlementTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private Shop $shop;

    private Register $register;

    private CashierShift $shift;

    private Product $product;

    private MpesaCredential $credential;

    private int $stkAttempt = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RestaurantTenantSeeder::class);
        $this->seed(MpesaSandboxSeeder::class);
        TenantContext::allowAllTenants();
        ShopContext::allowAllShops();

        $this->cashier = User::query()->where('email', 'restaurant.owner@blepos.co.ke')->firstOrFail();
        $this->shop = Shop::query()->where('tenant_id', $this->cashier->tenant_id)->firstOrFail();
        $this->register = Register::query()->where('shop_id', $this->shop->id)->firstOrFail();
        $this->shift = CashierShift::query()->create([
            'tenant_id' => $this->shop->tenant_id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'user_id' => $this->cashier->id,
            'shift_number' => 'SH-MPESA-001',
            'status' => 'open',
            'opening_float' => '0.00',
            'cash_sales' => '0.00',
            'mpesa_sales' => '0.00',
            'card_sales' => '0.00',
            'opened_at' => now(),
        ]);
        $this->product = Product::query()->create([
            'tenant_id' => $this->shop->tenant_id,
            'name' => 'STK Test Product',
            'sku' => 'STK-001',
            'cost_price' => '100.00',
            'selling_price' => '500.00',
            'tax_rate' => '0.00',
            'tax_type' => 'none',
            'track_stock' => true,
            'is_active' => true,
        ]);
        CatalogItem::create([
            'tenant_id' => $this->shop->tenant_id,
            'product_id' => $this->product->id,
            'selling_price' => '500.00',
            'tax_rate' => '0.00',
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);
        app(InventoryService::class)->receiveStock($this->product, $this->shop, 10, $this->cashier, 'STK-OPENING');
        $this->credential = MpesaCredential::query()
            ->where('owner_type', 'branch')->where('branch_id', $this->shop->id)->firstOrFail();

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-test-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => function () {
                $this->stkAttempt++;

                return Http::response([
                    'MerchantRequestID' => 'merchant-pos-'.$this->stkAttempt,
                    'CheckoutRequestID' => 'checkout-pos-'.$this->stkAttempt,
                    'ResponseCode' => '0',
                    'CustomerMessage' => 'STK sent',
                ], 200);
            },
        ]);
    }

    public function test_successful_callback_completes_sale_and_deducts_stock_once(): void
    {
        $transaction = $this->startStkSale();
        $sale = Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id);
        $pendingCheckout = array_reverse($sale->pending_checkout_data, true);
        $pendingCheckout['items'][0] = array_reverse($pendingCheckout['items'][0], true);
        $pendingCheckout['payments'][0] = array_reverse($pendingCheckout['payments'][0], true);
        $sale->forceFill(['pending_checkout_data' => $pendingCheckout])->save();

        $payload = $this->callbackPayload((int) $transaction->amount, $transaction);
        $callbackUrl = route('mpesa.callback', $this->credential->callback_token);

        $this->postJson($callbackUrl, $payload)->assertOk()->assertJsonPath('ResultCode', 0);
        $this->postJson($callbackUrl, $payload)->assertOk()->assertJsonPath('ResultCode', 0);

        $sale = Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id);
        $this->assertSame('completed', $sale->status);
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame('500.00', (string) $sale->paid_total);
        $this->assertSame('confirmed', $transaction->fresh()->status);
        $this->assertSame('QWE'.str_pad((string) $transaction->id, 8, '0', STR_PAD_LEFT), $sale->payments()->firstOrFail()->reference);
        $this->assertSame(9.0, $this->product->fresh()->getStockInShop($this->shop));
        $this->assertSame('500.00', (string) $this->shift->fresh()->mpesa_sales);
        $this->assertSame(1, $sale->payments()->count());
        $this->assertSame(1, $sale->items()->count());
        $this->assertSame('0.0000', (string) InventoryStock::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
    }

    public function test_split_tender_records_cash_and_settles_remaining_balance_by_mpesa(): void
    {
        $transaction = $this->startStkSale(cashAmount: '200.00');

        $this->assertSame('300.00', (string) $transaction->amount);
        $sale = Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id);
        $pendingPayments = $sale->pending_checkout_data['payments'];
        $this->assertSame(['cash', 'mpesa'], array_column($pendingPayments, 'method'));
        $this->assertSame(['200.00', '300.00'], array_column($pendingPayments, 'amount'));
        $this->assertSame([null, null], array_column($pendingPayments, 'reference'));
        $this->assertSame('pending_payment', $sale->status);
        $this->assertSame('0.00', (string) $this->shift->fresh()->cash_sales);

        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(300, $transaction))
            ->assertOk()->assertJsonPath('ResultCode', 0);

        $sale->refresh();
        $this->assertSame('completed', $sale->status);
        $this->assertSame('500.00', (string) $sale->paid_total);
        $this->assertSame([
            ['cash', '200.00'],
            ['mpesa', '300.00'],
        ], $sale->payments()->orderBy('id')->get(['payment_method', 'amount'])->map(fn ($payment) => [$payment->payment_method, (string) $payment->amount])->all());
        $this->assertSame('200.00', (string) $this->shift->fresh()->cash_sales);
        $this->assertSame('300.00', (string) $this->shift->fresh()->mpesa_sales);
        $this->assertSame(9.0, $this->product->fresh()->getStockInShop($this->shop));
    }

    public function test_callback_can_settle_a_payment_after_its_credential_is_deactivated(): void
    {
        $transaction = $this->startStkSale();
        $this->credential->forceFill(['is_active' => false])->save();

        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(500, $transaction))
            ->assertOk()->assertJsonPath('ResultCode', 0);

        $this->assertSame('confirmed', $transaction->fresh()->status);
        $this->assertSame('completed', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
    }

    public function test_encrypted_unmatched_callback_can_be_replayed_after_transaction_ids_are_repaired(): void
    {
        $transaction = $this->startStkSale();
        $payload = $this->callbackPayload(500, $transaction);
        $payload['Body']['stkCallback']['CheckoutRequestID'] = 'checkout-repaired';
        $payload['Body']['stkCallback']['MerchantRequestID'] = 'merchant-repaired';
        $rawPayload = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $payload)
            ->assertStatus(202)->assertJsonPath('ResultCode', 1);

        $unmatched = UnmatchedMpesaCallback::query()->firstOrFail();
        $this->assertSame('no_matching_pending_transaction', $unmatched->reason);
        $this->assertNotSame($rawPayload, $unmatched->payload_ciphertext);
        $transaction->forceFill([
            'checkout_request_id' => 'checkout-repaired',
            'merchant_request_id' => 'merchant-repaired',
        ])->save();

        $this->artisan('mpesa:reprocess-unmatched-callbacks', ['--id' => $unmatched->id])
            ->assertExitCode(0);

        $this->assertSame('processed', $unmatched->fresh()->processing_status);
        $this->assertNotNull($unmatched->fresh()->processed_at);
        $this->assertSame('confirmed', $transaction->fresh()->status);
        $this->assertSame('completed', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
    }

    public function test_amount_mismatch_does_not_complete_sale_or_change_stock(): void
    {
        $transaction = $this->startStkSale();

        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(501, $transaction))
            ->assertStatus(202)->assertJsonPath('ResultCode', 1);

        $sale = Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id);
        $this->assertSame('pending_payment', $sale->status);
        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertSame(10.0, $this->product->fresh()->getStockInShop($this->shop));
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
        $this->assertDatabaseHas('unmatched_mpesa_callbacks', ['reason' => 'amount_mismatch']);
    }

    public function test_timeout_keeps_stock_reserved_and_late_callback_can_still_settle(): void
    {
        Queue::fake();
        $transaction = $this->startStkSale();
        $this->travel(11)->minutes();
        $this->artisan('mpesa:expire-pending-transactions')->assertExitCode(0);

        $this->assertSame('unknown', $transaction->fresh()->status);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->cashier->id]);
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
        Queue::assertPushed(ReconcileMpesaTransactionJob::class);
        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(500, $transaction))
            ->assertOk()->assertJsonPath('ResultCode', 0);

        $this->assertSame('completed', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
        $this->assertSame(9.0, $this->product->fresh()->getStockInShop($this->shop));
        $this->assertSame('0.0000', (string) InventoryStock::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
    }

    public function test_query_success_waits_for_callback_receipt_then_settles_once(): void
    {
        $transaction = $this->startStkSale();
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-test-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'ResultCode' => '0',
                'ResultDesc' => 'The service request is processed successfully.',
                'MerchantRequestID' => $transaction->merchant_request_id,
                'CheckoutRequestID' => $transaction->checkout_request_id,
            ], 200),
        ]);

        (new ReconcileMpesaTransactionJob($transaction->id, $transaction->tenant_id))->handle(
            app(MpesaStkPushService::class),
            app(SaleService::class),
        );

        $transaction->refresh();
        $sale = Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id);
        $stock = InventoryStock::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->firstOrFail();
        $this->assertSame('succeeded_pending_receipt', $transaction->status);
        $this->assertNull($transaction->provider_receipt);
        $this->assertSame('pending_payment', $sale->status);
        $this->assertSame(10.0, $this->product->fresh()->getStockInShop($this->shop));
        $this->assertSame('1.0000', (string) $stock->reserved_quantity);

        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(500, $transaction))
            ->assertOk()->assertJsonPath('ResultCode', 0);

        $transaction->refresh();
        $this->assertSame('confirmed', $transaction->status);
        $this->assertSame('QWE'.str_pad((string) $transaction->id, 8, '0', STR_PAD_LEFT), $transaction->provider_receipt);
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame(1, $sale->payments()->count());
        $this->assertSame(9.0, $this->product->fresh()->getStockInShop($this->shop));
        $this->assertSame('0.0000', (string) $stock->fresh()->reserved_quantity);
    }

    public function test_stk_query_still_processing_keeps_attempt_and_stock_reservation_open(): void
    {
        $transaction = $this->startStkSale();
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-test-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'ResultCode' => '4999',
                'ResultDesc' => 'The transaction is still under processing.',
                'MerchantRequestID' => $transaction->merchant_request_id,
                'CheckoutRequestID' => $transaction->checkout_request_id,
            ], 200),
        ]);

        try {
            (new ReconcileMpesaTransactionJob($transaction->id, $transaction->tenant_id))->handle(
                app(MpesaStkPushService::class),
                app(SaleService::class),
            );
            $this->fail('An in-progress STK Query result must retry instead of marking the payment failed.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('still reports an in-progress payment', $exception->getMessage());
        }

        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertSame('pending_payment', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
    }

    public function test_ambiguous_stk_network_failure_keeps_attempt_unknown_and_stock_reserved(): void
    {
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-test-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => fn () => throw new ConnectionException('Simulated network timeout.'),
        ]);

        $response = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ], ['Idempotency-Key' => 'pos-stk-ambiguous-timeout']);
        $response->assertAccepted()->assertJsonPath('status', 'unknown');
        $transaction = MpesaTransaction::query()->where('sale_id', $response->json('sale_id'))->firstOrFail();

        $this->assertSame('unknown', $transaction->fresh()->status);
        $this->assertSame('pending_payment', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
    }

    public function test_stk_gateway_server_error_keeps_attempt_unknown_and_stock_reserved(): void
    {
        Http::swap(new HttpFactory);
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-server-error-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response(['errorMessage' => 'Upstream timeout'], 503),
        ]);

        $response = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ], ['Idempotency-Key' => 'pos-stk-server-error']);

        $response->assertAccepted()->assertJsonPath('status', 'unknown');
        $transaction = MpesaTransaction::query()->where('sale_id', $response->json('sale_id'))->firstOrFail();
        $this->assertSame('unknown', $transaction->status);
        $this->assertSame('pending_payment', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
    }

    public function test_stk_provider_rejection_marks_attempt_failed_and_releases_reservation(): void
    {
        Http::swap(new HttpFactory);
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-rejection-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'ResponseCode' => '1',
                'ResponseDescription' => 'Invalid passkey or shortcode.',
            ], 400),
        ]);

        $response = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ], ['Idempotency-Key' => 'pos-stk-provider-rejection']);

        $response->assertStatus(422)->assertJsonPath('status', 'failed');
        $transaction = MpesaTransaction::query()->where('sale_id', $response->json('sale_id'))->firstOrFail();
        $this->assertSame('failed', $transaction->status);
        $this->assertSame('pending_payment', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
        $this->assertSame('0.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
    }

    public function test_oauth_rejection_marks_attempt_failed_and_releases_pos_reservation(): void
    {
        Cache::flush();
        Http::swap(new HttpFactory);
        Http::fake(fn ($request) => str_contains($request->url(), '/oauth/v1/generate')
            ? Http::response(['error' => 'invalid_client'], 401)
            : Http::response(['unexpected' => true], 500));

        $response = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ], ['Idempotency-Key' => 'pos-stk-oauth-rejection']);

        $response->assertStatus(422);
        $transaction = MpesaTransaction::query()->firstOrFail();
        $this->assertSame('failed', $transaction->status);
        $this->assertSame('0.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
    }

    public function test_expired_oauth_token_is_refreshed_before_safe_stk_retry(): void
    {
        $this->credential->forceFill([
            'consumer_key' => app(MpesaEncryptionService::class)->encrypt('refresh-test-'.$this->credential->uuid),
        ])->save();
        Cache::flush();
        Http::swap(new HttpFactory);
        $oauthRequests = 0;
        $stkRequests = 0;
        Http::fake(function ($request) use (&$oauthRequests, &$stkRequests) {
            if (str_contains($request->url(), '/oauth/v1/generate')) {
                $oauthRequests++;

                return Http::response(['access_token' => $oauthRequests === 1 ? 'expired-test-token' : 'fresh-test-token'], 200);
            }
            if (str_contains($request->url(), '/mpesa/stkpush/v1/processrequest')) {
                $stkRequests++;

                return $stkRequests === 1
                    ? Http::response(['errorCode' => '401.001.01'], 401)
                    : Http::response([
                        'MerchantRequestID' => 'merchant-refreshed-token',
                        'CheckoutRequestID' => 'checkout-refreshed-token',
                        'ResponseCode' => '0',
                        'CustomerMessage' => 'STK sent',
                    ], 200);
            }

            return Http::response(['unexpected' => true], 500);
        });

        $transaction = $this->startStkSale();

        $this->assertSame('pending', $transaction->fresh()->status);
        $oauthRequests = Http::recorded(fn ($request) => str_contains($request->url(), '/oauth/v1/generate'));
        $stkRequests = Http::recorded(fn ($request) => str_contains($request->url(), '/mpesa/stkpush/v1/processrequest'));
        $this->assertCount(2, $oauthRequests);
        $this->assertCount(2, $stkRequests);
        $this->assertSame('Bearer expired-test-token', $stkRequests->first()[0]->header('Authorization')[0]);
        $this->assertSame('Bearer fresh-test-token', $stkRequests->last()[0]->header('Authorization')[0]);
    }

    public function test_rotating_consumer_secret_uses_a_new_oauth_cache_entry(): void
    {
        Http::swap(new HttpFactory);
        $oauthRequests = 0;
        $stkRequests = 0;
        Http::fake(function ($request) use (&$oauthRequests, &$stkRequests) {
            if (str_contains($request->url(), '/oauth/v1/generate')) {
                $oauthRequests++;

                return Http::response(['access_token' => 'rotation-token-'.$oauthRequests], 200);
            }
            if (str_contains($request->url(), '/mpesa/stkpush/v1/processrequest')) {
                $stkRequests++;

                return Http::response([
                    'MerchantRequestID' => 'merchant-rotation-'.$stkRequests,
                    'CheckoutRequestID' => 'checkout-rotation-'.$stkRequests,
                    'ResponseCode' => '0',
                    'CustomerMessage' => 'STK sent',
                ], 200);
            }

            return Http::response(['unexpected' => true], 500);
        });

        $first = $this->startStkSale(idempotencyKey: 'pos-stk-rotation-first');
        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(500, $first))
            ->assertOk()->assertJsonPath('ResultCode', 0);

        $this->credential->forceFill([
            'consumer_secret' => app(MpesaEncryptionService::class)->encrypt('rotated-secret-'.$this->credential->uuid),
        ])->save();
        $this->startStkSale(idempotencyKey: 'pos-stk-rotation-second', expectedOnHand: 9.0);

        $this->assertSame(2, $oauthRequests);
        $this->assertSame(2, $stkRequests);
    }

    public function test_invalid_phone_and_fractional_mpesa_split_are_rejected_without_charge(): void
    {
        $fractionalSplit = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'cash_amount' => '199.50',
            'phone_number' => '0712345678',
        ], ['Idempotency-Key' => 'pos-stk-fractional-split']);
        $fractionalSplit->assertStatus(422);
        $this->assertSame(0, Sale::withoutGlobalScopes()->count());
        $this->assertSame(0, MpesaTransaction::query()->count());

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-test-token'], 200),
        ]);
        $invalidPhone = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => 'call 0712345678',
        ], ['Idempotency-Key' => 'pos-stk-invalid-phone']);
        $invalidPhone->assertStatus(422);
        $this->assertSame(0, MpesaTransaction::query()->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/mpesa/stkpush/v1/processrequest'));
    }

    public function test_reconciliation_job_cannot_load_a_transaction_from_another_tenant(): void
    {
        $transaction = $this->startStkSale();
        $requestCount = Http::recorded()->count();

        (new ReconcileMpesaTransactionJob($transaction->id, $transaction->tenant_id + 1))->handle(
            app(MpesaStkPushService::class),
            app(SaleService::class),
        );

        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertSame($requestCount, Http::recorded()->count());
    }

    public function test_query_failure_marks_attempt_failed_and_releases_reserved_stock(): void
    {
        $transaction = $this->startStkSale();
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-test-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'ResultCode' => '1032',
                'ResultDesc' => 'Request cancelled by the user.',
                'MerchantRequestID' => $transaction->merchant_request_id,
                'CheckoutRequestID' => $transaction->checkout_request_id,
            ], 200),
        ]);

        (new ReconcileMpesaTransactionJob($transaction->id, $transaction->tenant_id))->handle(
            app(MpesaStkPushService::class),
            app(SaleService::class),
        );

        $this->assertSame('failed', $transaction->fresh()->status);
        $this->assertSame('1032', $transaction->fresh()->result_code);
        $this->assertSame('0.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
        $this->assertSame(10.0, $this->product->fresh()->getStockInShop($this->shop));
        $this->assertFalse(MpesaTransaction::query()->where('sale_id', $transaction->sale_id)
            ->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)->exists());
    }

    public function test_manual_review_after_query_success_keeps_reserved_stock(): void
    {
        $transaction = $this->startStkSale();
        $transaction->forceFill([
            'status' => MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT,
            'result_code' => '0',
            'reconciled_at' => now()->subMinutes(31),
        ])->save();

        $this->artisan('mpesa:expire-pending-transactions')->assertExitCode(0);

        $transaction->refresh();
        $stock = InventoryStock::withoutGlobalScopes()->where('shop_id', $this->shop->id)
            ->where('product_id', $this->product->id)->firstOrFail();
        $this->assertSame(MpesaTransaction::STATUS_MANUAL_REVIEW, $transaction->status);
        $this->assertNotNull($transaction->manual_review_at);
        $this->assertSame('1.0000', (string) $stock->reserved_quantity);
        $this->assertSame(10.0, $this->product->fresh()->getStockInShop($this->shop));
    }

    public function test_exhausted_reconciliation_retries_escalate_attempt_without_releasing_stock(): void
    {
        $transaction = $this->startStkSale();

        (new ReconcileMpesaTransactionJob($transaction->id, $transaction->tenant_id))->failed(
            new \RuntimeException('Simulated exhausted provider-query retries.')
        );

        $this->assertSame(MpesaTransaction::STATUS_UNKNOWN, $transaction->fresh()->status);
        $this->assertNotNull($transaction->fresh()->manual_review_at);
        $this->assertSame('pending_payment', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
    }

    public function test_server_rejects_a_direct_new_stk_post_for_unknown_or_query_success_checkout(): void
    {
        $transaction = $this->startStkSale();
        $transaction->forceFill(['status' => MpesaTransaction::STATUS_UNKNOWN])->save();
        $this->assertDirectStkRetryRejected($transaction);

        $transaction->forceFill([
            'status' => MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT,
            'reconciled_at' => now(),
            'result_code' => '0',
        ])->save();
        $this->assertDirectStkRetryRejected($transaction);

        $this->assertSame(1, MpesaTransaction::query()->where('sale_id', $transaction->sale_id)->count());
        $this->assertSame(1, Sale::withoutGlobalScopes()->whereKey($transaction->sale_id)->count());
    }

    public function test_success_callback_after_query_failure_is_flagged_for_refund_review(): void
    {
        $failedAttempt = $this->startStkSale();
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-test-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'ResultCode' => '1032',
                'ResultDesc' => 'Request cancelled by the user.',
                'MerchantRequestID' => $failedAttempt->merchant_request_id,
                'CheckoutRequestID' => $failedAttempt->checkout_request_id,
            ], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => function () {
                $this->stkAttempt++;

                return Http::response([
                    'MerchantRequestID' => 'merchant-pos-'.$this->stkAttempt,
                    'CheckoutRequestID' => 'checkout-pos-'.$this->stkAttempt,
                    'ResponseCode' => '0',
                    'CustomerMessage' => 'STK sent',
                ], 200);
            },
        ]);
        (new ReconcileMpesaTransactionJob($failedAttempt->id, $failedAttempt->tenant_id))->handle(
            app(MpesaStkPushService::class),
            app(SaleService::class),
        );

        $this->assertSame(MpesaTransaction::STATUS_FAILED, $failedAttempt->fresh()->status);
        $this->assertSame('0.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
        $this->assertFalse(MpesaTransaction::query()->where('sale_id', $failedAttempt->sale_id)
            ->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)->exists());

        $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ], ['Idempotency-Key' => 'pos-stk-test-001'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('transaction_id', $failedAttempt->id);

        $retryAttempt = $this->startStkSale(idempotencyKey: 'pos-stk-retry-001', saleId: $failedAttempt->sale_id);
        $this->assertNotSame($failedAttempt->id, $retryAttempt->id);
        $this->assertSame($failedAttempt->sale_id, $retryAttempt->sale_id);
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));

        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(500, $failedAttempt))
            ->assertOk()->assertJsonPath('ResultDesc', 'Payment arrived after reconciliation failure; refund review is required.');

        $this->assertSame(MpesaTransaction::STATUS_REFUND_REQUIRED, $failedAttempt->fresh()->status);
        $this->assertSame(MpesaTransaction::STATUS_PENDING, $retryAttempt->fresh()->status);
        $this->assertSame('pending_payment', Sale::withoutGlobalScopes()->findOrFail($failedAttempt->sale_id)->status);
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
        $this->assertSame('QWE'.str_pad((string) $failedAttempt->id, 8, '0', STR_PAD_LEFT), $failedAttempt->fresh()->provider_receipt);

        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(500, $failedAttempt))
            ->assertOk()->assertJsonPath('ResultDesc', 'Duplicate callback acknowledged.');
        $this->assertSame(MpesaTransaction::STATUS_REFUND_REQUIRED, $failedAttempt->fresh()->status);
    }

    public function test_late_payment_from_failed_attempt_is_refunded_while_retry_can_settle(): void
    {
        $first = $this->startStkSale();
        app(SaleService::class)->markMpesaAttemptFailed($first->id, '1032', 'Request cancelled.');
        $second = $this->startStkSale(idempotencyKey: 'pos-stk-retry-002', saleId: $first->sale_id);
        $this->assertSame($first->sale_id, $second->sale_id);

        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(500, $first))
            ->assertOk()->assertJsonPath('ResultDesc', 'Payment arrived after reconciliation failure; refund review is required.');
        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(500, $second))
            ->assertOk()->assertJsonPath('ResultDesc', 'Payment confirmed.');

        $this->assertSame('completed', Sale::withoutGlobalScopes()->findOrFail($first->sale_id)->status);
        $this->assertSame('refund_required', $first->fresh()->status);
        $this->assertSame('confirmed', $second->fresh()->status);
        $this->assertSame('QWE'.str_pad((string) $second->id, 8, '0', STR_PAD_LEFT), $second->fresh()->provider_receipt);
        $this->assertSame(9.0, $this->product->fresh()->getStockInShop($this->shop));
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->cashier->id]);
        $this->artisan('mpesa:report-unsettled-sales')->assertExitCode(1);
    }

    public function test_out_of_stock_at_callback_flags_paid_attempt_for_refund_and_releases_reservation(): void
    {
        $transaction = $this->startStkSale();
        InventoryStock::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->update(['quantity' => '0.0000']);

        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(500, $transaction))
            ->assertOk()->assertJsonPath('ResultDesc', 'Payment received; settlement requires refund review.');

        $this->assertSame('pending_payment', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
        $this->assertSame('refund_required', $transaction->fresh()->status);
        $this->assertSame('0.0000', (string) InventoryStock::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->cashier->id]);
    }

    public function test_same_idempotency_key_returns_the_original_transaction_without_another_stk_request(): void
    {
        $transaction = $this->startStkSale();
        $response = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ], ['Idempotency-Key' => 'pos-stk-test-001']);

        $response->assertAccepted();
        $this->assertSame(1, Sale::withoutGlobalScopes()->where('tenant_id', $this->shop->tenant_id)->count());
        $this->assertSame(1, MpesaTransaction::query()->where('sale_id', $transaction->sale_id)->count());
        $this->assertSame($transaction->id, $response->json('transaction_id'));
        $this->assertSame(1, $this->stkAttempt);
    }

    public function test_reusing_pos_stk_idempotency_key_with_a_different_phone_is_rejected(): void
    {
        $transaction = $this->startStkSale();
        $response = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0711111111',
        ], ['Idempotency-Key' => 'pos-stk-test-001']);

        $response->assertStatus(409);
        $this->assertSame(1, $this->stkAttempt);
        $this->assertSame(1, MpesaTransaction::query()->where('sale_id', $transaction->sale_id)->count());
    }

    public function test_late_failure_callback_and_reconciliation_cannot_overwrite_confirmed_sale(): void
    {
        $transaction = $this->startStkSale();
        $callbackUrl = route('mpesa.callback', $this->credential->callback_token);

        $this->postJson($callbackUrl, $this->callbackPayload(500, $transaction))
            ->assertOk()->assertJsonPath('ResultCode', 0);

        $failedPayload = $this->callbackPayload(500, $transaction);
        $failedPayload['Body']['stkCallback']['ResultCode'] = 1032;
        $failedPayload['Body']['stkCallback']['ResultDesc'] = 'Late failure';
        $this->postJson($callbackUrl, $failedPayload)
            ->assertOk()->assertJsonPath('ResultDesc', 'Duplicate callback acknowledged.');

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-test-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'ResultCode' => '1032',
                'ResultDesc' => 'Cancelled',
                'MerchantRequestID' => $transaction->merchant_request_id,
                'CheckoutRequestID' => $transaction->checkout_request_id,
            ], 200),
        ]);
        (new ReconcileMpesaTransactionJob($transaction->id, $transaction->tenant_id))->handle(
            app(MpesaStkPushService::class),
            app(SaleService::class),
        );

        $this->assertSame(MpesaTransaction::STATUS_CONFIRMED, $transaction->fresh()->status);
        $this->assertSame('completed', Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id)->status);
        $this->assertSame(9.0, $this->product->fresh()->getStockInShop($this->shop));
    }

    public function test_duplicate_provider_receipt_across_transactions_is_rejected_and_stored_unmatched(): void
    {
        $first = $this->startStkSale(idempotencyKey: 'pos-stk-dup-receipt-1');
        $callbackUrl = route('mpesa.callback', $this->credential->callback_token);
        $firstPayload = $this->callbackPayload(500, $first);
        $this->postJson($callbackUrl, $firstPayload)->assertOk()->assertJsonPath('ResultCode', 0);

        $second = $this->startStkSale(idempotencyKey: 'pos-stk-dup-receipt-2', expectedOnHand: 9.0);
        $replayPayload = $this->callbackPayload(500, $second);
        $replayPayload['Body']['stkCallback']['CallbackMetadata']['Item'][1]['Value'] = $first->fresh()->provider_receipt;

        $this->postJson($callbackUrl, $replayPayload)
            ->assertStatus(202)->assertJsonPath('ResultCode', 1);

        $this->assertSame(MpesaTransaction::STATUS_PENDING, $second->fresh()->status);
        $this->assertNull($second->fresh()->provider_receipt);
        $this->assertSame('pending_payment', Sale::withoutGlobalScopes()->findOrFail($second->sale_id)->status);
        $this->assertDatabaseHas('unmatched_mpesa_callbacks', ['reason' => 'duplicate_provider_receipt']);
    }

    public function test_timed_out_transaction_exhausting_reconciliation_marks_manual_review_and_holds_stock(): void
    {
        $transaction = $this->startStkSale();
        $transaction->forceFill(['status' => MpesaTransaction::STATUS_TIMED_OUT])->save();

        (new ReconcileMpesaTransactionJob($transaction->id, $transaction->tenant_id))->failed(
            new \RuntimeException('Simulated exhausted retries after timeout.')
        );

        $this->assertSame(MpesaTransaction::STATUS_UNKNOWN, $transaction->fresh()->status);
        $this->assertNotNull($transaction->fresh()->manual_review_at);
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
    }

    public function test_held_order_idempotent_replay_returns_original_transaction_without_409(): void
    {
        $held = PosHeldOrder::query()->create([
            'tenant_id' => $this->shop->tenant_id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'cashier_shift_id' => $this->shift->id,
            'user_id' => $this->cashier->id,
            'order_number' => 'HLD-MPESA-001',
            'status' => 'held',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ]);

        $payload = [
            'held_order_id' => $held->id,
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ];

        $first = $this->actingAs($this->cashier, 'web')->postJson(
            route('tenant.pos.mpesa.stk-push'),
            $payload,
            ['Idempotency-Key' => 'pos-held-replay-001']
        );
        $first->assertAccepted();

        $replay = $this->actingAs($this->cashier, 'web')->postJson(
            route('tenant.pos.mpesa.stk-push'),
            $payload,
            ['Idempotency-Key' => 'pos-held-replay-001']
        );
        $replay->assertAccepted()->assertJsonPath('transaction_id', $first->json('transaction_id'));
        $this->assertSame(1, $this->stkAttempt);
    }

    public function test_module_stk_push_is_idempotent_and_module_consumption_is_single_use(): void
    {
        $tenant = Tenant::query()->findOrFail($this->shop->tenant_id);
        $tenant->update(['industry' => 'parcel-delivery']);
        $destShop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $parcelPayload = [
            'destination_shop_id' => $destShop->id,
            'sender_name' => 'Alice Sender',
            'sender_phone' => '0712000001',
            'recipient_name' => 'Bob Recipient',
            'recipient_phone' => '0712000002',
            'contents' => 'Documents',
            'weight_kg' => '1.5',
            'service_level' => 'standard',
            'fee' => '350',
            'payment_method' => 'mpesa',
        ];

        $first = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.module-stk-push'), [
            'operation' => 'parcel_intake',
            'phone_number' => '0712345678',
            'payload' => $parcelPayload,
        ], ['Idempotency-Key' => 'parcel-stk-001']);
        $first->assertAccepted()->assertJsonPath('status', 'initiated');
        $txId = $first->json('transaction_id');

        $replay = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.module-stk-push'), [
            'operation' => 'parcel_intake',
            'phone_number' => '0712345678',
            'payload' => $parcelPayload,
        ], ['Idempotency-Key' => 'parcel-stk-001']);
        $replay->assertAccepted()->assertJsonPath('transaction_id', $txId);
        $this->assertSame(1, $this->stkAttempt);

        $tx = MpesaTransaction::query()->findOrFail($txId);
        $this->postJson(route('mpesa.callback', $this->credential->callback_token), $this->callbackPayload(350, $tx))
            ->assertOk();

        $this->actingAs($this->cashier, 'web')->postJson(
            route('tenant.pos.parcels.intake'),
            $parcelPayload + ['mpesa_transaction_id' => $txId]
        )->assertOk()->assertJsonPath('success', true);

        // Replaying parcel intake with the consumed M-Pesa transaction must fail with 409
        $this->actingAs($this->cashier, 'web')->postJson(
            route('tenant.pos.parcels.intake'),
            $parcelPayload + ['mpesa_transaction_id' => $txId]
        )->assertStatus(409);

        $this->assertSame('350.00', (string) $this->shift->fresh()->mpesa_sales);
    }

    public function test_sandbox_174379_coerces_buy_goods_to_paybill_and_allows_any_configured_tenant_to_initiate(): void
    {
        $gymTenant = Tenant::factory()->create(['industry' => 'gym-fitness', 'status' => 'active']);
        $gymShop = Shop::factory()->create(['tenant_id' => $gymTenant->id]);
        $gymRegister = Register::create([
            'tenant_id' => $gymTenant->id,
            'shop_id' => $gymShop->id,
            'name' => 'Gym Desk',
            'code' => 'GYM-01',
            'is_active' => true,
        ]);
        $gymOwner = User::factory()->forTenant($gymTenant)->create();
        $gymRole = TenantRole::query()->create([
            'tenant_id' => $gymTenant->id,
            'name' => 'Owner',
            'slug' => 'owner-gym-'.uniqid(),
            'description' => 'Owner',
        ]);
        $perm = TenantPermission::firstOrCreate(
            ['name' => 'pos.sale.create'],
            ['group' => 'pos', 'description' => 'Create POS sale']
        );
        $gymRole->permissions()->attach($perm->id);
        $gymOwner->roles()->attach($gymRole->id);
        $gymOwner->shops()->attach($gymShop->id, ['is_primary' => true]);
        CashierShift::create([
            'tenant_id' => $gymTenant->id,
            'shop_id' => $gymShop->id,
            'register_id' => $gymRegister->id,
            'user_id' => $gymOwner->id,
            'shift_number' => 'SHF-GYM-99',
            'status' => 'open',
            'opening_float' => 0,
            'expected_cash' => 0,
            'opened_at' => now(),
        ]);

        // Legacy/misconfigured sandbox 174379 row with CustomerBuyGoodsOnline & is_default = false
        $enc = app(MpesaEncryptionService::class);
        MpesaCredential::create([
            'owner_type' => 'tenant',
            'owner_id' => $gymTenant->id,
            'tenant_id' => $gymTenant->id,
            'branch_id' => null,
            'environment' => 'sandbox',
            'shortcode' => '174379',
            'transaction_type' => 'CustomerBuyGoodsOnline',
            'passkey' => $enc->encrypt('gym-passkey'),
            'consumer_key' => $enc->encrypt('gym-ck'),
            'consumer_secret' => $enc->encrypt('gym-cs'),
            'callback_url' => 'https://example.test/gym-cb',
            'is_active' => true,
            'is_default' => false,
        ]);

        $capturedTransactionType = null;
        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'gym-tok', 'expires_in' => '3599'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => function ($request) use (&$capturedTransactionType) {
                $capturedTransactionType = $request->data()['TransactionType'] ?? null;

                return Http::response([
                    'MerchantRequestID' => 'mr_gym_fix_1',
                    'CheckoutRequestID' => 'ws_CO_gym_fix_1',
                    'ResponseCode' => '0',
                    'ResponseDescription' => 'Success',
                    'CustomerMessage' => 'Success. Request accepted for processing',
                ], 200);
            },
        ]);

        $this->actingAs($gymOwner, 'web')
            ->withSession(['tenant_id' => $gymTenant->id, 'active_shop_id' => $gymShop->id])
            ->postJson(route('tenant.pos.mpesa.module-stk-push'), [
                'operation' => 'gym_day_pass',
                'phone_number' => '0722839617',
                'payload' => [
                    'action_type' => 'day_pass',
                    'name' => 'Benard',
                    'phone' => '0722839617',
                    'amount' => '300',
                    'payment_method' => 'mpesa',
                ],
            ], ['Idempotency-Key' => 'gym-sandbox-fix-1'])
            ->assertStatus(202)
            ->assertJsonPath('status', 'initiated');

        $this->assertSame('CustomerPayBillOnline', $capturedTransactionType);
    }

    public function test_pos_operator_can_fetch_daraja_failure_status_to_resend_or_fetch_confirmed_manual_callback(): void
    {
        $transaction = $this->startStkSale('0.00', 'pos-fetch-test-001');

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'tok-fetch', 'expires_in' => '3599'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpushquery/v1/query' => Http::response([
                'ResponseCode' => '0',
                'ResponseDescription' => 'The service request has been accepted successsfully',
                'MerchantRequestID' => $transaction->merchant_request_id,
                'CheckoutRequestID' => $transaction->checkout_request_id,
                'ResultCode' => '1032',
                'ResultDesc' => 'Request cancelled by user',
            ], 200),
        ]);

        // 1. Fetching an active transaction that Daraja reports failed updates status cleanly so operator sees reason and can resend
        $this->actingAs($this->cashier, 'web')
            ->postJson(route('tenant.pos.mpesa.fetch'), [
                'transaction_id' => $transaction->id,
                'sale_id' => $transaction->sale_id,
            ])
            ->assertOk()
            ->assertJsonPath('transaction_status', MpesaTransaction::STATUS_FAILED)
            ->assertJsonPath('retry_allowed', true)
            ->assertJsonPath('result_description', 'Request cancelled by user');

        // 2. Resending against the same sale settles via callback; manual receipt fetch also verifies unmatched or confirmed receipts safely
        $secondTx = $this->startStkSale('0.00', 'pos-fetch-test-002', 10.0, $transaction->sale_id);

        // Unverified manual receipt reference must never confirm
        $this->actingAs($this->cashier, 'web')
            ->postJson(route('tenant.pos.mpesa.fetch'), [
                'sale_id' => $secondTx->sale_id,
                'reference' => 'FAKE12345',
            ])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('found', false);

        // Once verified callback arrives (even if stored as unmatched first), Fetch by receipt settles/returns confirmed
        $rawPayload = json_encode($this->callbackPayload(500, $secondTx), JSON_THROW_ON_ERROR);
        UnmatchedMpesaCallback::query()->create([
            'mpesa_credential_id' => $this->credential->id,
            'callback_hash' => hash('sha256', $rawPayload),
            'reason' => 'transient_retry_test',
            'result_code' => '0',
            'payload_ciphertext' => Crypt::encryptString($rawPayload),
            'processing_status' => 'pending',
            'received_at' => now(),
        ]);
        $receiptCode = 'QWE'.str_pad((string) $secondTx->id, 8, '0', STR_PAD_LEFT);

        $this->actingAs($this->cashier, 'web')
            ->postJson(route('tenant.pos.mpesa.fetch'), [
                'sale_id' => $secondTx->sale_id,
                'reference' => $receiptCode,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('transaction_status', MpesaTransaction::STATUS_CONFIRMED)
            ->assertJsonPath('provider_receipt', $receiptCode)
            ->assertJsonPath('sale_status', 'completed');
    }

    private function startStkSale(string $cashAmount = '0.00', string $idempotencyKey = 'pos-stk-test-001', float $expectedOnHand = 10.0, ?int $saleId = null): MpesaTransaction
    {
        $payload = [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ];
        if ($saleId !== null) {
            $payload['sale_id'] = $saleId;
        }
        if (bccomp($cashAmount, '0.00', 2) > 0) {
            $payload['cash_amount'] = $cashAmount;
        }
        $response = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), $payload, ['Idempotency-Key' => $idempotencyKey]);

        $response->assertStatus(202, $response->getContent())->assertJsonPath('success', true);
        $transaction = MpesaTransaction::query()->where('sale_id', $response->json('sale_id'))->latest('id')->firstOrFail();
        $this->assertDatabaseHas('sales', ['id' => $response->json('sale_id'), 'status' => 'pending_payment']);
        $this->assertSame($expectedOnHand, $this->product->fresh()->getStockInShop($this->shop));
        $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('product_id', $this->product->id)->value('reserved_quantity'));
        $this->assertNull($this->credential->fresh()->getRawOriginal('callback_token'));
        $this->assertSame(hash('sha256', $this->credential->callback_token), $this->credential->fresh()->callback_token_hash);

        return $transaction;
    }

    private function assertDirectStkRetryRejected(MpesaTransaction $transaction): void
    {
        $response = $this->actingAs($this->cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $this->shift->id,
            'shop_id' => $this->shop->id,
            'register_id' => $this->register->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ], ['Idempotency-Key' => 'pos-stk-test-001']);

        $response->assertAccepted()->assertJsonPath('transaction_id', $transaction->id);
        $this->assertSame(1, $this->stkAttempt);
    }

    private function callbackPayload(int $amount, MpesaTransaction $transaction): array
    {
        return [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => $transaction->merchant_request_id,
                'CheckoutRequestID' => $transaction->checkout_request_id,
                'ResultCode' => 0,
                'ResultDesc' => 'Success',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => $amount],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'QWE'.str_pad((string) $transaction->id, 8, '0', STR_PAD_LEFT)],
                    ['Name' => 'TransactionDate', 'Value' => now()->format('YmdHis')],
                ]],
            ]],
        ];
    }
}
