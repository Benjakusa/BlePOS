<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropForeign(['shop_id']);
            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('shop_id')->nullable()->change();
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('shop_id')->references('id')->on('shops')->nullOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreignId('platform_invoice_id')->nullable()->constrained('platform_invoices')->nullOnDelete();
            $table->foreignId('platform_payment_id')->nullable()->unique()->constrained('platform_payments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        $hasTenantWideExpenses = DB::table('expenses')
            ->whereNull('shop_id')
            ->orWhereNull('user_id')
            ->exists();

        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropForeign(['platform_invoice_id']);
            $table->dropForeign(['platform_payment_id']);
            $table->dropUnique(['platform_payment_id']);
            $table->dropColumn(['platform_invoice_id', 'platform_payment_id']);
        });

        if (! $hasTenantWideExpenses) {
            Schema::table('expenses', function (Blueprint $table): void {
                $table->dropForeign(['shop_id']);
                $table->dropForeign(['user_id']);
                $table->unsignedBigInteger('shop_id')->nullable(false)->change();
                $table->unsignedBigInteger('user_id')->nullable(false)->change();
                $table->foreign('shop_id')->references('id')->on('shops')->cascadeOnDelete();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }
};
