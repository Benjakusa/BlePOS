<?php

namespace Tests\Feature;

use App\Models\CatalogItem;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Register;
use App\Models\Sale;
use App\Models\SaleStockReservation;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PendingSaleReservationConcurrencyTest extends TestCase
{
    public function test_concurrent_reservation_attempts_for_one_pending_sale_reserve_stock_only_once(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite does not model the row locks this test exercises.');
        }
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('The concurrency test requires pcntl on the MySQL/PostgreSQL CI runner.');
        }

        $tenant = Tenant::factory()->create();
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $testToken = strtoupper(Str::random(12));
        $register = Register::query()->create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'name' => 'Concurrency test register',
            'code' => 'REG-CONCURRENT',
            'is_active' => true,
        ]);
        $user = User::factory()->forTenant($tenant)->create();
        $product = Product::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Concurrent reservation product',
            'sku' => 'CONCURRENT-'.$testToken,
            'cost_price' => '10.00',
            'selling_price' => '20.00',
            'tax_rate' => '0.00',
            'tax_type' => 'none',
            'track_stock' => true,
            'is_active' => true,
        ]);
        CatalogItem::query()->create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'selling_price' => '20.00',
            'tax_rate' => '0.00',
            'tax_type' => 'none',
            'is_active' => true,
        ]);
        InventoryStock::query()->create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'quantity' => '5.0000',
            'reserved_quantity' => '0.0000',
            'avg_cost' => '10.0000',
        ]);
        $sale = Sale::query()->create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $user->id,
            'sale_number' => 'CONCURRENT-'.$testToken,
            'status' => 'pending_payment',
            'subtotal' => '20.00',
            'discount_total' => '0.00',
            'tax_total' => '0.00',
            'grand_total' => '20.00',
            'paid_total' => '0.00',
            'change_due' => '0.00',
            'payment_status' => 'pending',
            'idempotency_key' => (string) Str::uuid(),
            'pending_checkout_data' => [
                'items' => [['product_id' => $product->id, 'quantity' => '1.0000']],
                'payments' => [['method' => 'mpesa', 'amount' => '20.00']],
            ],
        ]);

        $directory = sys_get_temp_dir().'/blepos-reservation-'.Str::uuid();
        mkdir($directory, 0700, true);
        $gatePath = $directory.'/go';
        $itemPayload = [['product_id' => $product->id, 'quantity' => '1.0000']];
        $childPids = [];
        $committedSaleId = (int) $sale->id;

        try {
            // Disconnect before forking; both workers must establish independent database connections.
            DB::purge();

            foreach ([1, 2] as $worker) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new \RuntimeException('Could not fork a reservation worker.');
                }
                if ($pid === 0) {
                    try {
                        DB::purge();
                        file_put_contents($directory.'/started-'.$worker, 'started', LOCK_EX);
                        $deadline = microtime(true) + 10;
                        while (! is_file($gatePath) && microtime(true) < $deadline) {
                            usleep(10_000);
                        }
                        if (! is_file($gatePath)) {
                            throw new \RuntimeException('Concurrency test gate was not opened.');
                        }
                        $pendingSale = Sale::withoutGlobalScopes()->findOrFail($sale->id);
                        $cashier = User::withoutGlobalScopes()->findOrFail($user->id);
                        app(InventoryService::class)->reserveForPendingSale($pendingSale, $itemPayload, $cashier);
                        file_put_contents($directory.'/result-'.$worker, 'ok', LOCK_EX);
                        exit(0);
                    } catch (\Throwable $exception) {
                        file_put_contents($directory.'/result-'.$worker, $exception::class.': '.$exception->getMessage(), LOCK_EX);
                        exit(1);
                    }
                }

                $childPids[] = $pid;
            }

            $deadline = microtime(true) + 10;
            while ((! is_file($directory.'/started-1') || ! is_file($directory.'/started-2')) && microtime(true) < $deadline) {
                usleep(10_000);
            }
            $this->assertFileExists($directory.'/started-1');
            $this->assertFileExists($directory.'/started-2');

            // Acquire the stock row only after forking so workers cannot inherit this PDO socket.
            DB::beginTransaction();
            InventoryStock::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('shop_id', $shop->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->firstOrFail();
            file_put_contents($gatePath, 'go', LOCK_EX);
            usleep(150_000);
            DB::commit();

            foreach ($childPids as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertTrue(pcntl_wifexited($status));
                $this->assertSame(0, pcntl_wexitstatus($status));
            }

            $this->assertSame('ok', file_get_contents($directory.'/result-1'));
            $this->assertSame('ok', file_get_contents($directory.'/result-2'));
            $this->assertSame('1.0000', (string) InventoryStock::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('shop_id', $shop->id)
                ->where('product_id', $product->id)->value('reserved_quantity'));
            $this->assertSame(1, SaleStockReservation::query()->where('sale_id', $sale->id)->where('status', 'reserved')->count());
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($childPids as $pid) {
                pcntl_waitpid($pid, $status);
            }
            foreach (glob($directory.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($directory);

            DB::table('tenant_financial_audit_entries')->where('tenant_id', $tenant->id)->delete();
            DB::table('sale_stock_reservations')->where('sale_id', $committedSaleId)->delete();
            DB::table('stock_movements')->where('tenant_id', $tenant->id)->delete();
            DB::table('inventory_stocks')->where('tenant_id', $tenant->id)->delete();
            DB::table('catalog_items')->where('tenant_id', $tenant->id)->delete();
            DB::table('sales')->where('id', $committedSaleId)->delete();
            DB::table('products')->where('id', $product->id)->delete();
            DB::table('users')->where('id', $user->id)->delete();
            DB::table('shops')->where('id', $shop->id)->delete();
            DB::table('tenants')->where('id', $tenant->id)->delete();
        }
    }
}
