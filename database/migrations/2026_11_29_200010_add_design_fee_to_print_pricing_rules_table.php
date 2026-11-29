<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('print_pricing_rules', function (Blueprint $table) {
            $table->bigInteger('design_fee')->default(0)->after('min_charge');
        });
    }

    public function down(): void
    {
        Schema::table('print_pricing_rules', function (Blueprint $table) {
            $table->dropColumn('design_fee');
        });
    }
};
