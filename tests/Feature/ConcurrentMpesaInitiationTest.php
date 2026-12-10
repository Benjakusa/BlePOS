<?php

namespace Tests\Feature;

use App\Http\Controllers\MpesaCallbackController;
use App\Models\CashierShift;
use App\Models\CatalogItem;
use App\Models\InventoryStock;
use App\Models\MpesaCredential;
use App\Models\MpesaTransaction;
use App\Models\Product;
use App\Models\Register;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MpesaEncryptionService;
use App\Services\MpesaStkPushService;
use App\Services\PlatformBillingService;
use App\Services\SaleService;
use App\Services\TenantContext;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConcurrentMpesaInitiationTest extends TestCase
{
    public function test_parallel_branch_payments_stay_scoped_and_duplicate_stk_for_one_sale_is_blocked(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite does not model the row locks this test exercises.');
        }
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('The payment concurrency test requires pcntl on the MySQL/PostgreSQL CI runner.');
        }

        $suffix = strtoupper(Str::random(10));
        $encryption = app(MpesaEncryptionService::class);
        $tenants = [];
        $shops = [];
        $registers = [];
        $shifts = [];
        $users = [];
        $products = [];
        $sales = [];
        $credentials = [];
        $childPids = [];
        $directory = sys_get_temp_dir().'/blepos-mpesa-concurrency-'.Str::uuid();
        mkdir($directory, 0700, true);
        $gatePath = $directory.'/go';

        try {
            $tenants[0] = Tenant::factory()->create(['slug' => 'mpesa-a-'.$suffix]);
            $tenants[1] = Tenant::factory()->create(['slug' => 'mpesa-b-'.$suffix]);
            $shops[0] = Shop::factory()->create(['tenant_id' => $tenants[0]->id, 'code' => 'A1-'.$suffix]);
            $shops[1] = Shop::factory()->create(['tenant_id' => $tenants[0]->id, 'code' => 'A2-'.$suffix]);
            $shops[2] = Shop::factory()->create(['tenant_id' => $tenants[1]->id, 'code' => 'B1-'.$suffix]);

            $saleService = app(SaleService::class);
            foreach ($shops as $index => $shop) {
                $tenant = $tenants[$index === 2 ? 1 : 0];
                $registers[$index] = Register::query()->create([
                    'tenant_id' => $tenant->id,
                    'shop_id' => $shop->id,
                    'name' => 'M-Pesa concurrency register '.$suffix.'-'.$index,
                    'code' => 'MP-'.$suffix.'-'.$index,
                    'is_active' => true,
                ]);
                $users[$index] = User::factory()->forTenant($tenant)->create();
                $shifts[$index] = CashierShift::query()->create([
                    'tenant_id' => $tenant->id,
                    'shop_id' => $shop->id,
                    'register_id' => $registers[$index]->id,
                    'user_id' => $users[$index]->id,
                    'shift_number' => 'SH-'.$suffix.'-'.$index,
                    'status' => 'open',
                    'opening_float' => '0.00',
                    'cash_sales' => '0.00',
                    'mpesa_sales' => '0.00',
                    'card_sales' => '0.00',
                    'opened_at' => now(),
                ]);
                $products[$index] = Product::query()->create([
                    'tenant_id' => $tenant->id,
                    'name' => 'M-Pesa concurrency item '.$suffix.'-'.$index,
                    'sku' => 'MP-SKU-'.$suffix.'-'.$index,
                    'cost_price' => '50.00',
                    'selling_price' => '100.00',
                    'tax_rate' => '0.00',
                    'tax_type' => 'none',
                    'track_stock' => true,
                    'is_active' => true,
                ]);
                CatalogItem::query()->create([
                    'tenant_id' => $tenant->id,
                    'product_id' => $products[$index]->id,
                    'selling_price' => '100.00',
                    'tax_rate' => '0.00',
                    'tax_type' => 'none',
                    'is_active' => true,
                ]);
                InventoryStock::query()->create([
                    'tenant_id' => $tenant->id,
                    'shop_id' => $shop->id,
                    'product_id' => $products[$index]->id,
                    'quantity' => '10.0000',
                    'reserved_quantity' => '0.0000',
                    'avg_cost' => '50.0000',
                ]);

                $credentials[$index] = MpesaCredential::create([
                    'owner_type' => 'branch',
                    'owner_id' => $shop->id,
                    'tenant_id' => $tenant->id,
                    'branch_id' => $shop->id,
                    'environment' => 'sandbox',
                    'shortcode' => '6'.str_pad((string) (10000 + (int) $index), 5, '0', STR_PAD_LEFT),
                    'passkey' => $encryption->encrypt('passkey-'.$suffix.'-'.$index),
                    'consumer_key' => $encryption->encrypt('consumer-key-'.$suffix.'-'.$index),
                    'consumer_secret' => $encryption->encrypt('consumer-secret-'.$suffix.'-'.$index),
                    'callback_url' => 'https://example.test/callback/'.$suffix.'/'.$index,
                    'is_active' => true,
                    'is_default' => true,
                ]);
                $previousTenant = TenantContext::getTenant();
                TenantContext::setTenant($tenant);
                try {
                    $sales[$index] = $saleService->createPendingMpesaSale(
                        shop: $shop,
                        register: $registers[$index],
                        user: $users[$index],
                        items: [['product_id' => $products[$index]->id, 'quantity' => '1.0000']],
                        shift: $shifts[$index],
                        notes: null,
                        diningTableId: null,
                        idempotencyKey: 'concurrent-sale-'.$suffix.'-'.$index,
                    );
                } finally {
                    TenantContext::setTenant($previousTenant);
                }
            }

            // A second account can coexist at branch A1, while the active default remains deterministic.
            MpesaCredential::create([
                'owner_type' => 'branch',
                'owner_id' => $shops[0]->id,
                'tenant_id' => $tenants[0]->id,
                'branch_id' => $shops[0]->id,
                'environment' => 'sandbox',
                'shortcode' => '699999',
                'passkey' => $encryption->encrypt('alternate-passkey-'.$suffix),
                'consumer_key' => $encryption->encrypt('alternate-consumer-key-'.$suffix),
                'consumer_secret' => $encryption->encrypt('alternate-consumer-secret-'.$suffix),
                'callback_url' => 'https://example.test/callback/alternate/'.$suffix,
                'is_active' => true,
                'is_default' => false,
            ]);

            // Two workers contend for tenant A / branch 1's same sale. Other workers process
            // distinct branches across both tenants at the same time.
            $jobs = [
                ['tenant' => $tenants[0], 'shop' => $shops[0], 'sale' => $sales[0]],
                ['tenant' => $tenants[0], 'shop' => $shops[0], 'sale' => $sales[0]],
                ['tenant' => $tenants[0], 'shop' => $shops[1], 'sale' => $sales[1]],
                ['tenant' => $tenants[1], 'shop' => $shops[2], 'sale' => $sales[2]],
            ];

            DB::purge();
            foreach ($jobs as $worker => $job) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new \RuntimeException('Could not fork an M-Pesa payment worker.');
                }
                if ($pid === 0) {
                    try {
                        DB::purge();
                        Http::swap(new HttpFactory);
                        $baseUrl = (string) config('services.mpesa.sandbox_base_url');
                        Http::fake([
                            $baseUrl.'/oauth/v1/generate*' => Http::response(['access_token' => 'parallel-token-'.$worker], 200),
                            $baseUrl.'/mpesa/stkpush/v1/processrequest' => function ($request) use ($worker) {
                                $reference = (string) $request->data()['AccountReference'];

                                return Http::response([
                                    'MerchantRequestID' => 'merchant-'.$reference.'-'.$worker,
                                    'CheckoutRequestID' => 'checkout-'.$reference.'-'.$worker,
                                    'ResponseCode' => '0',
                                    'CustomerMessage' => 'STK sent',
                                ], 200);
                            },
                        ]);
                        file_put_contents($directory.'/started-'.$worker, 'started', LOCK_EX);
                        $deadline = microtime(true) + 10;
                        while (! is_file($gatePath) && microtime(true) < $deadline) {
                            usleep(10_000);
                        }
                        if (! is_file($gatePath)) {
                            throw new \RuntimeException('M-Pesa concurrency test gate was not opened.');
                        }

                        $result = app(MpesaStkPushService::class)->initiate(
                            tenantId: $job['tenant']->id,
                            branchId: $job['shop']->id,
                            phoneNumber: '0712345678',
                            amount: 100.0,
                            accountReference: $job['sale']->sale_number,
                            saleId: $job['sale']->id,
                            idempotencyKey: 'concurrent-worker-'.$suffix.'-'.$worker,
                        );
                        file_put_contents($directory.'/result-'.$worker, implode('|', [
                            'accepted',
                            $result['transaction_id'],
                            $result['credential_id'],
                            $job['sale']->id,
                        ]), LOCK_EX);
                        exit(0);
                    } catch (\Throwable $exception) {
                        file_put_contents($directory.'/result-'.$worker, 'blocked|'.$exception::class, LOCK_EX);
                        exit(1);
                    }
                }

                $childPids[] = $pid;
            }

            $deadline = microtime(true) + 10;
            while (count(glob($directory.'/started-*') ?: []) < count($jobs) && microtime(true) < $deadline) {
                usleep(10_000);
            }
            $this->assertCount(count($jobs), glob($directory.'/started-*') ?: []);
            file_put_contents($gatePath, 'go', LOCK_EX);

            foreach ($childPids as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status));
            }

            DB::purge();
            $results = [];
            foreach (array_keys($jobs) as $worker) {
                $results[$worker] = explode('|', (string) file_get_contents($directory.'/result-'.$worker));
            }
            $accepted = array_filter($results, fn (array $result): bool => $result[0] === 'accepted');
            $blocked = array_filter($results, fn (array $result): bool => $result[0] === 'blocked');
            $this->assertCount(3, $accepted);
            $this->assertCount(1, $blocked);
            $this->assertSame(3, MpesaTransaction::query()->count());

            foreach ($accepted as $result) {
                $transaction = MpesaTransaction::query()->findOrFail((int) $result[1]);
                $sale = Sale::withoutGlobalScopes()->findOrFail((int) $result[3]);
                $this->assertSame((int) $result[2], (int) $transaction->mpesa_credential_id);
                $this->assertSame((int) $sale->tenant_id, (int) $transaction->tenant_id);
                $this->assertSame((int) $sale->shop_id, (int) $transaction->shop_id);
                $this->assertSame((int) $sale->id, (int) $transaction->sale_id);
            }

            foreach ([0, 1, 2] as $index) {
                $transaction = MpesaTransaction::query()->where('sale_id', $sales[$index]->id)->firstOrFail();
                $this->assertSame((int) $credentials[$index]->id, (int) $transaction->mpesa_credential_id);
            }

            // Now fire parallel identical callbacks for sale 0 and verify single settlement
            $tx0 = MpesaTransaction::query()->where('sale_id', $sales[0]->id)->firstOrFail();
            $callbackPayload = [
                'Body' => ['stkCallback' => [
                    'MerchantRequestID' => $tx0->merchant_request_id,
                    'CheckoutRequestID' => $tx0->checkout_request_id,
                    'ResultCode' => 0,
                    'ResultDesc' => 'Success',
                    'CallbackMetadata' => ['Item' => [
                        ['Name' => 'Amount', 'Value' => 100],
                        ['Name' => 'MpesaReceiptNumber', 'Value' => 'CONC'.$suffix],
                        ['Name' => 'TransactionDate', 'Value' => now()->format('YmdHis')],
                    ]],
                ]],
            ];
            $cbGate = $directory.'/cb-go';
            $cbPids = [];
            DB::purge();
            for ($w = 0; $w < 2; $w++) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    try {
                        DB::purge();
                        $deadline = microtime(true) + 10;
                        while (! is_file($cbGate) && microtime(true) < $deadline) {
                            usleep(10_000);
                        }
                        $req = Request::create(
                            '/api/mpesa/callback/'.$credentials[0]->callback_token,
                            'POST',
                            [],
                            [],
                            [],
                            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                            json_encode($callbackPayload, JSON_THROW_ON_ERROR),
                        );
                        $resp = app(MpesaCallbackController::class)->handle(
                            $req,
                            $credentials[0]->callback_token,
                            app(PlatformBillingService::class),
                            app(SaleService::class),
                            internalReplay: true,
                        );
                        file_put_contents($directory.'/cb-'.$w, (string) $resp->getStatusCode(), LOCK_EX);
                        exit(0);
                    } catch (\Throwable $e) {
                        file_put_contents($directory.'/cb-'.$w, 'err:'.$e->getMessage(), LOCK_EX);
                        exit(1);
                    }
                }
                $cbPids[] = $pid;
            }
            file_put_contents($cbGate, 'go', LOCK_EX);
            foreach ($cbPids as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status));
            }
            DB::purge();
            $this->assertSame('200', file_get_contents($directory.'/cb-0'));
            $this->assertSame('200', file_get_contents($directory.'/cb-1'));
            $this->assertSame(MpesaTransaction::STATUS_CONFIRMED, $tx0->fresh()->status);
            $this->assertSame(1, SalePayment::query()->where('sale_id', $sales[0]->id)->count());
        } finally {
            foreach ($childPids as $pid) {
                pcntl_waitpid($pid, $status);
            }
            DB::purge();
            $saleIds = collect($sales)->pluck('id')->all();
            $tenantIds = collect($tenants)->pluck('id')->all();
            if ($tenants !== []) {
                $journalEntryIds = DB::table('journal_entries')->whereIn('tenant_id', $tenantIds)->pluck('id')->all();
                if ($journalEntryIds !== []) {
                    DB::table('journal_entry_lines')->whereIn('journal_entry_id', $journalEntryIds)->delete();
                    DB::table('journal_entries')->whereIn('id', $journalEntryIds)->delete();
                }
                DB::table('accounts')->whereIn('tenant_id', $tenantIds)->delete();
                DB::table('stock_movements')->whereIn('tenant_id', $tenantIds)->delete();
                DB::table('sale_stock_reservations')->whereIn('tenant_id', $tenantIds)->delete();
                if ($saleIds !== []) {
                    DB::table('mpesa_transactions')->whereIn('sale_id', $saleIds)->delete();
                    DB::table('sale_payments')->whereIn('sale_id', $saleIds)->delete();
                    DB::table('sale_items')->whereIn('sale_id', $saleIds)->delete();
                }
                DB::table('tenant_financial_audit_entries')->whereIn('tenant_id', $tenantIds)->delete();
                if ($saleIds !== []) {
                    DB::table('sales')->whereIn('id', $saleIds)->delete();
                }
                DB::table('inventory_stocks')->whereIn('tenant_id', $tenantIds)->delete();
                DB::table('catalog_items')->whereIn('tenant_id', $tenantIds)->delete();
                DB::table('products')->whereIn('tenant_id', $tenantIds)->delete();
                DB::table('mpesa_credentials')->whereIn('tenant_id', $tenantIds)->delete();
                DB::table('cashier_shifts')->whereIn('tenant_id', $tenantIds)->delete();
                // Append-only audit triggers on PostgreSQL reject cascading deletes/null-outs
                // when a test tenant or user is linked to audit history rows.
                $protectedUserIds = DB::table('tenant_audit_issue_events')
                    ->whereIn('tenant_id', $tenantIds)
                    ->whereNotNull('actor_user_id')
                    ->pluck('actor_user_id')
                    ->all();
                $usersDeleteQuery = DB::table('users')->whereIn('tenant_id', $tenantIds);
                if ($protectedUserIds !== []) {
                    $usersDeleteQuery->whereNotIn('id', $protectedUserIds);
                }
                $usersDeleteQuery->delete();
                DB::table('registers')->whereIn('tenant_id', $tenantIds)->delete();
                DB::table('shops')->whereIn('tenant_id', $tenantIds)->delete();
                $protectedTenantIds = array_unique(array_merge(
                    DB::table('tenant_audit_events')->whereIn('tenant_id', $tenantIds)->pluck('tenant_id')->all(),
                    DB::table('tenant_audit_issue_events')->whereIn('tenant_id', $tenantIds)->pluck('tenant_id')->all(),
                ));
                $deletableTenantIds = array_values(array_diff($tenantIds, $protectedTenantIds));
                if ($deletableTenantIds !== []) {
                    DB::table('tenants')->whereIn('id', $deletableTenantIds)->delete();
                }
            }
            foreach (glob($directory.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);
        }
    }
}
