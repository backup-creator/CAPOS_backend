# CA-POS Bug Audit Report

## Scope and verification

The audit covered Laravel routes, middleware, tenant-aware models, migrations, seeders, POS/API controllers, subscription services, Filament resources, Vue pages, and container/CI configuration.

Verification performed:

- `php artisan route:list --except-vendor` registered 71 routes, including Filament at `/admin`, the legacy Inertia platform area at `/platform`, and the expected REST API routes. No route-list errors were reported.
- A method/URI check found no duplicate route pairs.
- `php artisan test` passed **57 tests / 253 assertions** using an in-memory SQLite database.
- `npm run build` succeeded. Vite reported that the local Browserslist database is old; this did not prevent the build.
- ESLint passed on the changed Vue components.
- `composer audit --no-interaction` reported no known dependency advisories.
- Targeted PHP formatting was applied and checked with Pint.
- `php artisan migrate:fresh --seed` succeeded against the configured local database. `php artisan migrate:status` showed all nine migrations applied; a seed check found three plans, three demo tenants, and one platform administrator.
- The existing Laravel log was reviewed without exposing log messages. Its latest entries show repeated SQLite `QueryException`s while attempting to read the `cache` table from a database path named `msme_pos`, which is absent from the workspace. A PHP queue worker was present in the shared environment, but its command line did not identify this workspace; it was left untouched. Confirm which app owns these log entries, then check that runtime's database/cache configuration and restart its worker if needed.

## Confirmed bugs fixed

### 1. Tenant subscriptions were not protected by the tenant global scope

**Root cause:** `Subscription` queries could run without `TenantScope`, unlike other tenant-owned records. A query from a workspace context could therefore return another tenant's subscription.

**Fix:** `Subscription` now uses `BelongsToTenant`. Tenant relationship helpers and platform-wide lifecycle/admin queries explicitly bypass the scope only where necessary. Creating a subscription for a tenant through the platform panel sets that tenant's context.

**Regression coverage:** The feature suite verifies tenant-scoped subscription queries and the cross-tenant tenant relationship behavior.

### 2. Legacy platform suspension did not revoke active API tokens

**Root cause:** The Filament suspension action revoked Sanctum tokens, but the older Inertia `/platform` action only changed the tenant status.

**Fix:** The legacy action now updates status and revokes all tenant users' tokens transactionally. Tenant context middleware and API login also reject suspended tenants.

**Regression coverage:** Tests verify token revocation and that suspended tenants cannot continue web or protected API access.

### 3. Simulated payment-failure grace did not match the seven-day policy

**Root cause:** Payment-failure flows granted a shorter grace period than the stated seven-day behavior.

**Fix:** Billing and Filament simulation actions now set seven days; the billing confirmation text matches the behavior.

**Regression coverage:** Tests verify the stored grace expiry in both billing and Filament flows.

### 4. Offline delta sync could miss records at the synchronization watermark

**Root cause:** Delta queries used a strict `updated_at > last_synced_at` comparison and passed ISO-8601 strings directly to database timestamp comparisons. Records sharing the cursor's second could be omitted, and the raw `T`/timezone formatting was not portable to SQLite-style timestamp comparisons.

**Fix:** The cursor is parsed and normalized to a database timestamp, and delta filters are inclusive (`>=`). This can return an already-seen record at the boundary, which is preferable to silently missing an update; clients should upsert pulled records by stable IDs.

**Regression coverage:** A deterministic API test verifies a record whose `updated_at` equals the cursor is returned.

### 5. Deleted variants and modifiers were not represented in delta sync

**Root cause:** Variants and modifiers were hard-deleted, so offline clients had no tombstone to remove stale catalog options.

**Fix:** Both models now use soft deletes. Sync pull includes deleted rows, and changing or deleting a modifier updates affected products so relationship changes propagate to clients.

**Regression coverage:** The API test deletes a variant and modifier and verifies that both tombstones are present in the delta response.

### 6. Cashiers could modify catalog and inventory, and view other staff's reports

**Root cause:** Products, categories, variants, modifiers, and inventory routes shared tenant authentication but were not behind the tenant-admin middleware. The dashboard, sales log, and shift history also exposed workspace-wide report data to tenant users.

**Fix:** Catalog and inventory routes now require `tenant_admin`; the Vue sidebar hides those destinations from cashiers. Cashier dashboard metrics, active shift, recent movements, sales log, and shift history are scoped to that cashier. Net profit is not sent to cashier dashboards.

**Preserved behavior:** Cashiers can still use their own shift and sales workflows; manager PIN verification remains required to void a sale.

**Regression coverage:** Tests verify forbidden catalog/inventory access and ensure a cashier's reports do not include another staff member's sales or shifts.

### 7. Image decoding could consume excessive memory

**Root cause:** A compressed upload within the existing file-size limit could declare extremely large pixel dimensions and be decoded by GD before being resized.

**Fix:** `TenantMediaService` checks image dimensions before decoding and rejects images above 12 megapixels. Existing upload validation also caps uploaded images at 5 MB.

**Regression coverage:** A generated oversized-dimension upload is rejected before optimization.

### 8. MySQL rejected POS timestamp defaults

**Root cause:** Required POS event timestamps lacked explicit database defaults, which failed on the configured MySQL version during a fresh migration.

**Fix:** The migration now uses explicit `useCurrent()` defaults for required event timestamps. This was verified during the earlier fresh migration/seed run; the final rerun is part of this task's completion checks.

## Additional controls verified

- Filament panel access is limited to active users whose role is exactly `platform_admin`. Tenant users are denied access.
- Tenant-owned model creation requires an active `TenantContext`; queries are scoped by tenant. Authenticated tenant requests also reject suspended workspaces.
- Platform-wide Filament resources explicitly bypass `TenantScope` for their cross-tenant views.
- Sales have no delete route and the model rejects deletion. Voiding uses a manager PIN, preserves an audit trail, returns tracked stock, and adjusts shift totals.
- Sync pushes are idempotent by UUID and process shifts, movements, and sales transactionally. Tests verify that retrying a sale does not double-create records or deduct stock twice.
- Product and category deletion, plus variant/modifier deletion, use soft deletes where offline clients need tombstones.
- Login, registration, API login, selected billing, privacy-consent, and deletion endpoints have rate limits. Registration includes a honeypot field.
- Request correlation attaches `X-Request-ID` and tenant ID to structured log context and clears that context after the request.
- `public/robots.txt` disallows `/admin`, `/platform`, `/dashboard`, and `/api/`.
- The environment file is ignored by Git; the checked-in `.env.example` contains placeholders rather than deployment secrets.

## Residual risks and operational limitations

1. **Offline sale price trust:** The sync API validates totals and product/variant tenant ownership, but sale item prices, costs, discounts, and snapshots originate from the offline client. A modified client can submit internally consistent but unauthorized prices. Enforcing current catalog prices would break legitimate offline sales after price changes; robust prevention needs a server-signed offline price/catalog policy or an explicit business rule for reconciling historical prices.
2. **Simulated billing only:** Invoices and lifecycle actions are application records. No payment gateway or real charge collection is configured.
3. **Single-host deployment baseline:** Docker Compose starts one Apache application container and one MySQL container. TLS termination, object storage, log shipping, external uptime monitoring, and high availability are deployment responsibilities.
4. **Backups omit media:** The database backup script does not copy uploaded media. Media backups and tested restore procedures must be configured separately.
5. **Proxy configuration matters:** Production HTTPS detection depends on correct `TRUSTED_PROXIES` configuration. Configure the actual edge proxy addresses to avoid incorrect scheme detection or redirect loops.
6. **No measured response-time SLO:** Vite production assets, database indexes, and image optimization are present, but no load-test result establishes a sub-two-second production response guarantee.

## CA-POS rebrand inventory

The source/config/documentation rebrand updated **16 files**:

- `.env.example`, `config/app.php`, `README.md`, `docker-compose.yml`, `Dockerfile`, and `ops/backup.sh`
- `resources/views/app.blade.php`
- `resources/js/Pages/Welcome.vue`, `resources/js/Pages/legal/Terms.vue`, `resources/js/Pages/legal/Privacy.vue`, and `resources/js/Pages/saas/PlatformAdmin.vue`
- `resources/js/layouts/MarketingLayout.vue`, `resources/js/components/CookieConsent.vue`, and `resources/js/components/AppLogo.vue`
- `app/Providers/Filament/AdminPanelProvider.php`
- `public/images/social-preview.svg`

Generated frontend assets are rebuilt from those sources and are not counted as source-file rebrand edits.
