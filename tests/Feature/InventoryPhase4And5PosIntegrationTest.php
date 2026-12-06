<?php

namespace Tests\Feature;

use App\Enums\ConsumptionPolicy;
use App\Enums\ProductItemType;
use App\Enums\StockMovementType;
use App\Models\CashierShift;
use App\Models\CatalogItem;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\MpesaCredential;
use App\Models\MpesaTransaction;
use App\Models\Product;
use App\Models\Register;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleStockReservation;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\TenantPermission;
use App\Models\TenantRole;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\RecipeService;
use App\Services\SaleService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryPhase4And5PosIntegrationTest extends TestCase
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

    public function test_hotel_fish_stew_acceptance_scenario_sale_cogs_grouping_and_void(): void
    {
        [$tenant, $shop, $register, $cashier, $shift] = $this->bootstrapHotel();
        $inventory = app(InventoryService::class);
        $recipes = app(RecipeService::class);
        $saleService = app(SaleService::class);

        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $g = Unit::whereNull('tenant_id')->where('code', 'g')->firstOrFail();
        $l = Unit::whereNull('tenant_id')->where('code', 'l')->firstOrFail();
        $ml = Unit::whereNull('tenant_id')->where('code', 'ml')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $fish = $this->makeProduct($tenant->id, 'Fish', 'HTL-FISH', ProductItemType::RAW_MATERIAL, ConsumptionPolicy::OWN_STOCK, $kg->id, '800.00', true);
        $oil = $this->makeProduct($tenant->id, 'Cooking Oil', 'HTL-OIL', ProductItemType::RAW_MATERIAL, ConsumptionPolicy::OWN_STOCK, $l->id, '300.00', true);
        $tomatoes = $this->makeProduct($tenant->id, 'Tomatoes', 'HTL-TOM', ProductItemType::RAW_MATERIAL, ConsumptionPolicy::OWN_STOCK, $kg->id, '120.00', true);
        $onions = $this->makeProduct($tenant->id, 'Onions', 'HTL-ONI', ProductItemType::RAW_MATERIAL, ConsumptionPolicy::OWN_STOCK, $kg->id, '100.00', true);
        $spices = $this->makeProduct($tenant->id, 'Spices', 'HTL-SPC', ProductItemType::RAW_MATERIAL, ConsumptionPolicy::OWN_STOCK, $kg->id, '1000.00', true);
        $salt = $this->makeProduct($tenant->id, 'Salt', 'HTL-SLT', ProductItemType::RAW_MATERIAL, ConsumptionPolicy::OWN_STOCK, $kg->id, '50.00', true);

        $inventory->receiveStock($fish, $shop, '10', $cashier, unitCost: '800.00');
        $inventory->receiveStock($oil, $shop, '5', $cashier, unitCost: '300.00');
        $inventory->receiveStock($tomatoes, $shop, '5', $cashier, unitCost: '120.00');
        $inventory->receiveStock($onions, $shop, '3', $cashier, unitCost: '100.00');
        $inventory->receiveStock($spices, $shop, '1', $cashier, unitCost: '1000.00');
        $inventory->receiveStock($salt, $shop, '1', $cashier, unitCost: '50.00');

        $fishStew = $this->makeProduct($tenant->id, 'Fish Stew', 'HTL-STEW', ProductItemType::COMPOSITE, ConsumptionPolicy::RECIPE, $pcs->id, '0.00', false);
        CatalogItem::create([
            'tenant_id' => $tenant->id,
            'product_id' => $fishStew->id,
            'selling_price' => 450.00,
            'tax_rate' => 0.00,
            'tax_type' => 'inclusive',
            'is_active' => true,
        ]);

        $recipe = $recipes->createRecipe($fishStew, [
            'name' => 'Fish Stew Recipe',
            'output_quantity' => 1,
            'output_unit_id' => $pcs->id,
            'activate' => true,
        ], [
            ['component_product_id' => $fish->id, 'quantity' => 250, 'unit_id' => $g->id],
            ['component_product_id' => $oil->id, 'quantity' => 30, 'unit_id' => $ml->id],
            ['component_product_id' => $tomatoes->id, 'quantity' => 100, 'unit_id' => $g->id],
            ['component_product_id' => $onions->id, 'quantity' => 50, 'unit_id' => $g->id],
            ['component_product_id' => $spices->id, 'quantity' => 10, 'unit_id' => $g->id],
            ['component_product_id' => $salt->id, 'quantity' => 5, 'unit_id' => $g->id],
        ], $cashier);

        // Also create Bottled Water (own_stock) and Consultation (none) in the same hotel
        $water = $this->makeProduct($tenant->id, 'Bottled Water', 'HTL-WTR', ProductItemType::FINISHED_GOOD, ConsumptionPolicy::OWN_STOCK, $pcs->id, '30.00', true);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $water->id, 'selling_price' => 80.00, 'tax_rate' => 0, 'tax_type' => 'inclusive', 'is_active' => true]);
        $inventory->receiveStock($water, $shop, '20', $cashier, unitCost: '30.00');

        $consultation = $this->makeProduct($tenant->id, 'Event Consultation', 'HTL-CON', ProductItemType::SERVICE, ConsumptionPolicy::NONE, $pcs->id, '0.00', false);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $consultation->id, 'selling_price' => 1000.00, 'tax_rate' => 0, 'tax_type' => 'inclusive', 'is_active' => true]);

        // Sell 4 servings of Fish Stew + 2 Bottled Water + 1 Consultation
        // Total = 4*450 + 2*80 + 1000 = 1800 + 160 + 1000 = 2960.00
        $sale = $saleService->createSale(
            shop: $shop,
            register: $register,
            user: $cashier,
            items: [
                ['product_id' => $fishStew->id, 'quantity' => 4],
                ['product_id' => $water->id, 'quantity' => 2],
                ['product_id' => $consultation->id, 'quantity' => 1],
            ],
            payments: [['method' => 'cash', 'amount' => 2960.00]],
            shift: $shift,
            idempotencyKey: 'hotel-acceptance-001'
        );

        $this->assertSame('completed', $sale->status);
        $this->assertSame('2960.00', (string) $sale->grand_total);

        // Verify exact remaining ingredient balances:
        $this->assertSame('9.0000', $inventory->getStockDecimal($fish, $shop));      // 10 - 1.0000 kg
        $this->assertSame('4.8800', $inventory->getStockDecimal($oil, $shop));       // 5 - 0.1200 l (120 ml)
        $this->assertSame('4.6000', $inventory->getStockDecimal($tomatoes, $shop));  // 5 - 0.4000 kg (400 g)
        $this->assertSame('2.8000', $inventory->getStockDecimal($onions, $shop));    // 3 - 0.2000 kg (200 g)
        $this->assertSame('0.9600', $inventory->getStockDecimal($spices, $shop));    // 1 - 0.0400 kg (40 g)
        $this->assertSame('0.9800', $inventory->getStockDecimal($salt, $shop));      // 1 - 0.0200 kg (20 g)
        $this->assertSame('18.0000', $inventory->getStockDecimal($water, $shop));    // 20 - 2

        $stewLine = SaleItem::where('sale_id', $sale->id)->where('product_id', $fishStew->id)->firstOrFail();
        $this->assertSame($recipe->active_version_id, (int) $stewLine->recipe_version_id);
        $this->assertNotNull($stewLine->movement_group_id);
        // 4 servings COGS = 4 * 236.25 = 945.00
        $this->assertSame('945.00', (string) $stewLine->cogs_total);
        $this->assertSame('236.25', (string) $stewLine->unit_cost);

        // Exactly 6 ingredient movements share the Fish Stew sale line's movement_group_id
        $groupedMovements = StockMovement::withoutGlobalScopes()
            ->where('movement_group_id', $stewLine->movement_group_id)
            ->get();
        $this->assertCount(6, $groupedMovements);

        // Consultation produced 0 stock movements
        $consultLine = SaleItem::where('sale_id', $sale->id)->where('product_id', $consultation->id)->firstOrFail();
        $this->assertNull($consultLine->movement_group_id);
        $this->assertSame('0.00', (string) $consultLine->cogs_total);

        // Accounting COGS = 945.00 (stew) + 60.00 (water) = 1005.00
        $journal = JournalEntry::query()
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'Sale')
            ->where('reference_id', (string) $sale->id)
            ->with('lines.account')
            ->firstOrFail();
        $cogsLine = $journal->lines->first(fn ($l) => $l->account->code === '5010');
        $this->assertSame('1005.00', (string) $cogsLine->debit);

        // Retry with same idempotency key does NOT double-deduct
        $retrySale = $saleService->createSale(
            shop: $shop,
            register: $register,
            user: $cashier,
            items: [
                ['product_id' => $fishStew->id, 'quantity' => 4],
                ['product_id' => $water->id, 'quantity' => 2],
                ['product_id' => $consultation->id, 'quantity' => 1],
            ],
            payments: [['method' => 'cash', 'amount' => 2960.00]],
            shift: $shift,
            idempotencyKey: 'hotel-acceptance-001'
        );
        $this->assertSame($sale->id, $retrySale->id);
        $this->assertSame('9.0000', $inventory->getStockDecimal($fish, $shop));

        // Activate a v2 recipe with double fish AFTER the sale; voiding must still restore v1's exact 1 kg fish!
        $recipes->createVersion($recipe, ['output_quantity' => 1], [
            ['component_product_id' => $fish->id, 'quantity' => 500, 'unit_id' => $g->id],
        ], $cashier, activate: true);

        $saleService->voidSale($sale, $cashier, 'Customer walked out');

        $this->assertSame('10.0000', $inventory->getStockDecimal($fish, $shop));
        $this->assertSame('5.0000', $inventory->getStockDecimal($oil, $shop));
        $this->assertSame('5.0000', $inventory->getStockDecimal($tomatoes, $shop));
        $this->assertSame('3.0000', $inventory->getStockDecimal($onions, $shop));
        $this->assertSame('1.0000', $inventory->getStockDecimal($spices, $shop));
        $this->assertSame('1.0000', $inventory->getStockDecimal($salt, $shop));
        $this->assertSame('20.0000', $inventory->getStockDecimal($water, $shop));

        $this->artisan('inventory:verify-ledger', ['--tenant' => $tenant->id])->assertExitCode(0);
    }

    public function test_mpesa_pending_recipe_reservation_blocks_concurrent_overselling_and_settles_or_releases(): void
    {
        [$tenant, $shop, $register, $cashier, $shift] = $this->bootstrapHotel();
        $inventory = app(InventoryService::class);
        $recipes = app(RecipeService::class);
        $saleService = app(SaleService::class);

        $enc = app(\App\Services\MpesaEncryptionService::class);
        $credential = MpesaCredential::create([
            'owner_type' => 'branch',
            'owner_id' => $shop->id,
            'tenant_id' => $tenant->id,
            'branch_id' => $shop->id,
            'environment' => 'sandbox',
            'shortcode' => '174379',
            'passkey' => $enc->encrypt('test-passkey'),
            'consumer_key' => $enc->encrypt('test-ck'),
            'consumer_secret' => $enc->encrypt('test-cs'),
            'callback_url' => 'https://example.test/api/mpesa/callback',
            'callback_token' => 'tok-recipe-mpesa-001',
            'callback_token_hash' => hash('sha256', 'tok-recipe-mpesa-001'),
            'is_active' => true,
            'is_default' => true,
        ]);

        Http::fake([
            'https://sandbox.safaricom.co.ke/oauth/v1/generate*' => Http::response(['access_token' => 'stk-token'], 200),
            'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest' => Http::response([
                'MerchantRequestID' => 'mr-recipe-1',
                'CheckoutRequestID' => 'cr-recipe-1',
                'ResponseCode' => '0',
                'CustomerMessage' => 'Success',
            ], 200),
        ]);

        $kg = Unit::whereNull('tenant_id')->where('code', 'kg')->firstOrFail();
        $g = Unit::whereNull('tenant_id')->where('code', 'g')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $fish = $this->makeProduct($tenant->id, 'Fish', 'MP-FISH', ProductItemType::RAW_MATERIAL, ConsumptionPolicy::OWN_STOCK, $kg->id, '800.00', true);
        // Only 0.5 kg = 500g fish in stock (enough for 2 servings @ 250g)
        $inventory->receiveStock($fish, $shop, '0.5000', $cashier, unitCost: '800.00');

        $fishStew = $this->makeProduct($tenant->id, 'Fish Stew', 'MP-STEW', ProductItemType::COMPOSITE, ConsumptionPolicy::RECIPE, $pcs->id, '0.00', false);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $fishStew->id, 'selling_price' => 450.00, 'tax_rate' => 0, 'tax_type' => 'inclusive', 'is_active' => true]);

        $recipes->createRecipe($fishStew, ['name' => 'Stew', 'output_quantity' => 1, 'output_unit_id' => $pcs->id, 'activate' => true], [
            ['component_product_id' => $fish->id, 'quantity' => 250, 'unit_id' => $g->id],
        ], $cashier);

        // Customer 1 starts M-Pesa STK push for 1 serving of Fish Stew (reserves 0.2500 kg of Fish)
        $stkResponse = $this->actingAs($cashier, 'web')->postJson(route('tenant.pos.mpesa.stk-push'), [
            'shift_id' => $shift->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'items' => [['product_id' => $fishStew->id, 'quantity' => 1]],
            'phone_number' => '0712345678',
        ], ['Idempotency-Key' => 'mpesa-recipe-1']);

        $stkResponse->assertStatus(202);
        $pendingSaleId = $stkResponse->json('sale_id');

        // Reservation must be on Fish (ingredient), NOT Fish Stew (composite)
        $this->assertDatabaseHas('sale_stock_reservations', [
            'sale_id' => $pendingSaleId,
            'product_id' => $fish->id,
            'quantity' => '0.2500',
            'status' => 'reserved',
        ]);
        $this->assertDatabaseMissing('sale_stock_reservations', [
            'sale_id' => $pendingSaleId,
            'product_id' => $fishStew->id,
        ]);

        // Customer 2 tries to buy 2 servings (needs 0.5000 kg, only 0.2500 kg unreserved!) -> MUST fail!
        TenantContext::setTenant($tenant);
        ShopContext::setShop($shop);
        try {
            $saleService->createSale(
                shop: $shop,
                register: $register,
                user: $cashier,
                items: [['product_id' => $fishStew->id, 'quantity' => 2]],
                payments: [['method' => 'cash', 'amount' => 900.00]],
                shift: $shift,
                idempotencyKey: 'cash-oversell-blocked'
            );
            $this->fail('Expected ValidationException due to reserved ingredient.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('reserved', strtolower(implode(' ', $e->validator->errors()->all())));
        }

        // Now M-Pesa callback confirms payment -> reservation consumed & 0.2500 kg Fish deducted
        $tx = MpesaTransaction::where('sale_id', $pendingSaleId)->firstOrFail();
        $this->postJson(route('mpesa.callback', $credential->callback_token), [
            'Body' => ['stkCallback' => [
                'MerchantRequestID' => $tx->merchant_request_id,
                'CheckoutRequestID' => $tx->checkout_request_id,
                'ResultCode' => 0,
                'ResultDesc' => 'Success',
                'CallbackMetadata' => ['Item' => [
                    ['Name' => 'Amount', 'Value' => 450],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'RCP0001'],
                ]],
            ]],
        ])->assertOk();

        $this->assertSame('completed', Sale::withoutGlobalScopes()->findOrFail($pendingSaleId)->status);
        $this->assertSame('0.2500', $inventory->getStockDecimal($fish, $shop));
        $this->assertSame('0.0000', (string) InventoryStock::withoutGlobalScopes()->where('shop_id', $shop->id)->where('product_id', $fish->id)->value('reserved_quantity'));
        $this->assertSame('consumed', SaleStockReservation::where('sale_id', $pendingSaleId)->value('status'));

        // Start a second M-Pesa pending sale and fail/release it -> reservation must be released cleanly
        TenantContext::setTenant($tenant);
        ShopContext::setShop($shop);
        $pending2 = $saleService->createPendingMpesaSale(
            shop: $shop,
            register: $register,
            user: $cashier,
            items: [['product_id' => $fishStew->id, 'quantity' => 1]],
            shift: $shift,
            notes: null,
            diningTableId: null,
            idempotencyKey: 'mpesa-recipe-2'
        );
        $this->assertSame('0.2500', (string) InventoryStock::withoutGlobalScopes()->where('shop_id', $shop->id)->where('product_id', $fish->id)->value('reserved_quantity'));

        $saleService->releasePendingMpesaStock($pending2);
        $this->assertSame('0.0000', (string) InventoryStock::withoutGlobalScopes()->where('shop_id', $shop->id)->where('product_id', $fish->id)->value('reserved_quantity'));
        $this->assertSame('released', SaleStockReservation::where('sale_id', $pending2->id)->value('status'));

        $this->artisan('inventory:verify-ledger', ['--tenant' => $tenant->id])->assertExitCode(0);
    }

    public function test_manual_consumption_and_negative_stock_capability_override(): void
    {
        [$tenant, $shop, $register, $cashier, $shift] = $this->bootstrapHotel();
        $inventory = app(InventoryService::class);
        $saleService = app(SaleService::class);

        $l = Unit::whereNull('tenant_id')->where('code', 'l')->firstOrFail();
        $pcs = Unit::whereNull('tenant_id')->where('code', 'pcs')->firstOrFail();

        $engineOil = $this->makeProduct($tenant->id, 'Engine Oil 5W30', 'ENG-OIL', ProductItemType::RAW_MATERIAL, ConsumptionPolicy::OWN_STOCK, $l->id, '900.00', true);
        $inventory->receiveStock($engineOil, $shop, '2', $cashier, unitCost: '900.00');

        $oilService = $this->makeProduct($tenant->id, 'Custom Oil Top-Up', 'SVC-TOPUP', ProductItemType::SERVICE, ConsumptionPolicy::MANUAL, $pcs->id, '0.00', false);
        CatalogItem::create(['tenant_id' => $tenant->id, 'product_id' => $oilService->id, 'selling_price' => 2500.00, 'tax_rate' => 0, 'tax_type' => 'inclusive', 'is_active' => true]);

        // Try consuming 3.5 L when only 2 L in stock -> must fail
        try {
            $saleService->createSale(
                shop: $shop,
                register: $register,
                user: $cashier,
                items: [[
                    'product_id' => $oilService->id,
                    'quantity' => 1,
                    'manual_consumptions' => [['product_id' => $engineOil->id, 'quantity' => 3.5, 'unit_id' => $l->id]],
                ]],
                payments: [['method' => 'cash', 'amount' => 2500.00]],
                shift: $shift,
                idempotencyKey: 'manual-fail-001'
            );
            $this->fail('Expected insufficient stock failure.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('insufficient stock', strtolower(implode(' ', $e->validator->errors()->all())));
        }

        // Explicitly enable negative_stock capability for this tenant -> succeeds
        $tenant->update(['settings' => ['capabilities' => ['inventory.negative_stock' => true]]]);

        $sale = $saleService->createSale(
            shop: $shop->fresh(),
            register: $register,
            user: $cashier,
            items: [[
                'product_id' => $oilService->id,
                'quantity' => 1,
                'manual_consumptions' => [['product_id' => $engineOil->id, 'quantity' => 3.5, 'unit_id' => $l->id]],
            ]],
            payments: [['method' => 'cash', 'amount' => 2500.00]],
            shift: $shift,
            idempotencyKey: 'manual-ok-001'
        );

        $this->assertSame('-1.5000', $inventory->getStockDecimal($engineOil, $shop));
        $item = SaleItem::where('sale_id', $sale->id)->firstOrFail();
        // 3.5 * 900 = 3150.00
        $this->assertSame('3150.00', (string) $item->cogs_total);
    }

    /** @return array{0: Tenant, 1: Shop, 2: Register, 3: User, 4: CashierShift} */
    private function bootstrapHotel(): array
    {
        $tenant = Tenant::factory()->create(['industry' => 'hotel']);
        TenantContext::setTenant($tenant);
        $shop = Shop::factory()->create(['tenant_id' => $tenant->id]);
        ShopContext::setShop($shop);
        $register = Register::create(['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Main Desk', 'code' => 'H1']);
        $role = TenantRole::create(['tenant_id' => $tenant->id, 'name' => 'Manager', 'slug' => 'mgr-'.uniqid()]);
        foreach (['pos.sale.create', 'pos.sale.void', 'pos.sales.view', 'inventory.view', 'inventory.receive'] as $permName) {
            $perm = TenantPermission::firstOrCreate(['name' => $permName], ['group' => 'pos', 'description' => $permName]);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->forTenant($tenant)->create();
        $user->roles()->attach($role->id);
        $user->shops()->attach($shop->id);
        $shift = CashierShift::create([
            'tenant_id' => $tenant->id,
            'shop_id' => $shop->id,
            'register_id' => $register->id,
            'user_id' => $user->id,
            'shift_number' => 'SH-HTL-1',
            'status' => 'open',
            'opening_float' => 0,
            'opened_at' => now(),
        ]);

        return [$tenant, $shop, $register, $user, $shift];
    }

    private function makeProduct(
        int $tenantId,
        string $name,
        string $sku,
        ProductItemType $itemType,
        ConsumptionPolicy $policy,
        int $baseUnitId,
        string $costPrice,
        bool $trackStock,
    ): Product {
        return Product::create([
            'tenant_id' => $tenantId,
            'name' => $name,
            'sku' => $sku,
            'item_type' => $itemType->value,
            'consumption_policy' => $policy->value,
            'base_unit_id' => $baseUnitId,
            'cost_price' => $costPrice,
            'track_stock' => $trackStock,
        ]);
    }
}
