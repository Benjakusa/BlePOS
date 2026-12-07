<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return '254'.substr($digits, 1);
        }
        if (str_starts_with($digits, '7') && strlen($digits) === 9) {
            return '254'.$digits;
        }
        if (str_starts_with($digits, '1') && strlen($digits) === 9) {
            return '254'.$digits;
        }

        return $digits !== '' ? $digits : '254700000000';
    }

    public function up(): void
    {
        Schema::table('print_jobs', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->after('id');
            $table->string('job_number', 30)->nullable()->after('shop_id');
            $table->foreignId('client_id')->nullable()->after('job_number')->constrained('clients')->nullOnDelete();
            $table->boolean('rush')->default(false)->after('status');

            $table->bigInteger('quoted_total')->default(0)->after('rush');
            $table->bigInteger('deposit_required')->default(0)->after('quoted_total');
            $table->bigInteger('deposit_paid')->default(0)->after('deposit_required');
            $table->bigInteger('final_paid')->default(0)->after('deposit_paid');
            $table->bigInteger('balance_due_minor')->default(0)->after('final_paid');
            $table->bigInteger('material_cost')->default(0)->after('balance_due_minor');
            $table->bigInteger('labour_cost')->default(0)->after('material_cost');

            $table->timestamp('deadline_at')->nullable()->after('labour_cost');
            $table->timestamp('quoted_at')->nullable()->after('deadline_at');
            $table->timestamp('approved_at')->nullable()->after('quoted_at');
            $table->timestamp('production_started_at')->nullable()->after('approved_at');
            $table->timestamp('ready_at')->nullable()->after('production_started_at');
            $table->timestamp('collected_at')->nullable()->after('ready_at');
            $table->timestamp('completed_at')->nullable()->after('collected_at');
            $table->timestamp('cancelled_at')->nullable()->after('completed_at');
            $table->text('cancel_reason')->nullable()->after('cancelled_at');

            $table->string('fiscal_invoice_number', 64)->nullable()->after('cancel_reason');
            $table->string('fiscal_verification_code', 128)->nullable()->after('fiscal_invoice_number');
            $table->string('fiscal_qr_url', 512)->nullable()->after('fiscal_verification_code');
            $table->string('fiscal_status', 24)->default('not_required')->after('fiscal_qr_url');

            $table->foreignId('created_by')->nullable()->after('notes')->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();

            $table->string('customer_name')->nullable()->change();
            $table->string('customer_phone')->nullable()->change();
        });

        // Expand status column from legacy enum to varchar(32) for full 11-state lifecycle
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE print_jobs DROP CONSTRAINT IF EXISTS print_jobs_status_check');
        }

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->string('status', 32)->default('draft')->change();
        });

        // Backfill existing rows before dropping/replacing legacy decimal balance_due
        $rows = DB::table('print_jobs')->orderBy('id')->get();
        $seqCounters = [];

        foreach ($rows as $row) {
            $tenantId = (int) $row->tenant_id;
            $year = (int) date('Y', strtotime((string) ($row->created_at ?? 'now')));
            $seqCounters[$tenantId][$year] = ($seqCounters[$tenantId][$year] ?? 0) + 1;
            $seqNum = $seqCounters[$tenantId][$year];
            $jobNumber = sprintf('PJ-%04d-%06d', $year, $seqNum);

            $phone = $this->normalizePhone((string) ($row->customer_phone ?? ''));
            $client = DB::table('clients')
                ->where('tenant_id', $tenantId)
                ->where('phone', $phone)
                ->first();

            if (! $client) {
                $clientId = DB::table('clients')->insertGetId([
                    'tenant_id' => $tenantId,
                    'name' => $row->customer_name ?: 'Walk-in Client',
                    'phone' => $phone,
                    'created_at' => $row->created_at ?? now(),
                    'updated_at' => $row->updated_at ?? now(),
                ]);
            } else {
                $clientId = $client->id;
            }

            $mappedStatus = match ($row->status) {
                'quote' => 'quoted',
                'in_design' => 'in_production',
                'ready' => 'ready_for_pickup',
                'delivered' => 'collected',
                default => $row->status ?: 'draft',
            };

            $quotedMinor = (int) round(((float) ($row->total_amount ?? 0)) * 100);
            $depositMinor = (int) round(((float) ($row->deposit_amount ?? 0)) * 100);
            $balanceMinor = (int) round(((float) ($row->balance_due ?? 0)) * 100);

            DB::table('print_jobs')->where('id', $row->id)->update([
                'uuid' => $row->uuid ?: (string) Str::uuid(),
                'job_number' => $jobNumber,
                'client_id' => $clientId,
                'status' => $mappedStatus,
                'quoted_total' => $quotedMinor,
                'deposit_required' => $depositMinor,
                'deposit_paid' => $row->deposit_paid_at ? $depositMinor : 0,
                'balance_due_minor' => $balanceMinor,
                'collected_at' => $row->delivered_at,
            ]);
        }

        foreach ($seqCounters as $tenantId => $years) {
            foreach ($years as $year => $lastNum) {
                DB::table('print_job_sequences')->updateOrInsert(
                    ['tenant_id' => $tenantId, 'year' => $year],
                    ['last_number' => $lastNum, 'created_at' => now(), 'updated_at' => now()]
                );
            }
        }

        // Replace decimal balance_due with integer minor-unit balance_due
        Schema::table('print_jobs', function (Blueprint $table) {
            $table->dropColumn('balance_due');
        });
        Schema::table('print_jobs', function (Blueprint $table) {
            $table->bigInteger('balance_due')->default(0)->after('final_paid');
        });
        DB::table('print_jobs')->update([
            'balance_due' => DB::raw('balance_due_minor'),
        ]);
        Schema::table('print_jobs', function (Blueprint $table) {
            $table->dropColumn('balance_due_minor');
        });

        Schema::table('print_jobs', function (Blueprint $table) {
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'client_id']);
            $table->index(['tenant_id', 'deadline_at']);
            $table->unique(['tenant_id', 'job_number']);
        });
    }

    public function down(): void
    {
        Schema::table('print_jobs', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'job_number']);
            $table->dropIndex(['tenant_id', 'status']);
            $table->dropIndex(['tenant_id', 'client_id']);
            $table->dropIndex(['tenant_id', 'deadline_at']);

            $table->dropConstrainedForeignId('client_id');
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('updated_by');

            $table->dropColumn([
                'uuid', 'job_number', 'rush', 'quoted_total', 'deposit_required',
                'deposit_paid', 'final_paid', 'material_cost', 'labour_cost',
                'deadline_at', 'quoted_at', 'approved_at', 'production_started_at',
                'ready_at', 'collected_at', 'completed_at', 'cancelled_at', 'cancel_reason',
                'fiscal_invoice_number', 'fiscal_verification_code', 'fiscal_qr_url', 'fiscal_status',
            ]);
        });
    }
};
