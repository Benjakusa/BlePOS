<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\IndustryTemplate;
use App\Models\InventoryStock;
use App\Models\Plan;
use App\Models\PrintJob;
use App\Models\PrintJobItem;
use App\Models\PrintMaterial;
use App\Models\PrintPayment;
use App\Models\PrintQuote;
use App\Models\Product;
use App\Models\Register;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantRole;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ModuleService;
use App\Services\Printing\PrintMaterialCatalogue;
use App\Services\ShopContext;
use App\Services\TenantContext;
use App\Services\TenantRoleTemplateService;
use App\Support\SeederScopeContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PrintingBrandingDemoSeeder extends Seeder
{
    private const OWNER_PASSWORD = 'BrightMarkOwner@2026!';

    private const CASHIER_PASSWORD = 'BrightMarkCounter@2026!';

    private const DESIGNER_PASSWORD = 'BrightMarkDesign@2026!';

    private const PRODUCTION_PASSWORD = 'BrightMarkPress@2026!';

    public function run(): void
    {
        $scope = new SeederScopeContext;
        $this->call(ModuleCatalogueSeeder::class);

        $plan = Plan::query()->firstOrCreate(
            ['code' => 'trial'],
            [
                'name' => 'Free Trial (14 Days)',
                'description' => '14-day demo subscription for business workflows.',
                'currency' => 'KES',
                'monthly_price' => 0,
                'annual_price' => 0,
                'trial_days' => 14,
                'max_shops' => 3,
                'max_users' => 15,
                'max_registers' => 5,
                'max_warehouses' => 2,
                'is_active' => true,
                'features' => ['pos', 'inventory', 'printing', 'quotes', 'staff-management'],
            ],
        );

        $tenant = Tenant::query()->firstOrNew(['slug' => 'brightmark-branding-studio']);
        $tenant->fill([
            'name' => 'BrightMark Branding & Print Studio',
            'trading_name' => 'BrightMark Print',
            'code' => $tenant->code ?: Tenant::generateUniqueCode(),
            'registration_number' => 'DEMO-BR-2026-001',
            'business_type' => 'printing-branding',
            'industry' => 'printing-branding',
            'status' => 'trial',
            'owner_name' => 'Amina Wanjiru',
            'owner_email' => 'owner@brightmark.test',
            'owner_phone' => '+254700404001',
            'country' => 'KEN',
            'county' => 'Nairobi',
            'city' => 'Nairobi',
            'address' => 'Mombasa Road, Nairobi',
            'currency' => 'KES',
            'timezone' => 'Africa/Nairobi',
            'settings' => ['theme' => 'light', 'tax_rate' => 16.0],
        ])->save();

        TenantDomain::query()->updateOrCreate(
            ['domain' => 'brightmark.blepos.local'],
            ['tenant_id' => $tenant->id, 'is_primary' => true, 'is_verified' => true],
        );

        TenantContext::setTenant($tenant);
        Subscription::query()->updateOrCreate(
            ['tenant_id' => $tenant->id],
            [
                'plan_id' => $plan->id,
                'status' => 'trialing',
                'billing_cycle' => 'monthly',
                'starts_at' => now(),
                'trial_ends_at' => now()->addDays(14),
                'renews_at' => now()->addDays(14),
            ],
        );

        TenantContext::setTenant($tenant);
        try {
            $template = IndustryTemplate::query()->where('slug', 'printing-branding')->firstOrFail();
            app(ModuleService::class)->applyIndustryTemplate($tenant, $template);

            $roleService = app(TenantRoleTemplateService::class);
            $roleService->createTemplateRoles($tenant);
            $roleService->assignTemplatePermissions($tenant);

            $shop = Shop::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'code' => 'BM-MAIN'],
                [
                    'name' => 'BrightMark Studio - Nairobi',
                    'branch_number' => '001',
                    'phone' => '+254700404001',
                    'email' => 'studio@brightmark.test',
                    'address' => 'Mombasa Road, Nairobi',
                    'county' => 'Nairobi',
                    'city' => 'Nairobi',
                    'currency' => 'KES',
                    'timezone' => 'Africa/Nairobi',
                    'receipt_header' => "BRIGHTMARK BRANDING & PRINT STUDIO\nMombasa Road, Nairobi",
                    'receipt_footer' => 'Thank you for choosing BrightMark.',
                    'is_active' => true,
                ],
            );
            ShopContext::setShop($shop);

            Register::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'code' => 'BM-TILL-01'],
                ['name' => 'Studio Counter', 'is_active' => true],
            );
            Warehouse::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'code' => 'BM-PROD'],
                ['shop_id' => $shop->id, 'name' => 'Print Production Store', 'location' => 'Main studio', 'is_active' => true],
            );

            $roles = TenantRole::query()->where('tenant_id', $tenant->id)->get()->keyBy('slug');
            $cashierRole = TenantRole::query()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'slug' => 'cashier'],
                ['name' => 'Cashier', 'description' => 'POS checkout, shifts, and receipts.', 'is_system' => true],
            );
            $roleService->assignDefaultsToNewRoles($tenant, [$cashierRole]);
            $roles->put('cashier', $cashierRole);

            $staff = [
                ['name' => 'Amina Wanjiru (Owner)', 'email' => 'owner@brightmark.test', 'phone' => '+254700404001', 'role' => 'owner', 'password' => self::OWNER_PASSWORD],
                ['name' => 'Kevin Mwangi (Counter)', 'email' => 'counter@brightmark.test', 'phone' => '+254700404002', 'role' => 'cashier', 'password' => self::CASHIER_PASSWORD],
                ['name' => 'Njeri Kamau (Designer)', 'email' => 'designer@brightmark.test', 'phone' => '+254700404003', 'role' => 'designer', 'password' => self::DESIGNER_PASSWORD],
                ['name' => 'Peter Otieno (Production)', 'email' => 'production@brightmark.test', 'phone' => '+254700404004', 'role' => 'production-operator', 'password' => self::PRODUCTION_PASSWORD],
            ];
            foreach ($staff as $person) {
                $user = User::query()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'email' => $person['email']],
                    [
                        'name' => $person['name'],
                        'password' => Hash::make($person['password']),
                        'status' => 'active',
                        'phone' => $person['phone'],
                        'must_reset_password' => false,
                        'email_verified_at' => now(),
                    ],
                );
                $role = $roles->get($person['role']);
                if ($role) {
                    $user->roles()->sync([$role->id]);
                }
                $user->shops()->sync([$shop->id => ['is_primary' => true]]);
            }

            $this->seedCatalog($tenant, $shop);
            app(PrintMaterialCatalogue::class)->seedForShop($tenant->id, $shop->id);
            $this->seedMaterialsAndJobs($tenant, $shop);
        } finally {
            TenantContext::clear();
            ShopContext::clear();
        }

        $this->command?->info('Seeded BrightMark Branding & Print Studio and demo staff.');
    }

    private function seedCatalog(Tenant $tenant, Shop $shop): void
    {
        $categories = [
            'Print Services' => 'Digital, large-format, and finishing services.',
            'Branded Merchandise' => 'Printed merchandise and promotional products.',
        ];
        $categoryModels = [];
        foreach ($categories as $name => $description) {
            $categoryModels[$name] = Category::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'slug' => Str::slug($name)],
                ['name' => $name, 'description' => $description, 'is_active' => true],
            );
        }

        $products = [
            ['name' => 'A3 Full-Colour Posters', 'sku' => 'BM-PRINT-A3', 'category' => 'Print Services', 'unit' => 'piece', 'cost' => 80, 'price' => 250, 'stock' => 250],
            ['name' => 'Pull-Up Banner 850 x 2000 mm', 'sku' => 'BM-BANNER-PULLUP', 'category' => 'Print Services', 'unit' => 'piece', 'cost' => 4200, 'price' => 8500, 'stock' => 12],
            ['name' => 'Branded Ceramic Mug', 'sku' => 'BM-MUG-11OZ', 'category' => 'Branded Merchandise', 'unit' => 'piece', 'cost' => 350, 'price' => 900, 'stock' => 60],
            ['name' => 'A5 Branded Notebooks', 'sku' => 'BM-NOTE-A5', 'category' => 'Branded Merchandise', 'unit' => 'piece', 'cost' => 180, 'price' => 450, 'stock' => 100],
        ];

        foreach ($products as $item) {
            $product = Product::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'sku' => $item['sku']],
                [
                    'category_id' => $categoryModels[$item['category']]->id,
                    'name' => $item['name'],
                    'unit_of_measure' => $item['unit'],
                    'cost_price' => $item['cost'],
                    'selling_price' => $item['price'],
                    'tax_rate' => 16,
                    'tax_type' => 'inclusive',
                    'track_stock' => true,
                    'reorder_level' => 5,
                    'is_active' => true,
                ],
            );
            InventoryStock::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id],
                ['quantity' => $item['stock'], 'reserved_quantity' => 0],
            );
        }
    }

    private function seedMaterialsAndJobs(Tenant $tenant, Shop $shop): void
    {
        foreach ([
            ['name' => 'Matte self-adhesive vinyl', 'unit' => 'metre', 'quantity' => 180, 'reorder' => 25, 'cost' => 420],
            ['name' => '3 mm PVC foam board', 'unit' => 'sheet', 'quantity' => 45, 'reorder' => 8, 'cost' => 1450],
            ['name' => 'A3 300 gsm art card', 'unit' => 'sheet', 'quantity' => 600, 'reorder' => 100, 'cost' => 22],
            ['name' => 'Eco-solvent ink set', 'unit' => 'litre', 'quantity' => 12, 'reorder' => 3, 'cost' => 6900],
        ] as $material) {
            PrintMaterial::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'name' => $material['name']],
                [
                    'unit' => $material['unit'],
                    'quantity_on_hand' => $material['quantity'],
                    'reorder_level' => $material['reorder'],
                    'cost_per_unit' => $material['cost'],
                ],
            );
        }

        $jobs = [
            [
                'title' => 'Northstar Coffee - Brand Launch Kit',
                'customer_name' => 'Northstar Coffee Roasters',
                'customer_phone' => '+254711404101',
                'status' => 'in_production',
                'total' => 89900,
                'deposit' => 30000,
                'item' => 'Logo refresh, menu boards, and launch posters',
                'notes' => 'Demo job: prepare artwork, two menu boards, and 250 launch posters.',
                'accepted' => true,
            ],
            [
                'title' => 'Kijani Organics - Product Label Run',
                'customer_name' => 'Kijani Organics Ltd',
                'customer_phone' => '+254722404102',
                'status' => 'approved',
                'total' => 38500,
                'deposit' => 12000,
                'item' => 'Water-resistant labels, 500 units',
                'notes' => 'Demo job: CMYK label print with matte laminate.',
                'accepted' => true,
            ],
            [
                'title' => 'Mtoni Dental - Reception Wall Signage',
                'customer_name' => 'Mtoni Dental Centre',
                'customer_phone' => '+254733404103',
                'status' => 'quote',
                'total' => 56000,
                'deposit' => 0,
                'item' => 'Reception wall sign and door labels',
                'notes' => 'Demo job: 3 mm PVC lettering with standoff fittings.',
                'accepted' => false,
            ],
        ];

        foreach ($jobs as $data) {
            $job = PrintJob::query()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'title' => $data['title']],
                [
                    'shop_id' => $shop->id,
                    'customer_name' => $data['customer_name'],
                    'customer_phone' => $data['customer_phone'],
                    'status' => $data['status'],
                    'deposit_amount' => $data['deposit'],
                    'deposit_paid_at' => $data['deposit'] > 0 ? now()->subDays(2) : null,
                    'total_amount' => $data['total'],
                    'balance_due' => $data['total'] - $data['deposit'],
                    'notes' => $data['notes'],
                ],
            );

            PrintQuote::query()->firstOrCreate(
                ['job_id' => $job->id, 'version' => 1],
                [
                    'tenant_id' => $tenant->id,
                    'shop_id' => $shop->id,
                    'subtotal' => round($data['total'] / 1.16, 2),
                    'total' => $data['total'],
                    'is_accepted' => $data['accepted'],
                    'accepted_at' => $data['accepted'] ? now()->subDays(2) : null,
                    'notes' => 'Seeded demo quote.',
                ],
            );

            if (! $job->items()->where('description', $data['item'])->exists()) {
                PrintJobItem::query()->create([
                    'job_id' => $job->id,
                    'tenant_id' => $tenant->id,
                    'shop_id' => $shop->id,
                    'description' => $data['item'],
                    'quantity' => 1,
                    'unit_price' => $data['total'],
                    'total' => $data['total'],
                    'is_labour' => true,
                ]);
            }

            if ($data['deposit'] > 0) {
                PrintPayment::query()->firstOrCreate(
                    ['job_id' => $job->id, 'type' => 'deposit'],
                    [
                        'tenant_id' => $tenant->id,
                        'shop_id' => $shop->id,
                        'amount' => $data['deposit'],
                        'method' => 'cash',
                        'reference' => 'DEMO-'.strtoupper(Str::random(6)),
                        'payment_meta' => ['source' => 'demo_seed'],
                        'paid_at' => now()->subDays(2),
                    ],
                );
            }
        }
    }
}
