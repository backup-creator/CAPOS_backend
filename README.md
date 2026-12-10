# CA-POS

CA-POS is a Philippine MSME point-of-sale and subscription SaaS starter built with Laravel 12, Inertia, Vue 3, Tailwind, MySQL, and Sanctum. Tenant-owned records are scoped to a workspace; POS sync records use UUIDs for retry-safe offline uploads. Billing is simulated only: this project does not charge cards or connect to a payment gateway.

## Requirements

- PHP 8.2+ and Composer
- Node.js 22+ and npm
- SQLite for a local install, or MySQL 8.0+ for a deployment
- PHP extensions used by the app: `bcmath`, `gd`, `intl`, `pdo_sqlite` or `pdo_mysql`, and `zip`

The application timezone is `Asia/Manila`. Keep `APP_DEBUG=false` and use HTTPS in production.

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

Seeded workspaces and credentials are for local development and automated tests only:

| Workspace                          | Role                   | Email                                  | Password       |
| ---------------------------------- | ---------------------- | -------------------------------------- | -------------- |
| Demo Neighborhood Store (Standard) | Owner                  | `standard.admin@posdemo.test`  | `DemoPass123!` |
| Demo Neighborhood Store (Standard) | Cashier                | `standard.cashier@posdemo.test` | `DemoPass123!` |
| Demo Kapehan (Premium)             | Owner                  | `premium.admin@posdemo.test`   | `DemoPass123!` |
| Demo Tyangge (Free)                | Owner                  | `free.admin@posdemo.test`      | `DemoPass123!` |
| Demo Tyangge (Free)                | Cashier                | `free.cashier@posdemo.test`    | `DemoPass123!` |
| Platform                           | Platform administrator | `platform.admin@posdemo.test`  | `DemoPass123!` |

Demo Manager PINs are `246824` for tenant owners. Demo POS PINs are `123456` for tenant owners, `111111` for cashiers, and `222222` for other staff. Never use these accounts, passwords, or PINs in a production environment.

The platform operations panel is served by Filament at `/admin`; only active `platform_admin` accounts can sign in. The public site and tenant workspace remain Inertia/Vue.

## Production setup

1. Provision MySQL 8, a persistent private media volume (or compatible shared object storage), HTTPS termination, and a trusted proxy.
2. Set `APP_KEY`, `APP_URL`, database credentials, and a unique `PLATFORM_ADMIN_EMAIL` / strong `PLATFORM_ADMIN_PASSWORD` in the deployment secret manager. Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_TIMEZONE=Asia/Manila`, `APP_FORCE_HTTPS=true`, and `TRUSTED_PROXIES` to the actual proxy IPs or CIDRs (the compose file also trusts its loopback health-check request). Do not commit the deployment environment file.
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
- `php artisan saas:process-subscriptions` processes expired subscriptions; `php artisan saas:process-deletions` finalizes eligible account deletion requests. Both are scheduled in `routes/console.php`.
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

## Backups

`bash ops/backup.sh` writes a compressed, consistent MySQL dump under `./backups` by default. Set `BACKUP_DIR` to a protected mounted directory for durable backups. Protect and encrypt backup files; they contain personal and sales data.

Restore is deliberately gated because it replaces database contents:

```sh
CONFIRM_RESTORE=YES bash ops/restore.sh ./backups/capos-YYYYMMDDTHHMMSSZ.sql.gz
```

Perform restores only during a maintenance window, verify the target database carefully, and validate data before reopening traffic. The scripts do not back up uploaded media; back up the media volume separately.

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
