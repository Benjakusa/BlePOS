<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table): void {
            $table->string('status', 32)->default('pending')->change();
            $table->text('result_description')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamp('manual_review_at')->nullable();
            $table->timestamp('provider_transaction_at')->nullable();
        });
    }

    public function down(): void
    {
        // This rollback is only safe before any STK Query has persisted the 25-character
        // succeeded_pending_receipt status. After that state exists, treat this migration
        // as irreversible rather than truncate or corrupt transaction-state data.
        if (DB::table('mpesa_transactions')->where('status', 'succeeded_pending_receipt')->exists()) {
            throw new \RuntimeException('Cannot roll back M-Pesa reconciliation after succeeded_pending_receipt has been recorded.');
        }

        Schema::table('mpesa_transactions', function (Blueprint $table): void {
            $table->dropColumn([
                'result_description',
                'reconciled_at',
                'manual_review_at',
                'provider_transaction_at',
            ]);
            $table->string('status', 24)->default('pending')->change();
        });
    }
};
