<?php

namespace Tests\Feature;

use App\Models\PlatformBackupRun;
use App\Models\PlatformHealthProbe;
use App\Models\PlatformRestoreRequest;
use App\Models\PlatformRole;
use App\Models\PlatformSession;
use App\Models\PlatformUser;
use App\Models\Tenant;
use App\Services\InfrastructureService;
use Database\Seeders\PlatformRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformInfrastructureAndBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlatformRoleSeeder::class);
    }

    public function test_latest_probe_summary_uses_one_query_and_marks_stale_results_degraded(): void
    {
        foreach (['database', 'cache', 'storage', 'queues', 'scheduler', 'backup_recovery'] as $subsystem) {
            PlatformHealthProbe::query()->create([
                'subsystem' => $subsystem,
                'status' => 'healthy',
                'latency_ms' => 3.5,
                'details' => ['probe' => 'ok'],
                'probed_at' => now(),
            ]);
        }

        $probeQueries = [];
        DB::listen(function ($query) use (&$probeQueries): void {
            if (str_contains(strtolower($query->sql), 'platform_health_probes')) {
                $probeQueries[] = $query->sql;
            }
        });

        $inDateSummary = app(InfrastructureService::class)->latestProbeSummary();
        $this->assertSame('healthy', $inDateSummary['overall']);
        $this->assertCount(1, $probeQueries);

        PlatformHealthProbe::query()->update(['probed_at' => now()->subMinutes(5)]);
        $staleSummary = app(InfrastructureService::class)->latestProbeSummary();
        $this->assertSame('degraded', $staleSummary['overall']);
        $this->assertSame('degraded', $staleSummary['probes']['database']['status']);
    }

    /**
     * Helper to create a platform user with a specific role and session.
     *
     * @return array{0: PlatformUser, 1: string}
     */
    private function createPlatformAdmin(string $roleSlug = 'platform-operations-administrator'): array
    {
        $user = PlatformUser::factory()->create(['mfa_confirmed_at' => now()]);
        $role = PlatformRole::query()->where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);

        $sessionId = Str::random(40);
        PlatformSession::create([
            'platform_user_id' => $user->id,
            'session_hash' => hash('sha256', $sessionId),
            'session_identifier' => $sessionId,
            'logged_in_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addHours(8),
        ]);

        return [$user, $sessionId];
    }

    private function platformRequest(PlatformUser $user, string $sessionId)
    {
        return $this->actingAs($user, 'platform')
            ->withSession([
                'platform_mfa_verified_at' => now()->timestamp,
                'platform_step_up_at' => now()->timestamp,
            ])
            ->withCookie(config('session.platform.cookie'), $sessionId);
    }

    public function test_operations_admin_can_view_infrastructure_dashboard_and_probes(): void
    {
        [$user, $sessionId] = $this->createPlatformAdmin();

        $response = $this->platformRequest($user, $sessionId)
            ->get(route('platform.infrastructure.index'));

        $response->assertOk();
        $response->assertSee('Infrastructure');
        $response->assertSee('database');
        $response->assertSee('cache');
        $response->assertSee('storage');
        $response->assertSee('queues');
        $this->assertDatabaseCount('platform_health_probes', 0);
    }

    public function test_operations_admin_can_refresh_probes_and_audit_is_recorded(): void
    {
        [$user, $sessionId] = $this->createPlatformAdmin();

        $response = $this->platformRequest($user, $sessionId)
            ->post(route('platform.infrastructure.probes'));

        $response->assertRedirectToRoute('platform.infrastructure.index');

        $this->assertDatabaseHas('platform_health_probes', [
            'subsystem' => 'database',
            'status' => 'healthy',
        ]);

        $this->assertDatabaseHas('platform_audit_log', [
            'action' => 'infrastructure.probes.run',
            'actor_id' => $user->id,
        ]);
    }

    public function test_operations_admin_can_view_queues_and_retry_failed_job(): void
    {
        [$user, $sessionId] = $this->createPlatformAdmin();

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SampleJob']),
            'exception' => 'Connection timeout to email server',
            'failed_at' => now(),
        ]);

        $viewResponse = $this->platformRequest($user, $sessionId)
            ->get(route('platform.infrastructure.queues'));

        $viewResponse->assertOk();
        $viewResponse->assertSee('Queues');
        $viewResponse->assertSee('Connection timeout to email server');

        $jobId = DB::table('failed_jobs')->value('id');

        $retryResponse = $this->platformRequest($user, $sessionId)
            ->post(route('platform.infrastructure.queues.retry', $jobId));

        $retryResponse->assertRedirectToRoute('platform.infrastructure.queues');

        $this->assertDatabaseHas('platform_audit_log', [
            'action' => 'infrastructure.queues.retry',
            'actor_id' => $user->id,
        ]);
    }

    public function test_operations_admin_can_view_migrations_status(): void
    {
        [$user, $sessionId] = $this->createPlatformAdmin();

        $response = $this->platformRequest($user, $sessionId)
            ->get(route('platform.infrastructure.migrations'));

        $response->assertOk();
        $response->assertSee('Database Migrations');
        $response->assertSee('MIGRATED');
    }

    public function test_unsupported_tenant_backup_is_rejected_without_fabricating_a_run(): void
    {
        [$user, $sessionId] = $this->createPlatformAdmin();
        $tenant = Tenant::factory()->create(['status' => 'active']);

        $response = $this->platformRequest($user, $sessionId)
            ->post(route('platform.infrastructure.backups.trigger'), [
                'backup_type' => 'tenant_database',
                'tenant_id' => $tenant->id,
            ]);

        $response->assertSessionHasErrors('backup_type');
        $this->assertDatabaseCount('platform_backup_runs', 0);
        $this->assertDatabaseMissing('platform_audit_log', [
            'action' => 'infrastructure.backup.trigger',
            'actor_id' => $user->id,
        ]);
    }

    public function test_backup_retention_removes_expired_artifacts_but_preserves_audit_metadata(): void
    {
        Storage::fake('retention-backups');
        Storage::disk('retention-backups')->put('backups/old.enc', 'old-artifact');
        Storage::disk('retention-backups')->put('backups/recent.enc', 'recent-artifact');

        $expired = PlatformBackupRun::query()->create([
            'backup_type' => 'database',
            'status' => 'verified',
            'filename' => 'backups/old.enc',
            'destination' => 'retention-backups',
            'size_bytes' => 12,
            'checksum' => hash('sha256', 'old-artifact'),
            'is_encrypted' => true,
            'verified_at' => now()->subDays(31),
            'started_at' => now()->subDays(31),
            'completed_at' => now()->subDays(31),
        ]);
        $recent = PlatformBackupRun::query()->create([
            'backup_type' => 'database',
            'status' => 'verified',
            'filename' => 'backups/recent.enc',
            'destination' => 'retention-backups',
            'size_bytes' => 15,
            'checksum' => hash('sha256', 'recent-artifact'),
            'is_encrypted' => true,
            'verified_at' => now(),
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $result = app(InfrastructureService::class)->pruneExpiredBackups(30);

        $this->assertSame(['expired' => 1, 'failed' => 0, 'retention_days' => 30], $result);
        Storage::disk('retention-backups')->assertMissing('backups/old.enc');
        Storage::disk('retention-backups')->assertExists('backups/recent.enc');
        $this->assertDatabaseHas('platform_backup_runs', [
            'id' => $expired->id,
            'status' => 'expired',
            'checksum' => hash('sha256', 'old-artifact'),
        ]);
        $this->assertDatabaseHas('platform_backup_runs', [
            'id' => $recent->id,
            'status' => 'verified',
        ]);
    }

    public function test_two_person_rule_enforced_on_tenant_restore(): void
    {
        [$requester, $reqSession] = $this->createPlatformAdmin();
        [$approver, $appSession] = $this->createPlatformAdmin('super-administrator');
        $tenant = Tenant::factory()->create(['status' => 'active']);

        $backup = PlatformBackupRun::query()->create([
            'backup_type' => 'tenant_database',
            'tenant_id' => $tenant->id,
            'status' => 'verified',
            'destination' => 'local',
            'filename' => 'tenant_backup_snapshot.enc.sql',
            'size_bytes' => 2048000,
            'checksum' => hash('sha256', 'tenant_backup_snapshot'),
            'is_encrypted' => true,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
        ]);

        // Step 1: Requester submits restore request
        $createResponse = $this->platformRequest($requester, $reqSession)
            ->post(route('platform.infrastructure.restores.store'), [
                'tenant_id' => $tenant->id,
                'platform_backup_run_id' => $backup->id,
                'reason' => 'Recovery test after simulated schema alteration.',
            ]);

        $createResponse->assertRedirectToRoute('platform.infrastructure.restores');

        $restore = PlatformRestoreRequest::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('requested', $restore->status);
        $this->assertSame($requester->id, $restore->requested_by);

        // Step 2: Requester attempts to approve own restore request -> VIOLATES Two-Person Rule!
        $selfApprovalResponse = $this->platformRequest($requester, $reqSession)
            ->post(route('platform.infrastructure.restores.approve', $restore));

        $selfApprovalResponse->assertRedirect();
        $selfApprovalResponse->assertSessionHasErrors('approver');

        $restore->refresh();
        $this->assertSame('requested', $restore->status);
        $this->assertNull($restore->approved_by);

        // Step 3: A second administrator cannot mark a missing artifact as restored.
        $validApprovalResponse = $this->platformRequest($approver, $appSession)
            ->post(route('platform.infrastructure.restores.approve', $restore), [
                'verification_notes' => 'Tested in isolated sandbox. Verified all shop registers match.',
            ]);

        $validApprovalResponse->assertRedirect();
        $validApprovalResponse->assertSessionHasErrors('backup');

        $restore->refresh();
        $this->assertSame('requested', $restore->status);
        $this->assertNull($restore->approved_by);
        $this->assertNull($restore->executed_at);
    }

    public function test_unprivileged_role_cannot_access_infrastructure(): void
    {
        [$user, $sessionId] = $this->createPlatformAdmin('support-agent'); // does NOT have platform.infrastructure.view

        $response = $this->platformRequest($user, $sessionId)
            ->get(route('platform.infrastructure.index'));

        $response->assertForbidden();
    }
}
