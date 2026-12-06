<?php

namespace Database\Seeders;

use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Tenant;
use App\Support\SeederScopeContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SalonCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $scope = new SeederScopeContext;

        $tenant = Tenant::query()->where('slug', 'bloom-salon-spa')->firstOrFail();
        $shop = Shop::query()->where('tenant_id', $tenant->id)->where('code', 'BL-KIL')->firstOrFail();

        $services = [
            ['Wash, Cut & Style', 'BL-SVC-CUT', 'Hair Services', '1800.00'],
            ['Wash & Blow Dry', 'BL-SVC-BLOWDRY', 'Hair Services', '1200.00'],
            ['Silk Press', 'BL-SVC-SILK', 'Hair Services', '2500.00'],
            ['Knotless Braids - Medium', 'BL-SVC-BRAIDS', 'Hair Services', '6500.00'],
            ['Relaxer & Treatment', 'BL-SVC-RELAXER', 'Hair Services', '3500.00'],
            ['Classic Barber Cut', 'BL-SVC-BARBER', 'Barber Services', '800.00'],
            ['Beard Trim & Shape', 'BL-SVC-BEARD', 'Barber Services', '500.00'],
            ['Kids Haircut', 'BL-SVC-KIDS', 'Barber Services', '600.00'],
            ['Deep Tissue Massage 60 min', 'BL-SVC-MASSAGE', 'Spa & Beauty', '4500.00'],
            ['Swedish Massage 60 min', 'BL-SVC-SWEDISH', 'Spa & Beauty', '4000.00'],
            ['Manicure', 'BL-SVC-MANICURE', 'Spa & Beauty', '1200.00'],
            ['Pedicure', 'BL-SVC-PEDICURE', 'Spa & Beauty', '1500.00'],
            ['Facial Cleanse & Glow', 'BL-SVC-FACIAL', 'Spa & Beauty', '3000.00'],
        ];

        DB::transaction(function () use ($tenant, $shop, $services): void {
            foreach ($services as [$name, $sku, $categoryName, $price]) {
                $category = Category::query()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'slug' => Str::slug($categoryName)],
                    ['name' => $categoryName, 'description' => 'Bloom salon and spa services.', 'is_active' => true],
                );
                $product = Product::query()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'sku' => $sku],
                    [
                        'category_id' => $category->id,
                        'name' => $name,
                        'unit_of_measure' => 'service',
                        'cost_price' => '0.00',
                        'selling_price' => $price,
                        'tax_rate' => '16.00',
                        'tax_type' => 'inclusive',
                        'track_stock' => false,
                        'reorder_level' => 0,
                        'is_active' => true,
                    ],
                );
                CatalogItem::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'product_id' => $product->id],
                    ['category_id' => $category->id, 'selling_price' => $price, 'tax_rate' => '16.00', 'tax_type' => 'inclusive', 'is_active' => true],
                );
                InventoryStock::query()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id],
                    ['quantity' => '0.0000', 'reserved_quantity' => '0.0000'],
                );
            }
        });

        $this->command?->info('Reseeded Bloom Salon with 13 bookable and chargeable services.');
    }
}
