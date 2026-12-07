<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('shop_id')->nullable()->index();
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->string('event_name', 180);
            $table->string('outcome', 20)->index();
            $table->string('route_name', 180)->nullable();
            $table->string('method', 10);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('subject_type', 180)->nullable();
            $table->string('subject_id', 100)->nullable();
            $table->uuid('correlation_id')->index();
            $table->json('details')->nullable();
            $table->timestamp('occurred_at')->index();
            $table->index(['tenant_id', 'occurred_at']);
        });

        Schema::create('tenant_audit_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('shop_id')->nullable()->index();
            $table->string('issue_key', 64);
            $table->string('rule_key', 100);
            $table->string('module', 40)->default('inventory');
            $table->string('severity', 20)->default('high')->index();
            $table->string('status', 24)->default('open')->index();
            $table->string('title', 180);
            $table->text('summary');
            $table->json('evidence');
            $table->string('subject_type', 180)->nullable();
            $table->string('subject_id', 100)->nullable();
            $table->foreignId('detected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution_note')->nullable();
            $table->timestamp('first_detected_at');
            $table->timestamp('last_detected_at');
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'issue_key']);
            $table->index(['tenant_id', 'status', 'severity']);
        });

        Schema::create('tenant_audit_issue_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained('tenant_audit_issues')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_name', 60);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->text('note')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'issue_id', 'id']);
        });

        $this->createAppendOnlyTriggers();
    }

    public function down(): void
    {
        $this->dropAppendOnlyTriggers();
        Schema::dropIfExists('tenant_audit_issue_events');
        Schema::dropIfExists('tenant_audit_issues');
        Schema::dropIfExists('tenant_audit_events');
    }

    private function createAppendOnlyTriggers(): void
    {
        foreach (['tenant_audit_events', 'tenant_audit_issue_events'] as $table) {
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'tenant audit history is append-only'); END");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'tenant audit history is append-only'); END");
            } elseif (DB::getDriverName() === 'mysql') {
                DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tenant audit history is append-only'");
                DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tenant audit history is append-only'");
            } elseif (DB::getDriverName() === 'pgsql') {
                $function = "reject_{$table}_mutation";
                DB::unprepared("CREATE OR REPLACE FUNCTION {$function}() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION 'tenant audit history is append-only'; END; $$ LANGUAGE plpgsql");
                DB::unprepared("CREATE TRIGGER {$table}_no_mutation BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$function}()");
            }
        }
    }

    private function dropAppendOnlyTriggers(): void
    {
        foreach (['tenant_audit_events', 'tenant_audit_issue_events'] as $table) {
            if (in_array(DB::getDriverName(), ['sqlite', 'mysql'], true)) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_update");
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_delete");
            } elseif (DB::getDriverName() === 'pgsql') {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_mutation ON {$table}");
                DB::unprepared("DROP FUNCTION IF EXISTS reject_{$table}_mutation()");
            }
        }
    }
};
