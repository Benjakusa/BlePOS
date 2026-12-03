<?php

namespace Database\Seeders;

use App\Support\SeederScopeContext;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $scope = new SeederScopeContext;
        $this->call([
            PlatformRoleSeeder::class,
            ModuleCatalogueSeeder::class,
            DemoBusinessesSeeder::class,
            DemoAgrovetSeeder::class,
            HotelTenantSeeder::class,
            RestaurantTenantSeeder::class,
            PharmacyDemoSeeder::class,
            ParcelDeliveryDemoSeeder::class,
            PrintingBrandingDemoSeeder::class,
        ]);
    }
}
