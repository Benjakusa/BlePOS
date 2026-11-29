<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_job_items', function (Blueprint $table) {
            $table->unsignedBigInteger('print_job_id')->nullable()->after('id');
            $table->string('item_type', 32)->default('other')->after('shop_id');
            $table->json('specs')->nullable()->after('quantity');
            $table->bigInteger('unit_price_minor')->default(0)->after('specs');
            $table->bigInteger('line_total')->default(0)->after('unit_price_minor');
            $table->json('pricing_breakdown')->nullable()->after('line_total');
            $table->string('artwork_status', 32)->default('client_provided')->after('pricing_breakdown');
            $table->unsignedBigInteger('artwork_file_id')->nullable()->after('artwork_status');

            $table->index('print_job_id');
        });

        // Backfill print_job_id and minor units from legacy columns
        $items = DB::table('print_job_items')->get();
        foreach ($items as $item) {
            DB::table('print_job_items')->where('id', $item->id)->update([
                'print_job_id' => $item->job_id,
                'unit_price_minor' => (int) round(((float) ($item->unit_price ?? 0)) * 100),
                'line_total' => (int) round(((float) ($item->total ?? 0)) * 100),
            ]);
        }

        // Convert unit_price to integer minor units
        Schema::table('print_job_items', function (Blueprint $table) {
            $table->dropColumn('unit_price');
        });
        Schema::table('print_job_items', function (Blueprint $table) {
            $table->bigInteger('unit_price')->default(0)->after('specs');
        });
        DB::table('print_job_items')->update([
            'unit_price' => DB::raw('unit_price_minor'),
        ]);
        Schema::table('print_job_items', function (Blueprint $table) {
            $table->dropColumn('unit_price_minor');
        });
    }

    public function down(): void
    {
        Schema::table('print_job_items', function (Blueprint $table) {
            $table->dropIndex(['print_job_id']);
            $table->dropColumn([
                'print_job_id',
                'item_type',
                'specs',
                'line_total',
                'pricing_breakdown',
                'artwork_status',
                'artwork_file_id',
            ]);
        });
    }
};
