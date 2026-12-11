<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cashier_shifts', function (Blueprint $table): void {
            $table->decimal('bank_sales', 12, 2)->default(0)->after('card_sales');
        });

        Schema::table('print_job_payments', function (Blueprint $table): void {
            $table->foreignId('cashier_shift_id')->nullable()->after('print_job_id')->constrained('cashier_shifts')->nullOnDelete();
            $table->string('customer_receipt_number', 80)->nullable()->unique()->after('receipt_number');
        });
    }

    public function down(): void
    {
        Schema::table('print_job_payments', function (Blueprint $table): void {
            $table->dropForeign(['cashier_shift_id']);
            $table->dropUnique(['customer_receipt_number']);
            $table->dropColumn(['cashier_shift_id', 'customer_receipt_number']);
        });

        Schema::table('cashier_shifts', function (Blueprint $table): void {
            $table->dropColumn('bank_sales');
        });
    }
};
