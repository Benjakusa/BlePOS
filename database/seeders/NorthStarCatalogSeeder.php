<?php

namespace Database\Seeders;

use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Shop;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Support\SeederScopeContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class NorthStarCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $scope = new SeederScopeContext;
        $tenant = Tenant::query()->where('code', 'WHOLESALE-DEMO-01')->firstOrFail();
        $shop = Shop::query()->where('tenant_id', $tenant->id)->where('code', 'NS-DEPOT')->firstOrFail();

        $this->seedCatalog($tenant, $shop);
        $this->command?->info('Seeded NorthStar wholesale products across 8 categories.');
    }

    public function seedCatalog(Tenant $tenant, Shop $shop): void
    {
        Warehouse::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'code' => 'NS-WH-01'],
            ['shop_id' => $shop->id, 'name' => 'NorthStar Main Warehouse', 'location' => 'Athi River Road, Nairobi', 'is_active' => true],
        );

        $products = [
            ['Grade 1 Maize Flour 2kg', 'NS-MF-2KG', 'Dry Goods', 'bag', '105.00', '135.00', '240.0000'],
            ['Long Grain Rice 5kg', 'NS-RICE-5KG', 'Dry Goods', 'bag', '530.00', '620.00', '160.0000'],
            ['Cooking Oil 20L', 'NS-OIL-20L', 'Dry Goods', 'jerrycan', '4600.00', '5200.00', '35.0000'],
            ['Wheat Flour 2kg', 'NS-WF-2KG', 'Dry Goods', 'bag', '145.00', '185.00', '130.0000'],
            ['White Sugar 2kg', 'NS-SUGAR-2KG', 'Dry Goods', 'bag', '290.00', '350.00', '95.0000'],
            ['Green Grams 1kg', 'NS-GRAMS-1KG', 'Dry Goods', 'bag', '180.00', '230.00', '75.0000'],
            ['Red Kidney Beans 2kg', 'NS-BEANS-2KG', 'Dry Goods', 'bag', '320.00', '390.00', '80.0000'],
            ['Pishori Rice 2kg', 'NS-PISHORI-2KG', 'Dry Goods', 'bag', '380.00', '460.00', '60.0000'],
            ['Bottled Water 500ml (24 Pack)', 'NS-WATER-24', 'Beverages', 'crate', '240.00', '320.00', '45.0000'],
            ['Soda Assorted 300ml (24 Pack)', 'NS-SODA-24', 'Beverages', 'crate', '720.00', '900.00', '32.0000'],
            ['Black Tea Leaves 1kg', 'NS-TEA-1KG', 'Beverages', 'packet', '410.00', '520.00', '48.0000'],
            ['Instant Coffee 200g', 'NS-COFFEE-200', 'Beverages', 'jar', '390.00', '490.00', '30.0000'],
            ['UHT Whole Milk 1L (12 Pack)', 'NS-MILK-12', 'Beverages', 'carton', '1080.00', '1320.00', '28.0000'],
            ['Baked Beans 400g (12 Pack)', 'NS-BEANS-CAN-12', 'Canned & Packaged Foods', 'carton', '720.00', '900.00', '24.0000'],
            ['Tomato Paste 400g (12 Pack)', 'NS-TOMATO-12', 'Canned & Packaged Foods', 'carton', '600.00', '780.00', '20.0000'],
            ['Spaghetti 500g (20 Pack)', 'NS-PASTA-20', 'Canned & Packaged Foods', 'carton', '1000.00', '1280.00', '25.0000'],
            ['Tuna Chunks 185g (12 Pack)', 'NS-TUNA-12', 'Canned & Packaged Foods', 'carton', '1440.00', '1800.00', '15.0000'],
            ['Laundry Detergent 2kg', 'NS-DETERGENT-2KG', 'Cleaning Supplies', 'packet', '280.00', '360.00', '55.0000'],
            ['Dishwashing Liquid 5L', 'NS-DISH-5L', 'Cleaning Supplies', 'jerrycan', '650.00', '850.00', '22.0000'],
            ['Household Bleach 1L (12 Pack)', 'NS-BLEACH-12', 'Cleaning Supplies', 'carton', '540.00', '720.00', '18.0000'],
            ['Floor Cleaner 5L', 'NS-FLOOR-5L', 'Cleaning Supplies', 'jerrycan', '570.00', '760.00', '20.0000'],
            ['Bathing Soap 800g (12 Pack)', 'NS-SOAP-12', 'Personal Care', 'carton', '960.00', '1200.00', '26.0000'],
            ['Petroleum Jelly 250ml (12 Pack)', 'NS-JELLY-12', 'Personal Care', 'carton', '840.00', '1080.00', '14.0000'],
            ['Toothpaste 150ml (12 Pack)', 'NS-TOOTHPASTE-12', 'Personal Care', 'carton', '1080.00', '1380.00', '16.0000'],
            ['Toilet Tissue 10 Roll Pack', 'NS-TISSUE-10', 'Paper & Packaging', 'pack', '420.00', '560.00', '38.0000'],
            ['Kraft Shopping Bags (100 Pack)', 'NS-KRAFT-100', 'Paper & Packaging', 'bundle', '350.00', '480.00', '42.0000'],
            ['A4 Copier Paper (5 Ream Carton)', 'NS-PAPER-A4-5', 'Stationery', 'carton', '2100.00', '2600.00', '18.0000'],
            ['Blue Ballpoint Pens (50 Pack)', 'NS-PENS-BLUE-50', 'Stationery', 'box', '450.00', '650.00', '24.0000'],
            ['Packaging Tape 48mm (6 Pack)', 'NS-TAPE-6', 'Packaging Materials', 'pack', '390.00', '540.00', '20.0000'],
            ['Stretch Film 500mm', 'NS-STRETCH-500', 'Packaging Materials', 'roll', '680.00', '900.00', '12.0000'],
        ];

        foreach ($products as [$name, $sku, $categoryName, $unit, $cost, $price, $stock]) {
            $category = Category::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'slug' => Str::slug($categoryName)],
                ['name' => $categoryName, 'description' => 'NorthStar wholesale '.$categoryName.' catalogue.', 'is_active' => true],
            );
            $product = Product::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'sku' => $sku],
                [
                    'category_id' => $category->id,
                    'name' => $name,
                    'unit_of_measure' => $unit,
                    'cost_price' => $cost,
                    'selling_price' => $price,
                    'tax_rate' => '16.00',
                    'tax_type' => 'inclusive',
                    'track_stock' => true,
                    'reorder_level' => 10,
                    'is_active' => true,
                ],
            );
            CatalogItem::withoutGlobalScopes()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'product_id' => $product->id],
                ['category_id' => $category->id, 'selling_price' => $price, 'tax_rate' => '16.00', 'tax_type' => 'inclusive', 'is_active' => true],
            );
            InventoryStock::query()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'shop_id' => $shop->id, 'product_id' => $product->id],
                ['quantity' => $stock, 'reserved_quantity' => '0.0000'],
            );
        }
    }
}
