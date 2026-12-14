# Web App Operations and Deployment

This runbook covers the Laravel/Vue web application. The repository
[README](../../README.md) contains the complete environment variable reference
and deployment command set. The
[backup and restore runbook](../deployment/BACKUP_AND_RESTORE.md) covers
database recovery in detail.

## 1. Local development

Requirements include PHP 8.3+ for local development with Composer dev
dependencies, Composer, Node.js/npm, the required PHP extensions, and SQLite
or a reachable MySQL/PostgreSQL database. The application runtime remains
compatible with PHP 8.2+. The sample local environment uses SQLite.

From the repository root:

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

For Vite hot reload, run `npm run dev` in a second terminal. Do not run
demo seeders against a production database. Local/test fixtures and demo
accounts are not production credentials.

Before shipping a change, run the focused tests for the changed behavior and
the production frontend build:

```powershell
php artisan test
npm run build
```

## 2. Production configuration

Use a persistent managed database and persistent/shared media storage. The
included Docker Compose file is a single-host starting point; it does not
provide a public TLS proxy, object storage, log aggregation, or highly
available services.

Inject secrets from a deployment secret manager. At minimum, configure:

- `APP_KEY`, `APP_URL`, `APP_ENV=production`, `APP_DEBUG=false`, and
  `APP_TIMEZONE=Asia/Manila`.
- Database driver, host, database name, username, and password.
- `FORCE_HTTPS=true` and `TRUSTED_PROXIES` for the actual proxy addresses.
- `PAYMENT_WEBHOOK_SECRET` as a unique secret.
- `PLATFORM_ADMIN_EMAIL` and a strong `PLATFORM_ADMIN_PASSWORD` for
  production platform administration.
- `DEMO_SEED_PASSWORD` only when intentionally creating production
  presentation tenants; use a unique secret of at least 16 characters, never
  reuse the platform-admin password, and do not expose it in logs or demos.

Never commit `.env` or paste secret values into documentation, logs, or
support messages. Configure mail delivery before relying on password reset or
other email workflows; the default mailer may only log messages.

Billing is currently simulated. The application does not collect real
payments; do not represent the sandbox checkout as a live payment gateway.

## 3. Container deployment

The Dockerfile builds the Vue assets and runs Apache/PHP on the configured
`PORT` (8080 by default). For the included Compose topology:

1. Set the required deployment variables in a protected, untracked
   environment file, including `DB_ROOT_PASSWORD` for the Compose MySQL
   service.
2. Build and start the services:

    ```sh
    docker compose build
    docker compose up -d
    ```

3. Apply schema changes and synchronize configured plans using the deployment
   procedure in the repository README. `AUTO_MIGRATE` defaults to `false`;
   enable startup migrations only when the rollout strategy explicitly allows
   them.
4. Route public HTTPS traffic through a trusted TLS-terminating proxy to the
   app container. Do not expose the database port publicly.
5. Keep the database and `storage/app/public` media on persistent storage.
   Multi-instance deployments need shared media storage and shared cache/queue
   services.

For a production database, run migrations with `--force` after taking a
verified backup. Never run `migrate:fresh` against a persistent production
database. The default `DatabaseSeeder` creates/updates plans and the
configured platform administrator. Presentation tenants are separate and
optional: after deploying the current `Mcs534DemoSeeder`, configuring
`DEMO_SEED_PASSWORD`, and clearing cached configuration, run:

```sh
php artisan config:clear
php artisan db:seed --class="Database\\Seeders\\Mcs534DemoSeeder" --force
```

In production this creates synthetic tenant users and sales/billing data but
does not create another platform administrator. Demo users share the
configured demo password. Seeders are not a substitute for backups.

## 4. Scheduler, queue, health, and logs

- Run `php artisan schedule:run` every minute. The scheduler processes
  subscription lifecycle and eligible account-deletion tasks.
- Keep a queue worker running with the deployment's restart/monitoring
  policy; the repository README provides the recommended worker command.
- Probe `/health` or `/api/health` over the configured HTTPS path. For
  Compose's local health check, the forwarded HTTPS header is intentional.
- Send structured application logs to the configured log collector. Use
  `X-Request-Id` to correlate a failing request with backend logs; do not log
  credentials, raw PINs, bearer tokens, or bridge URLs.
- Alert on failed health checks, database connection failures, queue
  backlogs, repeated authentication failures, and backup failures.

If login or API access fails, first confirm the running app's database
connection, session driver/table, migrations, and current health endpoint.
The database configured for the web process is authoritative; a stopped
MySQL service is relevant only when that process is configured to use MySQL.

## 5. Backup, restore, and rollback

Back up the database and uploaded media separately. Backups contain personal,
staff, and sales data; encrypt them and restrict access. Test restores into a
separate database before relying on a backup.

Follow the [backup and restore runbook](../deployment/BACKUP_AND_RESTORE.md)
for engine-specific commands, verification, cutover, and rollback. Preserve
the original database until the restored instance passes health, login,
tenant-isolation, sales/report, and media checks.

For an application release:

1. Capture and verify a pre-deploy backup.
2. Build and deploy the versioned image/assets.
3. Apply reviewed forward migrations and required plan synchronization.
4. Check health, login, workspace switching, reports, and authorized
   read/write workflows.
5. Keep the prior image and database recovery point available until the
   release is accepted.

Do not roll back by deleting data or blindly reversing a migration. If a
schema/data migration is not safely reversible, restore to a verified
recovery point using the runbook.

## 6. Post-deploy smoke checks

- [ ] `/health` or `/api/health` reports a healthy application and database.
- [ ] Login, logout, session persistence, and password reset work.
- [ ] New signup email verification and resend-link flow work with the
      configured production mail transport.
- [ ] Only the active platform admin can enter `/admin`; tenant accounts use
      `/login` and cannot access Filament.
- [ ] Tenant users cannot access another tenant's workspace or platform
      administration.
- [ ] Workspace switching preserves the destination page when supported.
- [ ] Dashboard, catalog, inventory, sales, and reports load for an authorized
      account.
- [ ] A permitted low-risk write persists and appears in the expected
      workspace; plan limits are enforced server-side.
- [ ] Media uploads and reads work after an application restart.
- [ ] Scheduled tasks, queue worker, alerting, and backup jobs are healthy.
- [ ] Billing is clearly presented as simulated unless a real payment
      integration has been separately implemented and verified.
