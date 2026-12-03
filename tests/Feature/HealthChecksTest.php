<?php

namespace Tests\Feature;

use App\Http\Controllers\HealthController;
use App\Models\Tenant;
use App\Services\InfrastructureService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class HealthChecksTest extends TestCase
{
    use RefreshDatabase;

    public function test_liveness_is_available_without_starting_a_session_or_probing_dependencies(): void
    {
        $this->getJson(route('health.live'))
            ->assertOk()
            ->assertExactJson(['status' => 'healthy']);
    }

    public function test_readiness_checks_database_cache_and_storage_and_cleans_up_its_file(): void
    {
        config([
            'cache.default' => 'array',
            'filesystems.default' => 'local',
            'health.queue_required' => false,
        ]);
        $disk = Storage::fake('local');

        $this->getJson(route('health.ready'))
            ->assertOk()
            ->assertExactJson([
                'status' => 'healthy',
                'checks' => [
                    'database' => 'healthy',
                    'cache' => 'healthy',
                    'storage' => 'healthy',
                ],
            ]);

        $this->assertSame([], $disk->allFiles('.health-checks'));
    }

    public function test_readiness_returns_503_without_leaking_database_errors(): void
    {
        $infrastructure = \Mockery::mock(InfrastructureService::class);
        $infrastructure->shouldReceive('readinessChecks')->once()->andReturn([
            'status' => 'unhealthy',
            'checks' => [
                'database' => ['status' => 'unhealthy', 'details' => ['error' => 'database_query_failed']],
                'cache' => ['status' => 'healthy'],
                'storage' => ['status' => 'healthy'],
            ],
        ]);
        $response = app(HealthController::class)->ready($infrastructure);
        $payload = $response->getData(true);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('unhealthy', $payload['status']);
        $this->assertSame('unhealthy', $payload['checks']['database']);
        $this->assertStringNotContainsString('database_query_failed', json_encode($payload));

    }

    public function test_cache_and_storage_failures_are_detected(): void
    {
        Cache::shouldReceive('put')->once()->andThrow(new RuntimeException('private cache endpoint'));
        Cache::shouldReceive('forget')->once()->andReturn(true);
        $this->assertSame('unhealthy', app(InfrastructureService::class)->probeCache()['status']);

        Storage::shouldReceive('disk')->once()->andThrow(new RuntimeException('private storage endpoint'));
        $this->assertSame('unhealthy', app(InfrastructureService::class)->probeStorage()['status']);
    }

    public function test_queue_probe_reports_worker_heartbeat_separately_from_queue_connectivity(): void
    {
        config(['queue.default' => 'database']);
        Cache::put('health.scheduler.last_ran_at', now()->timestamp, now()->addMinutes(5));
        Cache::forget('health.queue.last_processed_at');

        $inactive = app(InfrastructureService::class)->probeQueues();

        $this->assertSame('degraded', $inactive['status']);
        $this->assertSame('stale', $inactive['details']['worker_status']);

        Cache::put('health.queue.last_processed_at', now()->timestamp, now()->addMinutes(5));
        $active = app(InfrastructureService::class)->probeQueues();

        $this->assertSame('healthy', $active['status']);
        $this->assertSame('active', $active['details']['worker_status']);
    }

    public function test_scheduler_heartbeat_detects_recent_and_missed_runs(): void
    {
        Cache::put('health.scheduler.last_ran_at', now()->timestamp, now()->addMinutes(5));
        $this->assertSame('healthy', app(InfrastructureService::class)->probeScheduler()['status']);

        Cache::put('health.scheduler.last_ran_at', now()->subMinutes(5)->timestamp, now()->addMinutes(5));
        $this->assertSame('unhealthy', app(InfrastructureService::class)->probeScheduler()['status']);
    }

    public function test_mpesa_probe_reports_unavailable_endpoint_as_degraded(): void
    {
        config([
            'health.mpesa_probe_enabled' => true,
            'services.mpesa.sandbox_mode' => true,
            'services.mpesa.sandbox_base_url' => 'https://sandbox.safaricom.co.ke',
        ]);
        Http::fake(fn () => Http::response([], 503));

        $this->assertSame('degraded', app(InfrastructureService::class)->probeMpesaEndpoint()['status']);
    }

    public function test_mpesa_probe_reports_reachable_endpoint_as_healthy(): void
    {
        config([
            'health.mpesa_probe_enabled' => true,
            'services.mpesa.sandbox_mode' => true,
            'services.mpesa.sandbox_base_url' => 'https://sandbox.safaricom.co.ke',
        ]);
        Http::fake(fn () => Http::response([], 200));

        $this->assertSame('healthy', app(InfrastructureService::class)->probeMpesaEndpoint()['status']);
    }

    public function test_readiness_probes_do_not_change_the_active_tenant_context(): void
    {
        config([
            'cache.default' => 'array',
            'filesystems.default' => 'local',
            'health.queue_required' => false,
        ]);
        Storage::fake('local');
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);

        app(InfrastructureService::class)->readinessChecks();

        $this->assertSame($tenant, TenantContext::getTenant());
        TenantContext::clear();
    }
}
