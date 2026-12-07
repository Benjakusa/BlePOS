<?php

namespace Database\Seeders;

use App\Models\AgrovetCreditLedger;
use App\Models\AgrovetCustomer;
use App\Models\AgrovetProduct;
use App\Models\AgrovetPurchase;
use App\Models\AgrovetSale;
use App\Models\AgrovetSupplier;
use App\Models\CatalogItem;
use App\Models\IndustryTemplate;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Register;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantRole;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\ModuleService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use App\Services\TenantRoleTemplateService;
use App\Support\SeederScopeContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoAgrovetSeeder extends Seeder
{
    private const OWNER_EMAIL = 'owner@greenharvest.test';

    private const OWNER_PASSWORD = 'GreenHarvestOwner@2026!';

    private const ATTENDANT_EMAIL = 'attendant@greenharvest.test';

    private const ATTENDANT_PASSWORD = 'GreenHarvestAttendant@2026!';

    public function run(): void
    {
        $scope = new SeederScopeContext;
        $this->call(ModuleCatalogueSeeder::class);

        $plan = Plan::query()->firstOrCreate(
            ['code' => 'trial'],
            [
                'name' => 'Free Trial',
                'description' => '14-day demo subscription.',
                'currency' => 'KES',
                'monthly_price' => 0,
                'annual_price' => 0,
                'trial_days' => 14,
                'max_shops' => 3,
                'max_users' => 15,
                'max_registers' => 5,
                'max_warehouses' => 2,
                'is_active' => true,
                'features' => ['pos', 'inventory', 'agrovet', 'staff-management'],
            ],
        );

        $tenant = Tenant::query()->firstOrNew(['slug' => 'greenharvest-agrovet']);
        $tenant->fill([
            'name' => 'GreenHarvest Agrovet & Farm Supplies',
            'trading_name' => 'GreenHarvest Agrovet',
            'code' => $tenant->code ?: Tenant::generateUniqueCode(),
            'registration_number' => 'DEMO-AG-2026-001',
            'business_type' => 'agrovet',
            'industry' => 'agrovet',
            'status' => 'trial',
            'owner_name' => 'Mary Wanjiku',
            'owner_email' => self::OWNER_EMAIL,
            'owner_phone' => '+254700505001',
            'country' => 'KEN',
            'county' => 'Nakuru',
            'city' => 'Nakuru',
            'address' => 'Kenyatta Avenue, Nakuru',
            'currency' => 'KES',
            'timezone' => 'Africa/Nairobi',
            'settings' => ['demo' => true, 'tax_rate' => 0],
        ])->save();

        TenantDomain::query()->updateOrCreate(
            ['domain' => 'greenharvest.blepos.local'],
            ['tenant_id' => $tenant->id, 'is_primary' => true, 'is_verified' => true],
        );
        Subscription::query()->updateOrCreate(
            ['tenant_id' => $tenant->id],
            [
                'plan_id' => $plan->id,
                'status' => 'trialing',
                'billing_cycle' => 'monthly',
                'starts_at' => now(),
                'trial_ends_at' => now()->addDays(14),
                'renews_at' => now()->addDays(14),
                'grace_ends_at' => null,
                'cancelled_at' => null,
            ],
        );

        TenantContext::setTenant($tenant);
        try {
            $shop = Shop::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'code' => 'GH-NAK'],
                [
                    'name' => 'GreenHarvest Nakuru Main',
                    'branch_number' => '001',
                    'phone' => '+254700505001',
                    'email' => self::OWNER_EMAIL,
                    'address' => 'Kenyatta Avenue, Nakuru',
                    'county' => 'Nakuru',
                    'city' => 'Nakuru',
                    'currency' => 'KES',
                    'timezone' => 'Africa/Nairobi',
                    'is_active' => true,
                ],
            );
            ShopContext::setShop($shop);

            Register::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'code' => 'GH-TILL-01'],
                ['name' => 'Agrovet Sales Counter', 'is_active' => true],
            );

            app(ModuleService::class)->applyIndustryTemplate(
                $tenant,
                IndustryTemplate::query()->where('slug', 'agrovet')->firstOrFail(),
            );
            $roleService = app(TenantRoleTemplateService::class);
            $roleService->createTemplateRoles($tenant);
            $roleService->assignTemplatePermissions($tenant);
            $roles = TenantRole::query()->where('tenant_id', $tenant->id)->get()->keyBy('slug');

            $owner = $this->user($tenant, self::OWNER_EMAIL, 'Mary Wanjiku (Owner)', self::OWNER_PASSWORD, '+254700505001');
            $owner->roles()->sync([$roles['owner']->id]);
            $owner->shops()->sync([$shop->id => ['is_primary' => true]]);

            $attendant = $this->user($tenant, self::ATTENDANT_EMAIL, 'Peter Mwangi (Agrovet Attendant)', self::ATTENDANT_PASSWORD, '+254700505002');
            $attendant->roles()->sync([$roles['agrovet-attendant']->id]);
            $attendant->shops()->sync([$shop->id => ['is_primary' => true]]);

            $supplier = AgrovetSupplier::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => 'Rift Valley Farm Inputs Ltd'],
                ['phone' => '+254711505010', 'address' => 'Industrial Area, Nakuru', 'credit_terms' => 30],
            );

            $catalog = [
                ['name' => 'DAP Fertilizer 50kg', 'sku' => 'GH-DAP-01', 'category' => 'Fertilizers', 'unit_base' => 'bag', 'unit_alt' => 'kg', 'conversion_factor' => 50, 'grade' => '18-46-0', 'reorder_level' => 12, 'batch' => 'GH-DAP-2601', 'quantity' => 40, 'unit_cost' => 4200, 'selling_price' => 4800, 'expiry' => now()->addMonths(30)->toDateString()],
                ['name' => 'Hybrid Maize Seed 2kg', 'sku' => 'GH-SEED-01', 'category' => 'Seeds', 'unit_base' => 'packet', 'unit_alt' => null, 'conversion_factor' => 1, 'grade' => 'H6213', 'reorder_level' => 20, 'batch' => 'GH-SEED-2601', 'quantity' => 80, 'unit_cost' => 650, 'selling_price' => 800, 'expiry' => now()->addMonths(18)->toDateString()],
                ['name' => 'Lambda-Cyhalothrin 1L', 'sku' => 'GH-PEST-01', 'category' => 'Crop Protection', 'unit_base' => 'bottle', 'unit_alt' => 'ml', 'conversion_factor' => 1000, 'grade' => '5% EC', 'reorder_level' => 10, 'batch' => 'GH-PEST-2601', 'quantity' => 24, 'unit_cost' => 980, 'selling_price' => 1250, 'expiry' => now()->addMonths(24)->toDateString()],
            ];

            $products = [];
            foreach ($catalog as $item) {
                $inventoryProduct = Product::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'name' => $item['name']],
                    [
                        'sku' => $item['sku'],
                        'unit_of_measure' => $item['unit_base'],
                        'cost_price' => $item['unit_cost'],
                        'selling_price' => $item['selling_price'],
                        'tax_rate' => 0,
                        'tax_type' => 'inclusive',
                        'track_stock' => true,
                        'reorder_level' => $item['reorder_level'],
                        'is_active' => true,
                    ],
                );
                CatalogItem::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'product_id' => $inventoryProduct->id],
                    ['category_id' => null, 'selling_price' => $item['selling_price'], 'tax_rate' => 0, 'tax_type' => 'inclusive', 'is_active' => true],
                );
                $product = AgrovetProduct::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => $item['name']],
                    [
                        'inventory_product_id' => $inventoryProduct->id,
                        'category' => $item['category'],
                        'unit_base' => $item['unit_base'],
                        'unit_alt' => $item['unit_alt'],
                        'conversion_factor' => $item['conversion_factor'],
                        'grade' => $item['grade'],
                        'reorder_level' => $item['reorder_level'],
                        'is_active' => true,
                    ],
                );
                $products[$item['name']] = ['agrovet' => $product, 'inventory' => $inventoryProduct, 'item' => $item];

                $purchase = AgrovetPurchase::query()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'batch_number' => $item['batch']],
                    [
                        'supplier_id' => $supplier->id,
                        'product_id' => $product->id,
                        'expiry_date' => $item['expiry'],
                        'quantity' => $item['quantity'],
                        'unit_cost' => $item['unit_cost'],
                        'total_cost' => $item['quantity'] * $item['unit_cost'],
                        'payment_status' => 'paid',
                        'purchased_at' => now()->subDays(3),
                    ],
                );
            }

            $customer = AgrovetCustomer::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'phone' => '+254722505020'],
                [
                    'name' => 'Wanjiku Njeri',
                    'village' => 'Njoro',
                    'credit_limit' => 25000,
                    'credit_balance' => 1600,
                    'is_active' => true,
                ],
            );
            $sale = AgrovetSale::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'sale_number' => 'GH-CR-0001'],
                [
                    'customer_id' => $customer->id,
                    'product_id' => $products['Hybrid Maize Seed 2kg']['agrovet']->id,
                    'quantity' => 2,
                    'total_amount' => 1600,
                    'payment_type' => 'credit',
                    'reference' => 'GH-CREDIT-0001',
                    'payment_meta' => ['seeded_demo' => true],
                    'sold_at' => now()->subDay(),
                    'notes' => 'Demo farmer credit sale: 2 packets of Hybrid Maize Seed at KES 800 each.',
                ],
            );
            AgrovetCreditLedger::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'reference' => 'GH-CREDIT-0001', 'type' => 'sale'],
                ['customer_id' => $customer->id, 'amount' => $sale->total_amount, 'method' => null, 'payment_meta' => ['seeded_demo' => true]],
            );
            $inventory = app(InventoryService::class);
            foreach ($products as $name => $seedProduct) {
                $product = $seedProduct['inventory'];
                $targetQuantity = (float) $seedProduct['item']['quantity'] - ($name === 'Hybrid Maize Seed 2kg' ? 2 : 0);
                $difference = $targetQuantity - $inventory->getStock($product, $shop);
                if (abs($difference) > 0.00005) {
                    $inventory->adjustStock(
                        product: $product,
                        shop: $shop,
                        quantityDelta: $difference,
                        type: 'adjustment',
                        reason: 'Idempotent GreenHarvest demo inventory seed.',
                        referenceType: 'DemoAgrovetSeeder',
                        referenceId: $product->id,
                    );
                }
            }
        } finally {
            TenantContext::clear();
            ShopContext::clear();
        }

        $this->command?->info('Seeded GreenHarvest Agrovet & Farm Supplies with demo users, catalog, batches, supplier, and farmer credit.');
    }

    private function user(Tenant $tenant, string $email, string $name, string $password, string $phone): User
    {
        return User::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'status' => 'active',
                'phone' => $phone,
                'must_reset_password' => false,
                'email_verified_at' => now(),
            ],
        );
    }
}
