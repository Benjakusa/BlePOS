<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mpesa_credentials', function (Blueprint $table): void {
            $table->string('transaction_type', 32)->default('CustomerPayBillOnline')->after('shortcode');
        });
    }

    public function down(): void
    {
        Schema::table('mpesa_credentials', function (Blueprint $table): void {
            $table->dropColumn('transaction_type');
        });
    }
};
