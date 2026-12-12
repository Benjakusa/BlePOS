# BlePOS — Production Deployment Specification

Run `php artisan platform:production-check` against the deployment environment before release. Configure a production `APP_ENV`, disable debug, use secure session cookies and HTTPS, configure trusted proxy addresses, use a managed non-SQLite database, durable object storage for uploads and backups, and persistent queue/cache services. Backup workers require `mysqldump` or `pg_dump` for the corresponding database engine.

## 1. Environment & Infrastructure Requirements

- **Operating System**: Linux (Ubuntu 22.04 LTS / 24.04 LTS or Debian 12).
- **Runtime**: PHP 8.3+ with extensions: `pdo_mysql` / `pdo_pgsql`, `pdo_sqlite`, `bcmath`, `curl`, `mbstring`, `openssl`, `xml`, `zip`, `redis`.
- **Web Server**: Nginx or Caddy with TLS 1.3 termination.
- **Relational Database**: MySQL 8.0+ / MariaDB 10.11+ / PostgreSQL 15+.
- **Cache & Queue**: Redis 7.0+ for high-throughput session, cache, and queue management.
- **Storage**: AWS S3 compatible object storage for receipt archives, product images, and backups.

---

## 2. Production Environment Variables

Key production configuration flags:

```dotenv
APP_NAME=sangoPOS
APP_ENV=production
APP_DEBUG=false
APP_URL=https://blepos.co.ke
APP_KEY=base64:replace-with-managed-secret

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=blepos_central
DB_USERNAME=blepos_user
DB_PASSWORD=secret_production_password
DB_CONNECT_TIMEOUT=5

# For PostgreSQL, use DB_CONNECTION=pgsql. The Laravel connector appends
# connect_timeout to the libpq DSN; DB_URL may also override it:
# postgresql://blepos_user:password@db-host:5432/blepos_central?connect_timeout=5

# Platform Security & Isolation
PLATFORM_FORCE_HTTPS=true
SESSION_SECURE_COOKIE=true
PLATFORM_SESSION_SECURE_COOKIE=true
PLATFORM_SESSION_COOKIE=blepos_platform_session
SESSION_COOKIE=blepos_session
TRUSTED_PROXIES=127.0.0.1,10.0.0.0/8
FILESYSTEM_DISK=s3
BACKUP_DISK=s3
QUEUE_CONNECTION=redis
CACHE_STORE=redis
SESSION_DRIVER=redis
PLATFORM_IP_ALLOWLIST_ENABLED=false
PLATFORM_IP_ALLOWLIST=

# M-Pesa Daraja Configuration
MPESA_ENV=production
MPESA_CONSUMER_KEY=
MPESA_CONSUMER_SECRET=
MPESA_PASSKEY=

# KRA eTIMS Configuration
ETIMS_ENV=production
ETIMS_SERVER_URL=https://etims.kra.go.ke
```

The application refuses to boot in production when debug is enabled, `APP_KEY` is missing, secure session cookies are disabled, SQLite is selected, queue is `sync` or `null`, cache or session uses the in-memory `array` driver, or upload/backup storage defaults to local disks. Database-backed queues and sessions are available for local development, but Redis is the production default for queue, cache, and session; SQLite and database queues are development-only choices. The `array` cache check was already present; the new array-session check prevents session state from disappearing between requests or workers, and the new null-queue check prevents dispatched work from being silently discarded. Store secrets in the host's secret manager. Configure the `s3` disk credentials, private bucket policies, lifecycle retention, encryption at rest, Redis, trusted proxy addresses, and TLS termination before deployment. `.env.example` now shows the MySQL + Redis baseline; SQLite remains configured for automated tests.

### Connection and request timeouts

MySQL and MariaDB connections pass `DB_CONNECT_TIMEOUT` (default `5` seconds) as `PDO::ATTR_TIMEOUT` in PDO options. PDO_MYSQL maps this to MySQL's connect timeout. PostgreSQL does not use that PDO option: the app's PostgreSQL connector adds `connect_timeout` to the libpq DSN from `DB_CONNECT_TIMEOUT`; a `connect_timeout` query value in `DB_URL` overrides it. PDO_PGSQL/libpq honors that DSN parameter. Other PDO drivers are not covered by `DB_CONNECT_TIMEOUT` in this configuration.

M-Pesa calls use `MPESA_CONNECT_TIMEOUT` (default `5` seconds), plus separate total request timeouts `MPESA_OAUTH_TIMEOUT` (`15` seconds), `MPESA_STK_TIMEOUT` (`20` seconds), and `MPESA_CREDENTIAL_TIMEOUT` (`10` seconds). DigiTax already has `DIGITAX_CONNECT_TIMEOUT` (`5` seconds) and `DIGITAX_TIMEOUT` (`20` seconds). Laravel's current provider calls are sequential and do not use an HTTP request pool, so there is no meaningful per-request pool size to configure; request concurrency is set by PHP-FPM and queue-worker counts. Size database capacity for the combined PHP-FPM children, queue workers, scheduler, and maintenance commands, or put a supported external pooler in front of the database. The app does not open an always-on PDO pool or expose a fictitious `DB_POOL_SIZE` setting.

At the hosting layer, restrict the origin server to the reverse proxy, enable WAF and DDoS controls, and require TLS for all public traffic. Configure database encryption at rest and off-site encrypted backups with retention separate from the application host. Exercise a restore against the production database engine on a schedule and record the recovery time and outcome. Rotate `APP_KEY`, M-Pesa Daraja credentials, callback secrets, and encryption keys through the documented rotation procedures; never replace an encryption key before existing ciphertext has been re-encrypted and verified. Forward failed-login alerts, security events, and unmatched M-Pesa callback events to a monitored central log service, with alerts owned by an on-call operator. The application repository cannot enable these provider-side controls without the production hosting account and secrets.

M-Pesa production configuration also requires `MPESA_ENCRYPTION_KEY` to decode to exactly 32 bytes, `MPESA_CALLBACK_SECRET` to contain at least 32 characters, and `MPESA_CALLBACK_ALLOWED_IPS` to contain callback source IPs/CIDRs supplied for your Daraja account. Set the callback secret before applying the callback-token hashing migration; production boot fails when either callback control is missing. Callback source checks use Laravel's resolved client IP, so configure trusted proxies correctly. Callback bearer tokens are derived from the callback secret and credential UUID; only their SHA-256 hashes are stored. Keep this secret stable unless performing a coordinated token-hash rotation. Do not publish callback URLs. Keep tenant platform-fallback collection disabled; production boot rejects it until tenant remittance accounting is implemented.

For encryption key rotation, keep the current key available for unversioned legacy ciphertext, configure a versioned JSON keyring in `MPESA_ENCRYPTION_KEYS` (for example `{"v1":"base64:...old...","v2":"base64:...new..."}`), and set `MPESA_ENCRYPTION_ACTIVE_KEY_VERSION=v2`. Run `php artisan mpesa:reencrypt-credentials`; keep prior keys configured until the command finishes and backups using the old ciphertext have expired. Unversioned legacy ciphertext uses `MPESA_ENCRYPTION_KEY`.

---

## 3. Deployment Procedure

```bash
# 1. Enter maintenance mode
php artisan down --render="errors::503" --secret="deploy-bypass-token"

# 2. Pull latest release & install dependencies
git pull origin main
composer install --no-dev --optimize-autoloader --no-interaction

# 3. Compile frontend production assets
npm ci
npm run build

# 4. Run database migrations
php artisan migrate --force

# 5. Optimize configuration and route caches
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 6. Restart queue workers & exit maintenance mode
php artisan queue:restart
php artisan up
```

The Vite development server is used only in the `local` environment and only while its `/@vite/client` endpoint responds. Staging and production always serve versioned assets from `public/build`, even if a stale `public/hot` file remains or the PHP container can reach a Vite server that a browser cannot. Production boot checks that the manifest and both compiled entrypoints exist; run `npm ci && npm run build` as part of every release before restarting the PHP service. `npm run dev` and `npm run build` also clear an old hot file before starting.

---

## 4. Background Processes & Scheduler

Crontab configuration for scheduled tasks:
```cron
* * * * * cd /var/www/blepos && php artisan schedule:run >> /dev/null 2>&1
```

The scheduler checks pending M-Pesa attempts every minute and reports paid POS attempts without completed sales every five minutes; it also runs the encrypted platform database backup daily at 01:00 and expires backup artifacts at 02:00 using `PLATFORM_BACKUP_RETENTION_DAYS` (30 days by default). It checks failed/pending DigiTax invoices every 15 minutes. Replay first performs a GET by trader invoice number; it only dispatches the normal GET-before-POST invoice job if DigiTax does not have the invoice. After `DIGITAX_REPLAY_MAX_ATTEMPTS` (5 by default), repeated unresolved submissions alert platform eTIMS staff for manual review. After 10 minutes without a callback, an M-Pesa attempt becomes `unknown` and Daraja STK Query is queued. Stock stays reserved and retry stays blocked while the result is uncertain. A query result of zero moves the attempt to `succeeded_pending_receipt`; the callback must still provide `MpesaReceiptNumber` before the sale is paid and stock is consumed. If that callback does not arrive within `MPESA_MANUAL_REVIEW_AFTER_MINUTES` (30 by default), the attempt is escalated to `manual_review`, with the reservation held. A definite nonzero query result marks the attempt `failed`, releases stock, and permits a retry. Query failures and attempts without a checkout ID remain `unknown`, hold stock, and are flagged for manual review after reconciliation retries are exhausted. If stock is unavailable during callback settlement or a second paid attempt arrives, the transaction is marked `refund_required`; the cashier and platform billing staff are notified, and staff must handle and record any external refund. Monitor scheduled commands and verify restore drills on the selected production database engine; only SQLite sandbox restores are currently executable in-app.

The POS idempotency key is kept in browser `sessionStorage`, so it survives a refresh in the same tab but is lost when that tab closes; a newly opened tab has a separate key. The server rejects another STK attempt when the same checkout key resolves to an `unknown`, `succeeded_pending_receipt`, or `manual_review` transaction, but client recovery across tab closure/new tabs needs a server-side held-order checkout token. Track that token as a pre-launch follow-up. Migration `2026_12_06_000001_add_mpesa_reconciliation_fields` can be rolled back only before a `succeeded_pending_receipt` state is stored; after that it is intentionally irreversible because the value is longer than the old status column allowed.

CI runs Composer and npm dependency audits, PHPStan with Larastan against the checked-in baseline, and an OWASP ZAP baseline scan against the public application routes. These are automated checks, not a substitute for an authenticated penetration test or a production environment assessment.

Supervisor configuration (`/etc/supervisor/conf.d/blepos-worker.conf`):
```ini
[program:blepos-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/blepos/artisan queue:work redis --queue=default --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
user=www-data
numprocs=4
redirect_stderr=true
stdout_logfile=/var/www/blepos/storage/logs/worker.log

[program:blepos-etims-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/blepos/artisan queue:work redis --queue=etims --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
user=www-data
numprocs=2
redirect_stderr=true
stdout_logfile=/var/www/blepos/storage/logs/etims-worker.log
```

DigiTax requests share a per-minute pacing limit through Laravel's shared cache. `DIGITAX_MAX_PER_MIN=60` is the starter value; confirm the actual rate limit on the DigiTax account before launch. A DigiTax 429 response's `Retry-After` value schedules the queued retry at that delay. If the response omits or malforms that header, the job uses exponential backoff with jitter. Health checks report the eTIMS queue backlog and oldest pending age; `HEALTH_ETIMS_QUEUE_MAX_PENDING` and `HEALTH_ETIMS_QUEUE_MAX_AGE_SECONDS` control degraded thresholds, and `HEALTH_PROBE_DIGITAX` controls the credential-free endpoint probe.
