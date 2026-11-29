<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table): void {
            $table->string('operation_type', 40)->nullable()->after('sale_id');
            $table->string('operation_fingerprint', 64)->nullable()->after('operation_type');
            $table->timestamp('operation_completed_at')->nullable()->after('confirmed_at');
            $table->index(['tenant_id', 'shop_id', 'operation_type', 'status'], 'mpesa_operation_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table): void {
            $table->dropIndex('mpesa_operation_status_idx');
            $table->dropColumn(['operation_type', 'operation_fingerprint', 'operation_completed_at']);
        });
    }
};
