# CA-POS

CA-POS is a Philippine MSME point-of-sale and subscription SaaS application. It pairs a local-first Flutter POS client with a multi-tenant Laravel Cloud HQ built using Laravel 12, Inertia, Vue 3, Tailwind, MySQL/MariaDB, and Sanctum. Tenant-owned records are scoped to a workspace; POS sync records use UUIDs for retry-safe offline uploads. Billing is simulated only: this project does not charge cards or connect to a payment gateway.

## Architecture

- **Flutter POS:** local-first store operations designed to continue working offline and sync using stable UUIDs.
- **Laravel Cloud HQ:** tenant onboarding, administration, reporting, billing simulation, platform operations, and portability APIs.
- **Data boundaries:** tenant-scoped records, per-plan entitlements, append-only sales history, and sandbox-only billing.
- **Runtime:** PHP 8.2+, Apache, MySQL/MariaDB or PostgreSQL, Vue/Inertia assets, and `ext-sodium` for Ed25519 public-key verification.

## Requirements

- PHP 8.2+ for the application runtime; PHP 8.3+ for local development with Composer dev dependencies such as Pint
- Node.js 22+ and npm
- SQLite for a local install, or MySQL 8.0+ for a deployment
- PHP extensions used by the app: `bcmath`, `gd`, `intl`, `mbstring`, `pdo_sqlite` or `pdo_mysql` / `pdo_pgsql`, `sodium`, and `zip`

The application timezone is `Asia/Manila`. Keep `APP_DEBUG=false` and use HTTPS in production.

## Email delivery

Sign-up verification and password-reset links use Laravel mail notifications. For Hostinger Email, create a mailbox and configure the production `.env` with its address and password:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.hostinger.com
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=your-mailbox@candera.site
MAIL_PASSWORD=your-mailbox-password
MAIL_EHLO_DOMAIN=candera.site
MAIL_FROM_ADDRESS=your-mailbox@candera.site
MAIL_FROM_NAME="${APP_NAME}"
```

Use the mailbox credentials from Hostinger and keep them out of source control. After changing production mail settings, run `php artisan optimize:clear` so Laravel reloads the environment configuration. `.env.example` keeps the `log` mailer for local development.

## Local development

From this directory:

```powershell
composer install
npm ci
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
php artisan key:generate
if (-not (Test-Path database\database.sqlite)) { New-Item -ItemType File database\database.sqlite }
php artisan migrate --seed
php artisan storage:link
npm run build
php artisan serve
```

Use the PHP development server at `http://127.0.0.1:8000`. For Vite hot reload, run `npm run dev` in a second terminal. The local `.env.example` uses SQLite and disables HTTPS redirection.

### Seed accounts

The default database seeder creates synthetic local/test fixtures. Their credentials and PINs are intentionally not documented here; create or reset local accounts through the application or test factories. Never reuse development fixtures in production.

The curated Stage 5B synthetic demo accounts are created by `Mcs534DemoSeeder` (see below). Set a unique `DEMO_SEED_PASSWORD` before seeding; production requires at least 16 characters. Production seeding creates only synthetic tenant accounts and never creates an additional Filament platform admin. The platform operations panel is served by Filament at `/admin`; only active `platform_admin` accounts can sign in. The public site and tenant workspace remain Inertia/Vue.

## Environment configuration

Copy [.env.example](.env.example) to `.env` for local work. For a deployment, inject secrets from the platform's secret manager and use the complete variable reference in that file.

| Variable | Purpose | Deployment guidance |
| --- | --- | --- |
| `APP_URL`, `APP_ENV`, `APP_DEBUG` | Public origin and runtime mode | Use the HTTPS origin, `production`, and `false`. |
| `FORCE_HTTPS`, `TRUSTED_PROXIES`, `PORT` | TLS URL generation, reverse-proxy headers, and Apache bind port | Enable HTTPS behind a trusted ingress; set `PORT` from the PaaS. |
| `DB_CONNECTION`, `DB_*` | Database driver and connection | Use a managed MySQL/MariaDB or PostgreSQL service and private credentials. |
| `LOG_CHANNEL`, `LOG_LEVEL` | Structured application logging | Prefer `stderr_json` and an appropriate production level. |
| `CAPOS_ENFORCE_SAAS_ENTITLEMENTS`, `CAPOS_LEGACY_POS_COMPATIBILITY` | SaaS policy and retired web POS compatibility | Keep entitlements enabled and legacy web POS compatibility disabled. |
| `PAYMENT_MODE`, `PAYMENT_WEBHOOK_SECRET` | Simulated billing and webhook authenticity | Keep `sandbox_simulated`; replace the example secret through a secret manager. |
| `AUTO_MIGRATE` | Container startup migrations and plan sync | Enable only when the deployment strategy explicitly allows startup migrations. |
| `DEMO_SEED_PASSWORD` | Password for synthetic demo users | Configure a unique secret of at least 16 characters before seeding presentation tenants in production. Never reuse a platform-admin password. |

## Docker and PaaS deployment

Build the multi-stage image and run it behind a TLS-terminating reverse proxy:

```sh
docker build -t capos-backend .
docker run --env-file .env.production -e PORT=8080 -p 8080:8080 capos-backend
```

The image builds Vue assets with Node 20 and runs Apache/PHP 8.2. The entrypoint binds Apache to `PORT` (default `8080`), prepares writable Laravel directories, and caches configuration, routes, and views. `AUTO_MIGRATE=true` runs migrations and `capos:sync-plans` before startup; it is `false` by default. Use a persistent database and shared/private media storage in production. The image exposes `/health` and `/api/health`; configure platform probes to use either endpoint over HTTPS.

For the included local Docker Compose topology, set its required variables in an untracked `.env`, then run:

```sh
docker compose build
docker compose up -d
docker compose exec app php artisan migrate --force
docker compose exec app php artisan capos:sync-plans
```

On Render, Railway, Koyeb, Cloudflare Tunnel, or another PaaS, configure the same environment variables in its secret manager, set `PORT` from the platform, trust only the ingress path that reaches the app, and route external HTTPS traffic to the container. Do not expose the database service publicly.

## Production setup

1. Provision MySQL 8, a persistent private media volume (or compatible shared object storage), HTTPS termination, and a trusted proxy.
2. Set `APP_KEY`, `APP_URL`, database credentials, a unique `PLATFORM_ADMIN_EMAIL` / strong `PLATFORM_ADMIN_PASSWORD`, and `PAYMENT_WEBHOOK_SECRET` in the deployment secret manager. Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_TIMEZONE=Asia/Manila`, `FORCE_HTTPS=true`, `LOG_CHANNEL=stderr_json`, and `TRUSTED_PROXIES` to the actual proxy IPs or CIDRs (the compose file also trusts its loopback health-check request). Do not commit the deployment environment file.
3. Build and start the application:

    ```sh
    docker compose build
    docker compose up -d
    docker compose exec app php artisan migrate --force
    ```

    The compose app binds to `127.0.0.1:8080` on the host by default (`APP_HTTP_PORT` can change this). Point a TLS-terminating reverse proxy at that local port; do not expose the database port publicly.

4. Create the platform administrator explicitly:

    ```sh
    docker compose exec app php artisan db:seed --class=Database\\Seeders\\DatabaseSeeder --force
    ```

    In production the seeder creates/updates plans and the configured platform administrator, assigns a Free plan to imported legacy workspace data, and exits without creating demo tenants. It refuses to seed if the platform-admin credentials are missing.

5. Ensure the Laravel scheduler runs every minute and a queue worker stays running. Example host cron entry:

    ```cron
    * * * * * cd /path/to/ca-pos && docker compose exec -T app php artisan schedule:run --no-interaction >> /dev/null 2>&1
    ```

    Run a worker with `docker compose exec -T app php artisan queue:work --tries=3 --timeout=90`. Configure monitoring and restart policies for both processes.

6. Configure log shipping, alerting, TLS renewal, and encrypted off-site backup retention. Test a restore into a separate database before relying on backups.

The included compose file is a single-host starting point, not a highly available production topology. It does not configure a public TLS proxy, object storage, log aggregation, or automated backup retention. Multi-instance deployments should use shared storage or an object-storage disk for uploaded media and a shared cache/queue backend.

## SaaS and privacy operations

- Plans, subscription periods, API quotas, tenant limits, and invoice simulation are stored in the database. Billing actions are sandbox-only and do not trigger a real charge.
- `php artisan capos:process-subscriptions` processes expired subscriptions; `php artisan saas:process-deletions` finalizes eligible account deletion requests. Both are scheduled in `routes/console.php`.
- Tenant administrators can export workspace data and request deletion. Deletion is delayed to allow recovery; sales are retained for audit integrity.
- Demo workspace seed data uses fictional identities. Production seeding intentionally does not seed demo stores or demo users.
- `public/robots.txt`, the sitemap, privacy policy, terms, and cookie consent are included. Review and adapt the legal wording with counsel before public launch.
- Configure mail delivery before enabling account workflows that rely on email; the default mailer logs messages.

## Offline POS API

Authenticate with `POST /api/auth/login` using JSON `email`, `password`, and optional `device_name`; pass the returned token as `Authorization: Bearer <token>`. Protected routes include:

- `POST /api/auth/logout`
- `GET /api/sync/pull?last_synced_at=<ISO-8601>`
- `POST /api/sync/push`
- `GET /api/shifts/{uuid}/summary`

The pull endpoint returns catalog and store-setting deltas with a server sync timestamp. Push accepts UUID-keyed shifts, cash movements, and sales (including items and payments); clients should retain unsynced local rows until their UUID appears in `synced_uuids`. Item-level validation failures are returned in `errors`. Retries are expected and must reuse the original UUID. A Free plan has no API-call allowance; use an eligible plan to exercise protected sync endpoints.

For a low-volume authenticated pull smoke/load check against a non-production Standard or Premium demo workspace:

```sh
k6 run -e BASE_URL=https://staging.example.test \
  -e DEMO_EMAIL=standard.cashier@posdemo.test \
  -e DEMO_PASSWORD='DemoPass123!' tests/load/tenant-api.js
```

Do not run load tests against a production tenant without explicit capacity approval.

## Synthetic demo seeder

After migrations, run the curated demo data seeder with:

```sh
php artisan db:seed --class="Database\\Seeders\\Mcs534DemoSeeder" --force
```

It synchronizes plans and creates the Cloud Starter Free, Cloud Standard, and Cloud Premium synthetic tenants. All demo emails use `@capos.example.test`; the Cloud Starter tenant has 14 active SKUs for the upgrade-limit demo. In local/test environments it also creates a synthetic Platform Admin. In production, set `DEMO_SEED_PASSWORD` to a unique secret of at least 16 characters first; production seeding creates only tenant demo users and does not create another platform admin. These tenants contain synthetic sales and billing data.

## Backups

`bash ops/backup.sh` writes a compressed, consistent MySQL dump under `./backups` by default. Set `BACKUP_DIR` to a protected mounted directory for durable backups. Protect and encrypt backup files; they contain personal and sales data.

Restore is deliberately gated because it replaces database contents:

```sh
CONFIRM_RESTORE=YES bash ops/restore.sh ./backups/capos-YYYYMMDDTHHMMSSZ.sql.gz
```

Perform restores only during a maintenance window, verify the target database carefully, and validate data before reopening traffic. The scripts do not back up uploaded media; back up the media volume separately.

See the detailed [backup and restore runbook](docs/deployment/BACKUP_AND_RESTORE.md) for MySQL/MariaDB and PostgreSQL commands, a fresh-database restore procedure, health checks, and rollback steps.

## Checks

```sh
# Use only the disposable in-memory database for the destructive fresh migration.
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
php artisan migrate:fresh --seed --force
php artisan test
vendor/bin/pint --test app/Http/Controllers/Api/ShiftSummaryController.php app/Http/Controllers/PlatformAdminController.php database/seeders/DatabaseSeeder.php tests/Feature/PosApiTest.php
npm run build
composer audit
```

GitHub Actions runs migrations, tests, Pint, the frontend build, and Composer security advisories on pushes and pull requests.

## Team

- Marvin A. Eslabon Jr.
- Juvelyn Samillano
- Mary Rose Vigo
- Shalyn Bansuan
