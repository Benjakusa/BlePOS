<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            if (! Schema::hasColumn('tenants', 'etims_enabled')) {
                $table->boolean('etims_enabled')->default(false);
            }
            if (! Schema::hasColumn('tenants', 'etims_mode')) {
                $table->string('etims_mode', 16)->default('sandbox');
            }
            if (! Schema::hasColumn('tenants', 'etims_branch_id')) {
                $table->string('etims_branch_id', 10)->default('00');
            }
            if (! Schema::hasColumn('tenants', 'etims_digitax_business_id')) {
                $table->string('etims_digitax_business_id', 50)->nullable();
            }
            if (! Schema::hasColumn('tenants', 'etims_api_key')) {
                $table->text('etims_api_key')->nullable();
            }
            if (! Schema::hasColumn('tenants', 'etims_callback_token')) {
                $table->text('etims_callback_token')->nullable();
            }
            if (! Schema::hasColumn('tenants', 'etims_callback_token_hash')) {
                $table->string('etims_callback_token_hash', 64)->nullable()->unique();
            }
            if (! Schema::hasColumn('tenants', 'etims_onboarding_status')) {
                $table->string('etims_onboarding_status', 20)->default('not_started');
            }
            if (! Schema::hasColumn('tenants', 'etims_activated_at')) {
                $table->timestamp('etims_activated_at')->nullable();
            }
        });

        Schema::table('sales', function (Blueprint $table): void {
            if (! Schema::hasColumn('sales', 'digitax_sale_id')) {
                $table->string('digitax_sale_id', 100)->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_status')) {
                $table->string('etims_status', 24)->nullable()->index();
            }
            if (! Schema::hasColumn('sales', 'etims_sync_status')) {
                $table->string('etims_sync_status', 24)->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_receipt_number')) {
                $table->string('etims_receipt_number', 50)->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_invoice_number')) {
                $table->string('etims_invoice_number', 50)->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_serial_number')) {
                $table->string('etims_serial_number', 100)->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_receipt_signature')) {
                $table->string('etims_receipt_signature', 160)->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_internal_data')) {
                $table->text('etims_internal_data')->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_sale_detail_url')) {
                $table->text('etims_sale_detail_url')->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_url')) {
                $table->text('etims_url')->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_offline_url')) {
                $table->text('etims_offline_url')->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_tax_summary')) {
                $table->json('etims_tax_summary')->nullable();
            }
            if (! Schema::hasColumn('sales', 'etims_error')) {
                $table->text('etims_error')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('sales', 'etims_status')) {
            Schema::table('sales', fn (Blueprint $table) => $table->dropIndex(['etims_status']));
        }
        if (Schema::hasColumn('tenants', 'etims_callback_token_hash')) {
            Schema::table('tenants', fn (Blueprint $table) => $table->dropUnique(['etims_callback_token_hash']));
        }
        Schema::table('sales', function (Blueprint $table): void {
            foreach ([
                'digitax_sale_id', 'etims_status', 'etims_sync_status', 'etims_receipt_number',
                'etims_invoice_number', 'etims_serial_number', 'etims_receipt_signature',
                'etims_internal_data', 'etims_sale_detail_url', 'etims_url', 'etims_offline_url',
                'etims_tax_summary', 'etims_error',
            ] as $column) {
                if (Schema::hasColumn('sales', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('tenants', function (Blueprint $table): void {
            foreach ([
                'etims_enabled', 'etims_mode', 'etims_branch_id', 'etims_digitax_business_id',
                'etims_api_key', 'etims_callback_token', 'etims_callback_token_hash', 'etims_onboarding_status', 'etims_activated_at',
            ] as $column) {
                if (Schema::hasColumn('tenants', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
