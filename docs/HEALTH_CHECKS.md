# BlePOS health checks and production monitoring

## Existing monitoring

BlePOS is a Laravel 13.17 application requiring PHP 8.3 or later. Laravel already exposed `/up` as a basic application liveness route. The platform Infrastructure console also had manual database, cache, local storage, queue, backup, and restore readiness probes stored in `platform_health_probes`. Before this work, the probes did not test storage read/write/delete, did not test whether queue workers or the scheduler were processing, returned exception messages in diagnostics, and ran only when a platform page was opened or refreshed.

The application uses a single configured Laravel database connection, configurable cache and filesystem disks, Laravel queues, and Laravel's scheduler. The repository includes GitHub Actions CI for SQLite, MySQL, and PostgreSQL plus a separate static/security workflow. It does not include a deployment provider, traffic-switching configuration, or rollback workflow.

## Endpoints

| Endpoint | Purpose | Healthy response |
| --- | --- | --- |
| `GET /up` | Laravel's built-in liveness route; confirms the application booted. | `200` |
| `GET /api/health/live` | Minimal, dependency-free liveness response for load balancers and orchestration. | `200 {"status":"healthy"}` |
| `GET /api/health/ready` | Performs real database, cache, and configured filesystem read/write/delete checks. Queue is included when `HEALTH_REQUIRE_QUEUE=true`. | `200` when required checks pass; `503` otherwise. |

The custom endpoints are outside tenant and platform route groups and do not start a session. Readiness returns only dependency names and health statuses. It does not return tenant identity, connection strings, paths, credentials, exception text, or business records.

## Background monitoring

The Laravel scheduler runs `health:heartbeat` and `health:check` each minute.

- `health:heartbeat` records scheduler execution in the configured cache. For asynchronous queues it dispatches a small queued job, which records when a worker actually processed it. A successful queue connection alone is not counted as a live worker.
- `health:check` probes database, cache, storage, queue depth and failed jobs, worker heartbeat, scheduler heartbeat, backup/restore freshness, and M-Pesa endpoint reachability. It records each result in `platform_health_probes` and emits a rate-limited log alert for degraded or unhealthy checks.
- When `LOG_SLACK_WEBHOOK_URL` is configured, the default `HEALTH_ALERT_CHANNEL=slack` sends alerts through Laravel's existing Slack logging channel. If Slack is not configured, alerts fall back to the application log.
- The M-Pesa check makes a bounded, non-authenticated GET to the configured sandbox or production base URL. It verifies endpoint reachability only; it does not create a payment, request a token, or validate tenant credentials. External integration failures are diagnostic and do not fail POS readiness.

Run the scheduler continuously with `php artisan schedule:work`, or configure the host cron to call `php artisan schedule:run` every minute. For an asynchronous queue connection, run and supervise `php artisan queue:work`. The heartbeat reports the worker inactive if it stops processing the heartbeat job.

The health queue probe includes the dedicated `etims` queue's pending count and oldest pending age. It reports degraded when either passes `HEALTH_ETIMS_QUEUE_MAX_PENDING` (500) or `HEALTH_ETIMS_QUEUE_MAX_AGE_SECONDS` (300). External probes also include DigiTax endpoint reachability; disable it with `HEALTH_PROBE_DIGITAX=false` when needed. Configure a separate Supervisor pool for the `etims` queue as shown in `DEPLOYMENT.md`.

## Configuration

The defaults are listed in `.env.example`:

| Variable | Default | Purpose |
| --- | --- | --- |
| `HEALTH_REQUIRE_QUEUE` | `false` | Include queue/worker health as a required readiness dependency. Queues remain monitored either way. |
| `HEALTH_QUEUE_MAX_PENDING` | `1000` | Queue depth above which the queue probe is degraded. |
| `HEALTH_FAILED_JOBS_MAX` | `25` | Failed-job count above which the queue probe is degraded. |
| `HEALTH_WORKER_STALE_AFTER_SECONDS` | `180` | Maximum age of the last completed heartbeat job. |
| `HEALTH_SCHEDULER_STALE_AFTER_SECONDS` | `150` | Maximum age of the scheduler heartbeat. |
| `HEALTH_PROBE_MPESA` | `true` | Enable the optional M-Pesa endpoint reachability check. |
| `HEALTH_ALERT_CHANNEL` | `slack` | Laravel log channel for monitor alerts; falls back to the default application log on delivery errors. |

Production scheduler and worker health require a persistent cache shared by web and CLI processes. `array` cache cannot provide cross-process heartbeats. Queue worker checks are not applicable when `QUEUE_CONNECTION=sync`. Filesystem checks use `FILESYSTEM_DISK` and create a uniquely named temporary object under `.health-checks/`, then delete it. Disk capacity is reported only for local disks where PHP can inspect the filesystem.

## Deployment and CI

GitHub Actions CI now starts the migrated application and checks both `/health/live` and `/health/ready` for the SQLite, MySQL, and PostgreSQL matrix. The existing security workflow also checks `/up` before running its DAST scan.

No deploy or rollback workflow was present, and no hosting provider or traffic-management mechanism is configured in the repository. Therefore this change does not switch production traffic, retain releases, or trigger rollback. A deployment system should wait for `/health/live` and `/health/ready` to pass before routing traffic, and retain its previous healthy release for rollback.

## Hosting limits and remaining risks

- CPU and host-wide memory utilization depend on the hosting platform's metrics API or agent. PHP request memory is not a valid host metric, so no host CPU/memory probe is claimed.
- The app cannot reliably determine public TLS certificate expiry because TLS may terminate at an external load balancer or proxy. Configure certificate monitoring at that edge.
- HTTP 500 exceptions continue to use the configured Laravel logging channels. This change does not add request-rate aggregation or a second metrics backend.
- M-Pesa reachability does not prove OAuth credentials, callbacks, or tenant-specific payment setup. A credentialed integration test would need a dedicated sandbox account and a non-production procedure.
- Storage round-trip confirms the configured disk can write, read, and delete its own temporary object. For S3 this does not measure bucket capacity; S3 does not expose a finite capacity value.
- CI verifies application startup and dependency readiness, but deployment rollout and rollback behavior remain the responsibility of a future provider-specific workflow.
