<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_sms_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('account_sid', 34)->nullable();
            $table->string('api_key_sid', 34)->nullable();
            $table->text('api_key_secret')->nullable();
            $table->text('auth_token')->nullable();
            $table->string('messaging_service_sid', 34)->nullable();
            $table->string('sender_number', 32)->nullable();
            $table->string('connection_status', 24)->default('not_configured');
            $table->timestamp('verified_at')->nullable();
            $table->unsignedInteger('max_campaign_recipients')->default(5000);
            $table->unsignedInteger('daily_segment_limit')->default(10000);
            $table->timestamps();
        });

        Schema::create('tenant_sms_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('account_sid', 34)->nullable()->unique();
            $table->text('auth_token')->nullable();
            $table->string('api_key_sid', 34)->nullable();
            $table->text('api_key_secret')->nullable();
            $table->string('messaging_service_sid', 34)->nullable();
            $table->string('sender_number', 32)->nullable();
            $table->unsignedInteger('daily_segment_limit')->default(1000);
            $table->string('status', 24)->default('pending');
            $table->string('last_error_code', 80)->nullable();
            $table->timestamp('provisioned_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });

        Schema::create('tenant_sms_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->string('status', 24)->default('pending');
            $table->text('business_use');
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('sms_automations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 40);
            $table->boolean('is_active')->default(false);
            $table->unsignedSmallInteger('days_before')->default(3);
            $table->text('message_template');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'event_key']);
        });

        Schema::create('sms_contacts', function (Blueprint $table): void {
            $table->id();
            $table->string('account_type', 16)->default('tenant');
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('phone_e164', 20);
            $table->string('group_name', 100)->nullable();
            $table->json('attributes')->nullable();
            $table->string('consent_status', 24)->default('pending');
            $table->string('consent_purpose', 24)->nullable();
            $table->string('consent_source', 160)->nullable();
            $table->string('consent_reference', 255)->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'consent_status']);
            $table->index(['account_type', 'phone_e164']);
            $table->unique(['tenant_id', 'phone_e164']);
        });

        Schema::create('sms_wallets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('available_segments')->default(0);
            $table->unsignedBigInteger('reserved_segments')->default(0);
            $table->unsignedBigInteger('consumed_segments')->default(0);
            $table->timestamps();
        });

        Schema::create('sms_wallet_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sms_wallet_id')->constrained('sms_wallets')->cascadeOnDelete();
            $table->string('type', 20);
            $table->unsignedBigInteger('segments');
            $table->string('reference', 100)->nullable()->unique();
            $table->string('reason', 255)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::create('sms_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 16);
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('name', 160);
            $table->string('purpose', 24)->default('transactional');
            $table->text('body');
            $table->string('status', 24)->default('draft');
            $table->string('idempotency_key', 64)->unique();
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('estimated_segments')->default(0);
            $table->unsignedInteger('charged_segments')->default(0);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'created_at']);
            $table->index(['scope', 'status', 'created_at']);
        });

        Schema::create('sms_campaign_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campaign_id')->constrained('sms_campaigns')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('sms_contacts')->nullOnDelete();
            $table->string('phone_e164', 20);
            $table->string('recipient_name', 160)->nullable();
            $table->text('body');
            $table->unsignedSmallInteger('segments')->default(1);
            $table->string('status', 24)->default('queued');
            $table->string('twilio_message_sid', 34)->nullable()->unique();
            $table->string('twilio_status', 24)->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'phone_e164']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('sms_delivery_events', function (Blueprint $table): void {
            $table->id();
            $table->string('account_sid', 34);
            $table->string('message_sid', 34);
            $table->string('message_status', 24);
            $table->string('error_code', 80)->nullable();
            $table->timestamp('received_at');
            $table->timestamps();
            $table->unique(['account_sid', 'message_sid', 'message_status'], 'sms_delivery_callback_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_delivery_events');
        Schema::dropIfExists('sms_campaign_recipients');
        Schema::dropIfExists('sms_campaigns');
        Schema::dropIfExists('sms_wallet_transactions');
        Schema::dropIfExists('sms_wallets');
        Schema::dropIfExists('sms_contacts');
        Schema::dropIfExists('tenant_sms_requests');
        Schema::dropIfExists('sms_automations');
        Schema::dropIfExists('tenant_sms_accounts');
        Schema::dropIfExists('platform_sms_settings');
    }
};
