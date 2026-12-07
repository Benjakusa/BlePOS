<?php

namespace Tests\Feature;

use Database\Seeders\HotelTenantSeeder;
use Database\Seeders\RestaurantTenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regression: seeders used to write inventory_stocks.quantity directly, leaving balances with
 * no opening movement. The first sale then made the ledger sum differ from the stock balance by
 * exactly the opening quantity (e.g. stock 79 vs ledger -1 for an opening of 80).
 */
class SeededInventoryLedgerConsistencyTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{class-string}> */
    public static function seeders(): array
    {
        return [
            'hotel' => [HotelTenantSeeder::class],
            'restaurant' => [RestaurantTenantSeeder::class],
        ];
    }

    #[DataProvider('seeders')]
    public function test_seeded_opening_stock_reconciles_with_the_movement_ledger(string $seeder): void
    {
        $this->seed($seeder);

        $stockRows = DB::table('inventory_stocks')->where('quantity', '>', 0)->count();
        $this->assertGreaterThan(0, $stockRows, 'The seeder should create stocked products.');

        Artisan::call('inventory:verify-ledger', ['--json' => true]);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([], $report['discrepancies'], 'Seeded balances must be fully backed by ledger movements.');
    }

    #[DataProvider('seeders')]
    public function test_reseeding_does_not_reset_or_duplicate_opening_stock(string $seeder): void
    {
        $this->seed($seeder);
        $movements = DB::table('stock_movements')->count();
        $quantities = DB::table('inventory_stocks')->orderBy('id')->pluck('quantity', 'id')->all();

        $this->seed($seeder);

        $this->assertSame($movements, DB::table('stock_movements')->count());
        $this->assertSame($quantities, DB::table('inventory_stocks')->orderBy('id')->pluck('quantity', 'id')->all());
    }
}
