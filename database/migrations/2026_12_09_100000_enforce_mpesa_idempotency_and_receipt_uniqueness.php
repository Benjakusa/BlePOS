<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $seenReceipts = [];
        foreach (DB::table('mpesa_transactions')->whereNotNull('provider_receipt')->get(['id', 'provider_receipt']) as $transaction) {
            $receiptHash = hash('sha256', strtoupper(trim((string) $transaction->provider_receipt)));
            if (isset($seenReceipts[$receiptHash])) {
                throw new RuntimeException('Duplicate M-Pesa receipt values exist across transactions; reconcile them before applying global receipt uniqueness.');
            }
            $seenReceipts[$receiptHash] = true;
        }

        Schema::table('mpesa_transactions', function (Blueprint $table): void {
            $table->char('idempotency_key_hash', 64)->nullable();
            $table->char('request_fingerprint', 64)->nullable();
            $table->char('receipt_hash', 64)->nullable();
            $table->unique('idempotency_key_hash', 'mpesa_tx_idempotency_hash_unique');
            $table->unique('receipt_hash', 'mpesa_tx_receipt_hash_unique');
            $table->unique('platform_payment_id', 'mpesa_tx_platform_payment_unique');
        });

        foreach (DB::table('mpesa_transactions')->whereNotNull('provider_receipt')->get(['id', 'provider_receipt']) as $transaction) {
            DB::table('mpesa_transactions')->where('id', $transaction->id)->update([
                'receipt_hash' => hash('sha256', strtoupper(trim((string) $transaction->provider_receipt))),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('mpesa_transactions', function (Blueprint $table): void {
            $table->dropUnique('mpesa_tx_platform_payment_unique');
            $table->dropUnique('mpesa_tx_receipt_hash_unique');
            $table->dropUnique('mpesa_tx_idempotency_hash_unique');
            $table->dropColumn(['idempotency_key_hash', 'request_fingerprint', 'receipt_hash']);
        });
    }
};
