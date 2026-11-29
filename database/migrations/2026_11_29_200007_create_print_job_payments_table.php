<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_job_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('print_job_id')->constrained('print_jobs')->cascadeOnDelete();
            $table->string('kind', 24); // deposit, final, refund, adjustment
            $table->string('method', 24); // cash, mpesa, card, bank
            $table->bigInteger('amount'); // integer minor units (>0 for deposit/final, <0 for refund)
            $table->foreignId('mpesa_transaction_id')->nullable()->unique()->constrained('mpesa_transactions')->nullOnDelete();
            $table->string('receipt_number', 64)->nullable();
            $table->string('status', 24)->default('pending'); // pending, paid, failed, refunded
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'print_job_id']);
        });

        // Backfill from legacy print_payments if any rows exist
        if (Schema::hasTable('print_payments')) {
            $legacy = DB::table('print_payments')->get();
            foreach ($legacy as $p) {
                DB::table('print_job_payments')->insert([
                    'tenant_id' => $p->tenant_id,
                    'print_job_id' => $p->job_id,
                    'kind' => $p->type === 'balance' ? 'final' : 'deposit',
                    'method' => $p->method,
                    'amount' => (int) round(((float) $p->amount) * 100),
                    'receipt_number' => $p->reference,
                    'status' => 'paid',
                    'paid_at' => $p->paid_at,
                    'created_at' => $p->created_at ?? now(),
                    'updated_at' => $p->updated_at ?? now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('print_job_payments');
    }
};
