<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unmatched_mpesa_callbacks', function (Blueprint $table): void {
            $table->longText('payload_ciphertext')->nullable();
            $table->string('processing_status', 16)->default('pending')->index();
            $table->unsignedInteger('processing_attempts')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->text('last_processing_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('unmatched_mpesa_callbacks', function (Blueprint $table): void {
            $table->dropIndex(['processing_status']);
            $table->dropColumn([
                'payload_ciphertext',
                'processing_status',
                'processing_attempts',
                'processed_at',
                'last_processing_error',
            ]);
        });
    }
};
