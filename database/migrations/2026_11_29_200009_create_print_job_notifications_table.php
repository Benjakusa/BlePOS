<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_job_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('print_job_id')->constrained('print_jobs')->cascadeOnDelete();
            $table->string('channel', 24); // sms, whatsapp, email, call
            $table->string('template', 48); // ready_for_pickup, collected, overdue, quoted, approved, cancelled
            $table->string('to');
            $table->string('status', 24)->default('queued'); // queued, sent, failed
            $table->string('provider_message_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['print_job_id', 'template', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_job_notifications');
    }
};
