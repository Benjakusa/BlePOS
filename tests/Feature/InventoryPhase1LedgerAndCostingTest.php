<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Models\CatalogItem;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\Register;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\SaleService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class InventoryPhase1LedgerAndCostingTest extends TestCase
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

    public function test_weighted_average_costing_updates_on_receipt_and_drives_sale_cogs(): void
    {
        [$tenant, $shop, $register, $user] = $this->bootstrapShop();
        $inventory = app(InventoryService::class);
        $saleService = app(SaleService::class);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Basmati Rice',
            'sku' => 'RICE-01',
            'cost_price' => 100.00,
            'selling_price' => 200.00,
            'track_stock' => true,
        ]);
        CatalogItem::create([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'selling_price' => 200.00,
            'tax_rate' => 0.00,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);

        // Receive 10 @ 100.00 => avg_cost = 100.0000
        $m1 = $inventory->receiveStock($product, $shop, '10', $user, 'PO-1', unitCost: '100.00');
        $stock = InventoryStock::withoutGlobalScopes()->where('shop_id', $shop->id)->where('product_id', $product->id)->firstOrFail();
        $this->assertSame('100.0000', (string) $stock->avg_cost);
        $this->assertSame('1000.0000', (string) $m1->cost_total);

        // Receive 10 @ 150.00 => avg_cost = (10*100 + 10*150) / 20 = 125.0000
        $m2 = $inventory->receiveStock($product, $shop, '10', $user, 'PO-2', unitCost: '150.00');
        $stock->refresh();
        $this->assertSame('125.0000', (string) $stock->avg_cost);
        $this->assertSame('1500.0000', (string) $m2->cost_total);
        // Legacy products.cost_price tracks last purchase cost (150.00)
        $this->assertSame('150.00', (string) $product->fresh()->cost_price);

        // Sell 4 units => COGS must be 4 * 125.00 = 500.00 (not 4 * 150.00 = 600.00!)
        $sale = $saleService->createSale(
            shop: $shop,
            register: $register,
            user: $user,
            items: [['product_id' => $product->id, 'quantity' => 4]],
            payments: [['method' => 'cash', 'amount' => 800.00]],
            idempotencyKey: 'wac-sale-001'
        );

        $saleItem = SaleItem::where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame('125.00', (string) $saleItem->unit_cost);
        $this->assertSame('500.00', (string) $saleItem->cogs_total);
        $this->assertNotNull($saleItem->movement_group_id);

        $saleMovement = StockMovement::withoutGlobalScopes()
            ->where('movement_group_id', $saleItem->movement_group_id)
            ->firstOrFail();
        $this->assertSame('500.0000', (string) $saleMovement->cost_total);
        $this->assertSame('125.00', (string) $saleMovement->unit_cost);

        // Journal entry COGS debit (5010) and Inventory Asset credit (1050) must be 500.00
        $journal = JournalEntry::query()
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'Sale')
            ->where('reference_id', (string) $sale->id)
            ->with('lines.account')
            ->firstOrFail();
        $cogsLine = $journal->lines->first(fn ($l) => $l->account->code === '5010');
        $this->assertNotNull($cogsLine);
        $this->assertSame('500.00', (string) $cogsLine->debit);

        // Subsequent receipt at 300.00 must NOT alter historical sale movement snapshot
        $inventory->receiveStock($product, $shop, '4', $user, 'PO-3', unitCost: '300.00');
        $this->assertSame('500.0000', (string) $saleMovement->fresh()->cost_total);
    }

    public function test_idempotency_prevents_duplicate_stock_receipts_and_adjustments(): void
    {
        [$tenant, $shop, , $user] = $this->bootstrapShop();
        $inventory = app(InventoryService::class);

        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Cooking Salt',
            'sku' => 'SALT-01',
            'cost_price' => 30.00,
            'selling_price' => 50.00,
            'track_stock' => true,
        ]);

        $first = $inventory->receiveStock($product, $shop, '20', $user, 'INV-1', unitCost: '30.00', idempotencyKey: 'receive-salt-001');
        $second = $inventory->receiveStock($product, $shop, '20', $user, 'INV-1', unitCost: '30.00', idempotencyKey: 'receive-salt-001');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('20.0000', $inventory->getStockDecimal($product, $shop));

        $adj1 = $inventory->adjustStock($product, $shop, '-2', StockMovementType::DAMAGE, $user, 'Spill', idempotencyKey: 'adj-salt-001');
        $adj2 = $inventory->adjustStock($product, $shop, '-2', StockMovementType::DAMAGE, $user, 'Spill', idempotencyKey: 'adj-salt-001');

        $this->assertSame($adj1->id, $adj2->id);
        $this->assertSame('18.0000', $inventory->getStockDecimal($product, $shop));

        $batch1 = $inventory->adjustStockBatch($shop, [
            ['product' => $product, 'quantity_delta' => '-3', 'type' => StockMovementType::INTERNAL_USE, 'reason' => 'Kitchen prep'],
        ], $user, movementGroupId: 'grp-001', idempotencyKey: 'batch-salt-001');
        $batch2 = $inventory->adjustStockBatch($shop, [
            ['product' => $product, 'quantity_delta' => '-3', 'type' => StockMovementType::INTERNAL_USE, 'reason' => 'Kitchen prep'],
        ], $user, movementGroupId: 'grp-001', idempotencyKey: 'batch-salt-001');

        $this->assertCount(1, $batch1);
        $this->assertCount(1, $batch2);
        $this->assertSame($batch1[0]->id, $batch2[0]->id);
        $this->assertSame('15.0000', $inventory->getStockDecimal($product, $shop));
    }

    public function test_http_receive_and_adjust_honor_idempotency_key_header(): void
    {
        [$tenant, $shop, , $user] = $this->bootstrapShopWithPermissions(['inventory.view', 'inventory.receive', 'inventory.adjust']);
        $product = Product::create([
            'tenant_id' => $tenant->id,
            'name' => 'Tea Leaves 500g',
            'sku' => 'TEA-500',
            'cost_price' => 200.00,
            'selling_price' => 280.00,
            'track_stock' => true,
        ]);

        $this->actingAs($user, 'web')
            ->withHeader('Idempotency-Key', 'http-recv-001')
            ->post(route('tenant.inventory.receive.store'), [
                'product_id' => $product->id,
                'shop_id' => $shop->id,
                'quantity' => 12,
                'cost_price' => 210,
            ])
            ->assertRedirect();

        $this->actingAs($user, 'web')
            ->withHeader('Idempotency-Key', 'http-recv-001')
            ->post(route('tenant.inventory.receive.store'), [
                'product_id' => $product->id,
                'shop_id' => $shop->id,
                'quantity' => 12,
                'cost_price' => 210,
            ])
            ->assertRedirect();

        $this->assertSame('12.0000', app(InventoryService::class)->getStockDecimal($product, $shop));

        $this->actingAs($user, 'web')
            ->withHeader('Idempotency-Key', 'http-adj-001')
            ->post(route('tenant.inventory.adjust.store'), [
                'product_id' => $product->id,
                'shop_id' => $shop->id,
                'delta' => -2,
                'type' => 'waste',
                'reason' => 'Torn bag',
            ])
            ->assertRedirect();

        $this->actingAs($user, 'web')
            ->withHeader('Idempotency-Key', 'http-adj-001')
            ->post(route('tenant.inventory.adjust.store'), [
                'product_id' => $product->id,
                'shop_id' => $shop->id,
                'delta' => -2,
                'type' => 'waste',
                'reason' => 'Torn bag',
            ])
            ->assertRedirect();

        $this->assertSame('10.0000', app(InventoryService::class)->getStockDecimal($product, $shop));
    }

    public function test_verify_ledger_command_passes_when_consistent_and_detects_tampering_without_mutating(): void
    {
        [$tenantA, $shopA, $regA, $userA] = $this->bootstrapShop();
        [$tenantB, $shopB, , $userB] = $this->bootstrapShop();
        $inventory = app(InventoryService::class);
        $saleService = app(SaleService::class);

        TenantContext::setTenant($tenantA);
        $productA = Product::create([
            'tenant_id' => $tenantA->id,
            'name' => 'Sugar 2kg',
            'sku' => 'SUG-2',
            'cost_price' => 200.00,
            'selling_price' => 250.00,
            'track_stock' => true,
        ]);
        CatalogItem::create([
            'tenant_id' => $tenantA->id,
            'product_id' => $productA->id,
            'selling_price' => 250.00,
            'tax_rate' => 0.00,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);
        $inventory->receiveStock($productA, $shopA, 15, $userA, 'PO-A1', unitCost: 200);
        $saleService->createSale($shopA, $regA, $userA, [['product_id' => $productA->id, 'quantity' => 3]], [['method' => 'cash', 'amount' => 750]], idempotencyKey: 'verify-sale-1');

        TenantContext::setTenant($tenantB);
        $productB = Product::create([
            'tenant_id' => $tenantB->id,
            'name' => 'Flour 2kg',
            'sku' => 'FLR-2',
            'cost_price' => 150.00,
            'selling_price' => 190.00,
            'track_stock' => true,
        ]);
        $inventory->receiveStock($productB, $shopB, 10, $userB, 'PO-B1', unitCost: 150);

        $this->artisan('inventory:verify-ledger')->assertExitCode(0);

        // Tamper tenant B balance directly without movement
        InventoryStock::withoutGlobalScopes()
            ->where('tenant_id', $tenantB->id)
            ->where('product_id', $productB->id)
            ->update(['quantity' => '99.0000']);

        // Tenant A verification must still pass
        $this->artisan('inventory:verify-ledger', ['--tenant' => $tenantA->id])->assertExitCode(0);

        // Tenant B and global verification must fail and NEVER mutate the balance
        $exitCode = Artisan::call('inventory:verify-ledger', ['--tenant' => $tenantB->id, '--json' => true]);
        $this->assertSame(1, $exitCode);
        $json = json_decode(Artisan::output(), true);
        $this->assertSame('discrepancies_found', $json['status']);
        $this->assertSame('quantity_mismatch', $json['discrepancies'][0]['kind']);
        $this->assertSame('99.0000', (string) InventoryStock::withoutGlobalScopes()
            ->where('tenant_id', $tenantB->id)
            ->where('product_id', $productB->id)
            ->value('quantity'));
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

    /** @param array<int, string> $permissions @return array{0: Tenant, 1: Shop, 2: Register, 3: User} */
    private function bootstrapShopWithPermissions(array $permissions): array
    {
        [$tenant, $shop, $register, $user] = $this->bootstrapShop();
        $role = TenantRole::create([
            'tenant_id' => $tenant->id,
            'name' => 'Inventory Manager',
            'slug' => 'inv-mgr-'.uniqid(),
        ]);
        foreach ($permissions as $permName) {
            $perm = TenantPermission::firstOrCreate(['name' => $permName], ['group' => 'inventory', 'description' => $permName]);
            $role->permissions()->attach($perm->id);
        }
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id);

        return [$tenant, $shop, $register, $user];
    }
}
