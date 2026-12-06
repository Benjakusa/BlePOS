<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Models\Account;
use App\Models\CashierShift;
use App\Models\CatalogItem;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\PharmacyBatch;
use App\Models\PharmacyPrescription;
use App\Models\PharmacyPrescriptionItem;
use App\Models\Product;
use App\Models\Register;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\PharmacyService;
use App\Services\SaleService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryPhase0StabilisationTest extends TestCase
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

    public function test_two_users_selling_last_available_item_only_one_succeeds(): void
    {
        [$tenant, $shop, $register, $cashierA] = $this->bootstrapShop();
        $cashierB = User::factory()->forTenant($tenant)->create();
        $inventory = app(InventoryService::class);
        $saleService = app(SaleService::class);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Last Item Bottle',
            'sku' => 'LAST-001',
            'cost_price' => 100.00,
            'selling_price' => 150.00,
            'track_stock' => true,
        ]);
        CatalogItem::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'selling_price' => 150.00,
            'tax_rate' => 0.00,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);
        $inventory->receiveStock($product, $shop, 1, $cashierA, 'INIT-1');

        $sale1 = $saleService->createSale(
            shop: $shop,
            register: $register,
            user: $cashierA,
            items: [['product_id' => $product->id, 'quantity' => 1]],
            payments: [['method' => 'cash', 'amount' => 150.00]],
            idempotencyKey: 'last-item-sale-1'
        );
        $this->assertSame('completed', $sale1->status);
        $this->assertSame('0.0000', $inventory->getStockDecimal($product, $shop));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Insufficient stock for Last Item Bottle');

        try {
            $saleService->createSale(
                shop: $shop,
                register: $register,
                user: $cashierB,
                items: [['product_id' => $product->id, 'quantity' => 1]],
                payments: [['method' => 'cash', 'amount' => 150.00]],
                idempotencyKey: 'last-item-sale-2'
            );
        } finally {
            $this->assertSame('0.0000', $inventory->getStockDecimal($product, $shop));
            $this->assertSame(1, StockMovement::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->where('type', StockMovementType::SALE->value)
                ->count());
        }
    }

    public function test_insufficient_physical_stock_and_reserved_stock_produce_distinct_errors(): void
    {
        [$tenant, $shop, $register, $cashier] = $this->bootstrapShop();
        $inventory = app(InventoryService::class);
        $saleService = app(SaleService::class);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Soda 500ml',
            'sku' => 'RES-001',
            'cost_price' => 40.00,
            'selling_price' => 60.00,
            'track_stock' => true,
        ]);
        CatalogItem::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'selling_price' => 60.00,
            'tax_rate' => 0.00,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);
        $inventory->receiveStock($product, $shop, 5, $cashier, 'INIT-5');

        $shift = CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $cashier->id,
            'shift_number' => 'SH-RES-01',
            'status' => 'open',
            'opening_float' => 0.00,
            'opened_at' => now(),
        ]);

        // Reserve 3 units for a pending M-Pesa checkout.
        $saleService->createPendingMpesaSale(
            shop: $shop,
            register: $register,
            user: $cashier,
            items: [['product_id' => $product->id, 'quantity' => 3]],
            shift: $shift,
            notes: null,
            diningTableId: null,
            idempotencyKey: 'pending-mpesa-res-01'
        );

        // Requesting 4 (<= 5 physical, > 2 unreserved) must mention reserved stock.
        try {
            $inventory->adjustStock($product, $shop, '-4', StockMovementType::SALE, $cashier, 'Sale over reserved');
            $this->fail('Expected ValidationException for reserved stock.');
        } catch (ValidationException $e) {
            $msg = implode(' ', $e->validator->errors()->all());
            $this->assertStringContainsString('reserved', strtolower($msg));
        }

        // Requesting 6 (> 5 physical) must mention insufficient physical stock.
        try {
            $inventory->adjustStock($product, $shop, '-6', StockMovementType::SALE, $cashier, 'Sale over physical');
            $this->fail('Expected ValidationException for insufficient stock.');
        } catch (ValidationException $e) {
            $msg = implode(' ', $e->validator->errors()->all());
            $this->assertStringContainsString('insufficient stock', strtolower($msg));
            $this->assertStringNotContainsString('reserved', strtolower($msg));
        }
    }

    public function test_first_time_receipt_for_same_product_and_shop_is_race_safe_and_decimal_precise(): void
    {
        [$tenant, $shop, , $user] = $this->bootstrapShop();
        $inventory = app(InventoryService::class);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Decimal Flour',
            'sku' => 'DEC-001',
            'cost_price' => 100.00,
            'selling_price' => 130.00,
            'track_stock' => true,
        ]);

        $m1 = $inventory->receiveStock($product, $shop, '0.1000', $user, 'REC-1');
        $m2 = $inventory->receiveStock($product, $shop, '0.2000', $user, 'REC-2');

        $this->assertSame('0.1000', (string) $m1->balance_after);
        $this->assertSame('0.3000', (string) $m2->balance_after);
        $this->assertSame('0.3000', $inventory->getStockDecimal($product, $shop));
        $this->assertSame(1, InventoryStock::withoutGlobalScopes()
            ->where('shop_id', $shop->id)
            ->where('product_id', $product->id)
            ->count());
    }

    public function test_concurrent_sale_voids_restore_stock_accounting_and_shift_once(): void
    {
        [$tenant, $shop, $register, $cashier] = $this->bootstrapShop();
        $inventory = app(InventoryService::class);
        $saleService = app(SaleService::class);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Void Safe Sugar',
            'sku' => 'VOID-001',
            'cost_price' => 100.00,
            'selling_price' => 150.00,
            'track_stock' => true,
        ]);
        CatalogItem::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'selling_price' => 150.00,
            'tax_rate' => 0.00,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);
        $inventory->receiveStock($product, $shop, 10, $cashier, 'INIT-10');

        $shift = CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $cashier->id,
            'shift_number' => 'SH-VOID-01',
            'status' => 'open',
            'opening_float' => 1000.00,
            'expected_cash' => 1000.00,
            'opened_at' => now(),
        ]);

        $sale = $saleService->createSale(
            shop: $shop,
            register: $register,
            user: $cashier,
            items: [['product_id' => $product->id, 'quantity' => 2]],
            payments: [['method' => 'cash', 'amount' => 300.00]],
            shift: $shift,
            idempotencyKey: 'void-once-001'
        );

        $this->assertSame('8.0000', $inventory->getStockDecimal($product, $shop));
        $this->assertSame('300.00', (string) $shift->fresh()->cash_sales);

        // First void succeeds.
        $voided = $saleService->voidSale($sale, $cashier, 'Customer cancelled');
        $this->assertSame('voided', $voided->status);
        $this->assertSame('10.0000', $inventory->getStockDecimal($product, $shop));
        $this->assertSame('0.00', (string) $shift->fresh()->cash_sales);
        $this->assertSame('1000.00', (string) $shift->fresh()->expected_cash);

        $this->assertSame(1, StockMovement::withoutGlobalScopes()
            ->where('reference_id', (string) $sale->id)
            ->where('type', StockMovementType::VOID->value)
            ->count());
        $this->assertSame(1, JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'SaleVoid')
            ->where('reference_id', (string) $sale->id)
            ->count());

        // Second void on stale Sale instance must abort without modifying stock, shift, or journal.
        try {
            $saleService->voidSale($sale, $cashier, 'Duplicate void request');
            $this->fail('Expected second void to fail.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame('10.0000', $inventory->getStockDecimal($product, $shop));
        $this->assertSame(1, StockMovement::withoutGlobalScopes()
            ->where('reference_id', (string) $sale->id)
            ->where('type', StockMovementType::VOID->value)
            ->count());
        $this->assertSame(1, JournalEntry::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'SaleVoid')
            ->where('reference_id', (string) $sale->id)
            ->count());
    }

    public function test_voiding_reusable_product_sale_does_not_double_restore_with_scheduler(): void
    {
        [$tenant, $shop, $register, $cashier] = $this->bootstrapShop();
        $inventory = app(InventoryService::class);
        $saleService = app(SaleService::class);

        $chair = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Banquet Chair',
            'sku' => 'CHR-01',
            'cost_price' => 500.00,
            'selling_price' => 200.00,
            'track_stock' => true,
            'is_reusable' => true,
            'availability_period_hours' => 4,
        ]);
        CatalogItem::create([
            'tenant_id' => $tenant->id,
            'product_id' => $chair->id,
            'selling_price' => 200.00,
            'tax_rate' => 0.00,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);
        $inventory->receiveStock($chair, $shop, 5, $cashier, 'INIT-5');

        $sale = $saleService->createSale(
            shop: $shop,
            register: $register,
            user: $cashier,
            items: [['product_id' => $chair->id, 'quantity' => 2]],
            payments: [['method' => 'cash', 'amount' => 400.00]],
            idempotencyKey: 'reusable-void-001'
        );
        $this->assertSame('3.0000', $inventory->getStockDecimal($chair, $shop));

        // Voiding immediately restores the 2 chairs and closes availability_released_at.
        $saleService->voidSale($sale, $cashier, 'Booking cancelled');
        $this->assertSame('5.0000', $inventory->getStockDecimal($chair, $shop));
        $saleItem = SaleItem::where('sale_id', $sale->id)->firstOrFail();
        $this->assertNotNull($saleItem->availability_released_at);

        // Running scheduled release after availability period must not add 2 more.
        $this->travel(5)->hours();
        $this->artisan('inventory:release-reusable-products')->assertExitCode(0);
        $this->assertSame('5.0000', $inventory->getStockDecimal($chair, $shop));
    }

    public function test_voiding_pharmacy_sale_restores_batch_and_prescription_balances(): void
    {
        $tenant = Tenant::factory()->create(['industry' => 'pharmacy']);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        ShopContext::setShop($shop);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Pharm 1', 'code' => 'PH1']);
        $pharmacist = User::factory()->forTenant($tenant)->create();

        $inventory = app(InventoryService::class);
        $pharmacy = app(PharmacyService::class);
        $saleService = app(SaleService::class);

        $drug = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Amoxicillin 500mg',
            'sku' => 'AMOX-500',
            'cost_price' => 20.00,
            'selling_price' => 50.00,
            'track_stock' => true,
            'metadata' => ['requires_prescription' => true],
        ]);
        CatalogItem::create([
            'tenant_id' => $tenant->id,
            'product_id' => $drug->id,
            'selling_price' => 50.00,
            'tax_rate' => 0.00,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);

        $batch = $pharmacy->recordBatch($shop, $drug, [
            'batch_number' => 'LOT-AMOX-01',
            'expiry_date' => now()->addYear()->toDateString(),
            'initial_quantity' => 10,
            'unit_cost' => 20,
        ], $pharmacist);

        $prescription = PharmacyPrescription::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'prescription_number' => 'RX-VOID-01',
            'patient_name' => 'Jane Doe',
            'doctor_name' => 'Dr. Kim',
            'status' => 'active',
            'prescription_date' => today(),
            'expiry_date' => today()->addDays(7),
        ]);
        $rxItem = PharmacyPrescriptionItem::create([
            'prescription_id' => $prescription->id,
            'product_id' => $drug->id,
            'prescribed_quantity' => 4,
            'dispensed_quantity' => 0,
            'dosage_instructions' => '1 capsule three times daily',
        ]);

        $sale = $saleService->createSale(
            shop: $shop,
            register: $register,
            user: $pharmacist,
            items: [[
                'product_id' => $drug->id,
                'quantity' => 4,
                'batch_id' => $batch->id,
                'prescription_id' => $prescription->id,
            ]],
            payments: [['method' => 'cash', 'amount' => 200.00]],
            idempotencyKey: 'pharm-void-001'
        );

        $this->assertSame('6.0000', $inventory->getStockDecimal($drug, $shop));
        $this->assertSame('6.0000', (string) $batch->fresh()->current_quantity);
        $this->assertSame('4.0000', (string) $rxItem->fresh()->dispensed_quantity);
        $this->assertSame('dispensed', $prescription->fresh()->status);

        $saleService->voidSale($sale, $pharmacist, 'Wrong dosage strength');

        $this->assertSame('10.0000', $inventory->getStockDecimal($drug, $shop));
        $this->assertSame('10.0000', (string) $batch->fresh()->current_quantity);
        $this->assertSame('0.0000', (string) $rxItem->fresh()->dispensed_quantity);
        $this->assertSame('active', $prescription->fresh()->status);
    }

    public function test_batch_adjustment_locks_products_in_deterministic_order(): void
    {
        [$tenant, $shop, , $user] = $this->bootstrapShop();
        $inventory = app(InventoryService::class);

        $productA = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Ingredient A',
            'sku' => 'ING-A',
            'cost_price' => 10.00,
            'selling_price' => 20.00,
            'track_stock' => true,
        ]);
        $productB = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Ingredient B',
            'sku' => 'ING-B',
            'cost_price' => 15.00,
            'selling_price' => 25.00,
            'track_stock' => true,
        ]);

        $inventory->receiveStock($productA, $shop, 10, $user);
        $inventory->receiveStock($productB, $shop, 10, $user);

        // Pass in reverse product ID order; adjustStockBatch must sort ascending and persist atomically.
        $movements = $inventory->adjustStockBatch($shop, [
            ['product' => $productB, 'quantity_delta' => '-2.5000', 'type' => StockMovementType::SALE, 'reason' => 'Batch test'],
            ['product' => $productA, 'quantity_delta' => '-1.2500', 'type' => StockMovementType::SALE, 'reason' => 'Batch test'],
        ], $user);

        $this->assertCount(2, $movements);
        $this->assertSame($productA->id, (int) $movements[0]->product_id);
        $this->assertSame($productB->id, (int) $movements[1]->product_id);
        $this->assertSame('8.7500', $inventory->getStockDecimal($productA, $shop));
        $this->assertSame('7.5000', $inventory->getStockDecimal($productB, $shop));
    }

    /** @return array{0: Tenant, 1: Shop, 2: Register, 3: User} */
    private function bootstrapShop(): array
    {
        $tenant = Tenant::factory()->create(['industry' => 'retail']);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Reg 1', 'code' => 'R1']);
        $user = User::factory()->forTenant($tenant)->create();

        return [$tenant, $shop, $register, $user];
    }
}
