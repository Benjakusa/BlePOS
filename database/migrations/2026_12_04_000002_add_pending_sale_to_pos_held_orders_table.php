<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_held_orders', function (Blueprint $table): void {
            $table->foreignId('pending_sale_id')->nullable()->after('completed_sale_id')->constrained('sales')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pos_held_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pending_sale_id');
        });
    }
};
