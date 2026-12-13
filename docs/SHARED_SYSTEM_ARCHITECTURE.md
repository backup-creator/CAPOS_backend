# CA-POS System Architecture

## 1. System overview

CA-POS is a Philippine MSME point-of-sale and subscription SaaS application for sari-sari stores, cafes, eateries, pharmacies, service shops, and weight-based retailers. Six configurable store archetypes tailor catalog, inventory, checkout, and reporting workflows. The browser workspace is complemented by an offline-first Flutter Android POS client in `../ca_pos_mobile/`, backed by a versioned Sanctum API.

The current deployment is a Laravel shared-schema application. Tenants share one database and are isolated using `tenant_id` and Eloquent tenant scopes; subscribing does not provision a separate database. The mobile app keeps an on-device SQLite cache and pending-sale queue, then synchronizes to the tenant's shared backend. Billing is simulated; the codebase does not collect real payments.

## 2. Architecture pattern and technology

The application is a Laravel hybrid monolith:

- **Backend:** Laravel 12, PHP 8.2+ locally and PHP 8.3 in the application container.
- **Public site and tenant workspace:** Inertia.js and Vue 3, with Tailwind CSS.
- **Platform administration:** Filament/Livewire at `/admin`, restricted to active `platform_admin` accounts. A legacy Inertia platform interface remains at `/platform`.
- **Flutter POS client:** Android application using Flutter, Riverpod, Dio, SQLite (`sqflite`), secure token storage, and a WebView for the existing tenant admin portal.
- **Mobile API:** Versioned JSON endpoints under `/api/v1/mobile`, protected by Laravel Sanctum bearer tokens and tenant context after authentication.
- **Compatibility API:** Existing JSON endpoints under `/api/*` continue to serve legacy sync and shift-summary clients.
- **Database:** MySQL 8.4 in the included Docker Compose configuration; SQLite is supported for local development and CI.
- **File storage:** Laravel's public disk for product images and payment QR images. Compose mounts the public-media volume.
- **Background work:** Database-backed queue, session, and cache defaults in the Compose configuration. Laravel scheduler handles lifecycle and deletion tasks.

The supplied Compose deployment is a starting point, not a fully managed cloud topology. A TLS-terminating edge proxy is expected in production and is not included as a service.

```mermaid
flowchart TD
    subgraph Clients["Client layer"]
        Browser["Public and tenant browser"]
        PlatformBrowser["Platform administrator browser"]
        Mobile["Flutter Android POS"]
        MobileDB[("On-device SQLite cache and offline queue")]
        SecureStore[("On-device secure token storage")]
    end

    subgraph Edge["Deployment edge"]
        Proxy["External HTTPS reverse proxy"]
    end

    subgraph App["Laravel application container"]
        Global["Global middleware: request ID, security headers, HTTPS"]
        Web["Web routes: auth, Inertia controllers, tenant context"]
        MobileApi["Versioned mobile API: /api/v1/mobile"]
        LegacyApi["Compatibility API: /api/*"]
        Bridge["One-time mobile-to-web admin bridge"]
        Filament["Filament / Livewire panel at /admin"]
        Legacy["Legacy Inertia platform routes at /platform"]
    end

    subgraph Services["Application services"]
        Entitlements["EntitlementService"]
        Lifecycle["Subscription lifecycle and deletion commands"]
        BusinessDay["BusinessDayReadingService"]
        Voiding["SaleVoidingService"]
        Taxes["SaleTaxService"]
        Loyalty["LoyaltyService"]
        Media["TenantMediaService"]
    end

    subgraph Data["Data and storage layer"]
        DB[("MySQL shared-schema database")]
        LocalDB[("SQLite for local development and CI")]
        PublicDisk[("Laravel public disk / mounted media volume")]
        Logs["Structured application logs"]
    end

    Browser --> Proxy
    PlatformBrowser --> Proxy
    Mobile --> Proxy
    Mobile --> MobileDB
    Mobile --> SecureStore
    Proxy --> Global
    Global --> Web
    Global --> MobileApi
    Global --> LegacyApi
    Global --> Filament
    Global --> Legacy
    MobileApi --> Bridge
    Bridge --> Web
    Web --> Entitlements
    MobileApi --> Entitlements
    LegacyApi --> Entitlements
    Web --> BusinessDay
    MobileApi --> BusinessDay
    Web --> Voiding
    MobileApi --> Voiding
    MobileApi --> Taxes
    Web --> Loyalty
    MobileApi --> Loyalty
    Web --> Media
    Filament --> DB
    Legacy --> DB
    Entitlements --> DB
    Lifecycle --> DB
    BusinessDay --> DB
    Voiding --> DB
    Taxes --> DB
    Loyalty --> DB
    Media --> PublicDisk
    Web --> DB
    MobileApi --> DB
    LegacyApi --> DB
    Global --> Logs
    DB -. local development / CI .-> LocalDB
```

### Offline mobile client

The Flutter Windows/Android client bootstraps tenant settings, catalog, staff, loyalty data, and current day/shift state from the mobile API, then stores that working set in local SQLite. Completed sales are persisted in an idempotent offline queue with a stable `client_sale_id`; the app retains unsynced sales for retry and stores returned receipt data locally. Sales are the only queued mobile events in V1. Refunds, petty cash, and points-loyalty sync require an active internet connection when performed; V1 has no offline queue or deferred replay flow for them. The Sanctum token is kept in platform secure storage. Offline PIN comparison uses the salted verifier supplied by the backend; online PIN verification remains server-side.

Owners and Managers can edit their authorized Cloud workspace settings in the native client while online through `PATCH /api/v1/mobile/store-settings`; the backend checks role permissions, selected-store access, and the bootstrap `updated_at` precondition. These settings apply to the workspace rather than the selected branch and are never queued or written as Cloud-mode SQLite overrides while offline. POS appearance, printer, and cash-drawer preferences remain device-local and survive bootstrap hydration. Standalone mode remains local-first.

The mobile app can also open selected existing tenant web pages in its WebView. A tenant admin/manager PIN issues a short-lived, single-use bridge token; consuming it establishes a normal web session rather than exposing a separate admin API. The detailed request schemas and compatibility requirements are in [API_CONTRACT_V1.md](backend-refactor/API_CONTRACT_V1.md) and [BACKEND_REFACTOR_CONTRACT.md](mobile-contract/BACKEND_REFACTOR_CONTRACT.md); the [Flutter client README](../../ca_pos_mobile/README.md) covers client setup.

## 3. Multi-tenancy and data isolation

CA-POS uses a **single database and shared schema**. Tenant-owned rows carry a `tenant_id` foreign key. `BelongsToTenant` attaches `TenantScope` to tenant-owned Eloquent models; the scope filters queries using `TenantContext`. `SetTenantContext` derives the tenant from the authenticated user, verifies the tenant is active, and restores the previous context after the request. New tenant-owned records require a context and receive that tenant ID.

Authentication needs to find a user before a tenant is known, so `User` queries are intentionally not filtered when no tenant context exists. Tenant-facing code must therefore continue to establish tenant context or constrain user queries by tenant. Platform operations explicitly bypass `TenantScope` only for platform-wide work. Filament resources use `withoutGlobalScopes([TenantScope::class])`.

The tenant-ID migration adds `(tenant_id, created_at)` indexes to tenant-owned tables and adds a unique `(tenant_id, slug)` constraint for categories; other business columns also have their own indexes. This layout supports a small shared-database deployment without requiring a database per tenant. It is not a `stancl/tenancy` or separate-database implementation.

### Roles

| Role             | Scope and access                                                                                                                                                                                                                                                               |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `platform_admin` | Active platform operators can use Filament `/admin` and the legacy `/platform` interface for cross-tenant operations.                                                                                                                                                          |
| `tenant_admin`   | Manages the tenant workspace, catalog, inventory, billing, users, settings, and tenant-wide reports; can access the tenant's shifts and sales.                                                                                                                                 |
| `manager`        | Manager-level POS authorization. Can authorize business-day operations and current-shift sale voids with a valid PIN; prior-shift/day voids require a tenant admin.                                                                                                            |
| `tenant_user`    | Cashier role. Can use protected POS API workflows and view their own dashboard/sales/shifts; can close their own shift. Catalog and inventory management, billing, settings, and user management require tenant admin. Sale voids require a valid manager or tenant-admin PIN. |
| Guest            | Can view public pages and registration/login screens; no tenant data access.                                                                                                                                                                                                   |

Tenant suspension revokes active Sanctum tokens and prevents tenant login and protected workspace/API access. A platform administrator is not a tenant member.

Mobile requests authenticate with the same tenant user's Sanctum personal access token as the browser-facing API. `tenant.context` establishes the tenant from that user; mobile clients do not receive a separate database or tenant store.

## 4. Core data architecture

### Tenancy and authentication

- `tenants`: workspace UUID, name, slug, status, store mode, tracked storage bytes, deletion request timestamp, soft-delete timestamp.
- `users`: account identity, password, role, server-side PIN hash and mobile offline-verifier material, active flag, optional tenant foreign key.
- `personal_access_tokens`: Sanctum token records with expiry and last-used timestamps.
- Laravel framework tables include sessions, password-reset tokens, cache/locks, jobs, job batches, and failed jobs as configured by migrations.

### Subscription and billing

- `plans`: centralized pricing, quota limits, and allowed store modules in `limits_json.modules`.
- `subscriptions`: tenant plan, billing cycle, state, trial/period/grace dates, cancellation flags.
- `invoices`: simulated billing records and plan/period snapshots.

### POS and inventory

- `store_settings`: store profile, receipt footer, primary archetype (`store_mode`), enabled module keys, payment configuration, QR paths, negative-stock and line-void controls, and optional VAT configuration.
- `stores`: tenant-owned branches identified remotely by `store_uuid`; a user's authorized store set is checked whenever a request selects a branch. The numeric/local Store ID used by an offline license is a client-side license identifier and is not interchangeable with this server UUID.
- `categories`, `products`, `product_variants`, `modifiers`, `product_modifier`: catalog, pack/size variants, and cafe add-ons. Products may also carry an expiry date and batch number; stock-in inventory logs preserve optional batch/expiry metadata. Categories/products/variants/modifiers use soft deletes where needed for sync tombstones.
- `business_days`: a store-scoped business date with open/closed state, Z-Reading number, day totals, receipt bounds, and cumulative sales total. Each store can have only one open day, and each store/date and store/Z-Reading pair is unique; stores in the same tenant can run independent business days on the same date.
- `shifts`, `cash_movements`: UUID-keyed cashier shifts linked to a business day when one is active, with opening/closing cash reconciliation and pay-in/pay-out records.
- `sales`, `sale_items`, `payments`: UUID-keyed append-only sale records, item snapshots, and tender records. Sales can be linked to a business day and carry a per-day order number. Restaurant orders can store order type and table/tab label; service/retail line items can store assigned staff, job status, serial/warranty notes, and a commission snapshot. VAT category and Senior/PWD totals are snapshotted for reporting; tax calculations are server-side. A sale is voided with manager authorization, an audit trail, and inventory/loyalty reversal where applicable, not hard-deleted.
- `inventory_logs`: stock-in, sale, void-return, adjustment, and spoilage movements.
- `pos_cart_void_logs`: UUID-keyed audit records for items removed from a cart before checkout, including cashier, optional manager authorizer, quantity/value, reason, shift/day, and action type.
- `customers`, `loyalty_programs`, `loyalty_transactions`: tenant-scoped loyalty customers, program configuration, and append-only stamp earn/redeem/reversal history.

### Store archetypes and modules

`store_settings.store_mode` identifies the selected business preset: `retail`, `cafe`, `restaurant`, `specialty_expiry`, `service`, or `weight_bulk`. `store_settings.enabled_modules` is the tenant's active module list; legacy rows without this JSON value fall back to their primary mode. Registration initializes the selected preset's defaults, and tenant administrators can select another preset and enable additional modules in Store Settings. `loyalty` is an additional module, not a seventh archetype. A Standard-plan tenant can combine plan-available retail, cafe, restaurant, and weight/bulk modules; the seeded `Demo Kape & Eatery` enables cafe, restaurant, and loyalty, but not retail.

Module availability is plan-controlled by `plans.limits_json.modules`, enforced by `EntitlementService` when settings are saved and preset registration is submitted. Seeded Free plans include retail/cafe, Standard adds restaurant and weight/bulk workflows, and Premium includes all six modules. The POS stores optional sale metadata in nullable columns, so older offline clients can continue syncing payloads that omit it. Restaurant open tabs remain local parked orders until final checkout; service assignments and order metadata sync with the sale.

### Usage, audit, and privacy

- `api_usage_logs`: protected API route, status, user, request ID, and tenant usage.
- `tenant_audit_logs`: security- and billing-relevant actor/action metadata.
- `consent_records`: consent categories, policy version, optional user/tenant, and IP address.

### Mobile POS and business-day workflows

The mobile API is versioned under `/api/v1/mobile`; its schemas, throttles, and error responses are documented in [`API_CONTRACT_V1.md`](backend-refactor/API_CONTRACT_V1.md). Mobile login issues a Sanctum bearer token. Protected requests establish tenant context, and the bootstrap endpoint supplies the tenant profile, entitlements, store and receipt settings, catalog, staff verifiers, optional loyalty data, and current day/shift state.

The offline sales queue retries using a stable `client_sale_id`. The backend converts that identifier into a deterministic tenant-scoped sale UUID before handing the sale to the shared sync pipeline, so retrying the same client sale does not create a second sale. Accepted sales return server receipt payloads; invalid sales return per-sale errors. Server-side validation remains authoritative for inventory, discounts, VAT, and final totals.

Mobile bootstrap, sales sync, and POS business-day/shift operations use the remote `store_uuid` to select an authorized server-side `stores` row. If the user has exactly one authorized store, the backend may resolve it when omitted; with two or more authorized stores, requests must explicitly select one. A supplied UUID outside the user's authorized stores is rejected. This is separate from the offline license's local Store ID: never send that local license value as `store_uuid`, and never treat the server UUID as a license identifier.

The business-day lifecycle is separate from individual cashier shifts and is scoped to the selected store:

1. A tenant admin or manager opens the selected store's business day with a verified PIN. Each store can have only one open day at a time; ordinary start cannot create a second record for that store on an already-used date.
2. Cashiers open and close shifts against that day. X-Reading summarizes a shift; the Z-Reading preview calculates day totals and reports whether all shifts are closed.
3. A tenant admin or manager closes the day after every shift is closed. Closing snapshots sales, tenders, discounts, cash variance, voids, tax totals, receipt bounds, and the next Z-Reading number.
4. A dedicated, PIN- and reason-protected same-day reopen action can reopen today's finalized reading for that store only when it has no other open day and all its shifts are closed. Before reopening, the prior Z-Reading snapshot and actor/reason metadata are recorded in `tenant_audit_logs`; store-filtered reports combine archived snapshots with currently closed days, and subsequent Z-Reading and daily receipt/order numbers remain continuous within that store.

Mobile checkout also supports PIN verification, loyalty-customer lookup/quick-add, receipt retrieval, and a short-lived single-use owner/manager bridge into selected existing web-admin pages. The bridge creates a normal web session; it does not bypass tenant authorization or create a separate admin API.

```mermaid
erDiagram
    TENANTS {
        bigint id PK
        uuid uuid UK
        string name
        string slug UK
        string status
        string store_mode
        json enabled_modules
        bigint storage_used_bytes
        timestamp deletion_requested_at
    }
    USERS {
        bigint id PK
        bigint tenant_id FK
        string email UK
        string role
        string pin_hash
        boolean is_active
        decimal commission_rate
    }
    STORES {
        bigint id PK
        bigint tenant_id FK
        uuid store_uuid UK
        string name
    }
    PLANS {
        bigint id PK
        string slug UK
        decimal monthly_price
        decimal annual_price
        integer max_users
        integer max_records_per_month
        integer max_storage_mb
        integer max_api_calls_per_day
        string reports_level
        json limits_json
    }
    SUBSCRIPTIONS {
        bigint id PK
        bigint tenant_id FK
        bigint plan_id FK
        string billing_cycle
        string status
        timestamp trial_ends_at
        timestamp current_period_end
        timestamp grace_ends_at
    }
    INVOICES {
        bigint id PK
        uuid uuid UK
        bigint tenant_id FK
        bigint subscription_id FK
        bigint plan_id FK
        decimal amount
        string status
    }
    STORE_SETTINGS {
        bigint id PK
        bigint tenant_id FK
        string store_name
        string store_mode
        json enabled_modules
        json payment_config
        boolean allow_negative_stock
        boolean require_pin_for_line_void
        boolean vat_registered
        decimal vat_rate
    }
    CATEGORIES {
        bigint id PK
        bigint tenant_id FK
        string name
        string slug
        timestamp deleted_at
    }
    PRODUCTS {
        bigint id PK
        bigint tenant_id FK
        bigint category_id FK
        string sku
        string barcode
        decimal cost_price
        decimal selling_price
        string tax_category
        decimal stock_qty
        string batch_number
        date expiry_date
        timestamp deleted_at
    }
    PRODUCT_VARIANTS {
        bigint id PK
        bigint tenant_id FK
        bigint product_id FK
        string name
        decimal selling_price
        timestamp deleted_at
    }
    MODIFIERS {
        bigint id PK
        bigint tenant_id FK
        string name
        decimal additional_price
        timestamp deleted_at
    }
    PRODUCT_MODIFIER {
        bigint product_id PK, FK
        bigint modifier_id PK, FK
        bigint tenant_id FK
    }
    SHIFTS {
        bigint id PK
        bigint tenant_id FK
        string uuid UK
        bigint store_id FK
        bigint cashier_id FK
        bigint business_day_id FK
        timestamp opened_at
        timestamp closed_at
        decimal opening_cash
        decimal expected_cash
        decimal actual_cash
        string status
    }
    CASH_MOVEMENTS {
        bigint id PK
        bigint tenant_id FK
        string uuid UK
        bigint shift_id FK
        bigint user_id FK
        string type
        decimal amount
    }
    SALES {
        bigint id PK
        bigint tenant_id FK
        string uuid UK
        bigint store_id FK
        bigint shift_id FK
        bigint business_day_id FK
        bigint cashier_id FK
        bigint customer_id FK
        string order_number
        integer daily_order_no
        decimal grand_total
        decimal total_cost
        decimal loyalty_discount_php
        decimal taxable_sales_total
        decimal vat_amount
        decimal vat_exempt_sales_total
        decimal zero_rated_sales_total
        decimal senior_pwd_discount_amount
        string order_type
        string table_label
        string status
        timestamp sold_at
        bigint voided_by FK
        bigint voided_by_user_id FK
        boolean inventory_restored
        boolean voided_on_prior_shift
    }
    SALE_ITEMS {
        bigint id PK
        bigint tenant_id FK
        string uuid UK
        bigint sale_id FK
        bigint product_id FK
        bigint product_variant_id FK
        decimal quantity
        decimal unit_price
        bigint assigned_staff_id FK
        string service_status
        string item_note
        decimal commission_amount
        string tax_category_snapshot
        json modifiers_json
    }
    PAYMENTS {
        bigint id PK
        bigint tenant_id FK
        string uuid UK
        bigint sale_id FK
        string method
        decimal amount
        string reference_number
    }
    INVENTORY_LOGS {
        bigint id PK
        bigint tenant_id FK
        bigint product_id FK
        bigint user_id FK
        string reference_uuid
        string type
        string batch_number
        date expiry_date
        decimal qty_change
        decimal qty_after
    }
    BUSINESS_DAYS {
        bigint id PK
        bigint tenant_id FK
        bigint store_id FK
        date business_date
        integer z_reading_number
        string status
        decimal gross_sales
        decimal net_sales
        decimal expected_cash_total
        decimal cumulative_grand_total
    }
    POS_CART_VOID_LOGS {
        bigint id PK
        bigint tenant_id FK
        uuid uuid UK
        bigint business_day_id FK
        bigint shift_id FK
        bigint cashier_user_id FK
        bigint authorized_by_user_id FK
        bigint product_id FK
        decimal amount_voided
        string action_type
    }
    CUSTOMERS {
        bigint id PK
        bigint tenant_id FK
        string name
        string phone
        integer stamps_balance
        integer lifetime_stamps
    }
    LOYALTY_PROGRAMS {
        bigint id PK
        bigint tenant_id FK
        boolean is_enabled
        integer stamps_required
        string reward_type
        decimal reward_value
    }
    LOYALTY_TRANSACTIONS {
        bigint id PK
        bigint tenant_id FK
        bigint customer_id FK
        bigint sale_id FK
        string type
        integer stamps_delta
    }
    API_USAGE_LOGS {
        bigint id PK
        bigint tenant_id FK
        bigint user_id FK
        string route
        integer status_code
        string request_id
    }
    TENANT_AUDIT_LOGS {
        bigint id PK
        bigint tenant_id FK
        bigint actor_user_id FK
        string action
        json metadata
        string request_id
    }
    CONSENT_RECORDS {
        bigint id PK
        bigint tenant_id FK
        bigint user_id FK
        json categories
        string policy_version
    }

    TENANTS ||--o{ USERS : owns
    TENANTS ||--o{ STORES : operates
    TENANTS ||--o{ SUBSCRIPTIONS : has
    PLANS ||--o{ SUBSCRIPTIONS : configures
    TENANTS ||--o{ INVOICES : receives
    SUBSCRIPTIONS o|--o{ INVOICES : records
    PLANS o|--o{ INVOICES : snapshots
    TENANTS ||--o{ STORE_SETTINGS : configures
    TENANTS ||--o{ CATEGORIES : owns
    CATEGORIES o|--o{ PRODUCTS : groups
    TENANTS ||--o{ PRODUCTS : owns
    PRODUCTS ||--o{ PRODUCT_VARIANTS : offers
    PRODUCTS }o--o{ MODIFIERS : product_modifier
    TENANTS ||--o{ SHIFTS : owns
    STORES ||--o{ SHIFTS : scopes
    USERS ||--o{ SHIFTS : operates
    BUSINESS_DAYS o|--o{ SHIFTS : groups
    SHIFTS ||--o{ CASH_MOVEMENTS : records
    USERS ||--o{ CASH_MOVEMENTS : records
    USERS o|--o{ SALE_ITEMS : assigned_to
    SHIFTS ||--o{ SALES : contains
    STORES ||--o{ SALES : scopes
    BUSINESS_DAYS o|--o{ SALES : numbers
    USERS ||--o{ SALES : processes
    SALES ||--|{ SALE_ITEMS : contains
    PRODUCTS ||--o{ SALE_ITEMS : referenced_by
    PRODUCT_VARIANTS o|--o{ SALE_ITEMS : selected_for
    SALES ||--|{ PAYMENTS : paid_by
    PRODUCTS ||--o{ INVENTORY_LOGS : records
    USERS o|--o{ INVENTORY_LOGS : records
    TENANTS ||--o{ API_USAGE_LOGS : consumes
    USERS o|--o{ API_USAGE_LOGS : makes
    TENANTS ||--o{ TENANT_AUDIT_LOGS : audits
    USERS o|--o{ TENANT_AUDIT_LOGS : acts
    TENANTS o|--o{ CONSENT_RECORDS : owns
    USERS o|--o{ CONSENT_RECORDS : gives
    TENANTS ||--o{ BUSINESS_DAYS : opens
    STORES ||--o{ BUSINESS_DAYS : scopes
    USERS ||--o{ BUSINESS_DAYS : opens_or_closes
    TENANTS ||--o{ POS_CART_VOID_LOGS : audits
    BUSINESS_DAYS o|--o{ POS_CART_VOID_LOGS : groups
    SHIFTS o|--o{ POS_CART_VOID_LOGS : records
    USERS ||--o{ POS_CART_VOID_LOGS : removes
    TENANTS ||--o{ CUSTOMERS : owns
    TENANTS ||--o| LOYALTY_PROGRAMS : configures
    CUSTOMERS ||--o{ LOYALTY_TRANSACTIONS : accrues
    SALES o|--o{ LOYALTY_TRANSACTIONS : generates
    CUSTOMERS o|--o{ SALES : rewards
```

`tenant_id` is present on the tenant-owned POS, subscription, invoice, API-usage, and privacy/audit records. `personal_access_tokens` is a polymorphic Sanctum table and is omitted from the domain ERD.

## 5. Subscription engine and lifecycle

`config/capos_plans.php` is the source of truth for plan pricing, feature flags, and daily API quotas. `DatabaseSeeder` synchronizes those values into the legacy `plans` table and the current `subscription_plans` table. The seeded tiers are:

| Plan     | Monthly / annual price | Users     | Monthly sales records | Storage   | API requests/day | Reports | Support / SLA                         |   Trial |
| -------- | ---------------------: | --------- | --------------------: | --------- | ---------------: | ------- | ------------------------------------- | ------: |
| Free     |                ₱0 / ₱0 | 3         |                 1,000 | 100 MB    |              250 | Basic   | Community / FAQ / none                |  0 days |
| Standard |          ₱499 / ₱4,990 | 15        |                10,000 | 2,048 MB  |            2,000 | Full    | Email (2 business days) / 99.0%       | 14 days |
| Premium  |          ₱899 / ₱8,990 | Unlimited |               100,000 | 20,480 MB |           10,000 | Full    | Email + Chat (1 business day) / 99.5% | 14 days |

`PlanEntitlementService` enforces config-backed feature flags, store limits, and daily API quotas across web and mobile API routes. The legacy `EntitlementService` checks user capacity, current-month sales capacity, tracked media storage, and available business modules using the synchronized legacy plan records. A `null` configured limit means unlimited. `cloud_hq_reports` controls report access and profit details; `api_calls_per_day` is shared across API clients.

Billing selection and payment results are simulated. Successful selection activates the plan without charging a payment method. A simulated failure enters `past_due` with a seven-day grace period. Recovery returns the subscription to active. The scheduled `saas:process-subscriptions` command handles expired trials, grace periods, and period-end cancellation; if current usage exceeds Free-plan limits it does not downgrade the tenant and access is paused.

`suspended` and `pending_deletion` are **tenant statuses**, not subscription statuses. Platform cancellation can set a subscription to `canceled`; the tenant-facing cancel flow schedules cancellation for period end.

```mermaid
stateDiagram-v2
    [*] --> trialing: paid-tier trial begins
    [*] --> active: Free plan or successful simulated selection
    trialing --> active: trial expires and usage fits Free
    trialing --> past_due: trial expires and usage exceeds Free
    active --> active: simulated payment success / renewal
    active --> past_due: simulated payment failure
    past_due --> active: simulated payment recovery
    past_due --> active: grace expires and usage fits Free
    past_due --> past_due: grace expires and usage exceeds Free
    active --> active: period-end cancellation downgrades to Free when eligible
    active --> canceled: platform cancels immediately
    canceled --> active: new successful subscription selection

    note right of past_due
        Workspace access is allowed only while
        grace_ends_at is in the future.
    end note
    note right of canceled
        A suspended tenant is separately blocked
        by tenants.status, regardless of this state.
    end note
```

## 6. Request pipeline, security, and privacy

### Request handling

1. Global middleware adds or validates a UUID `X-Request-ID`, adds structured log context, applies security headers, and enforces HTTPS when configured.
2. Web requests use Laravel session authentication, Inertia middleware, tenant-context middleware, and subscription access checks for workspace routes.
3. API login is rate-limited. Mobile routes authenticate with Sanctum and establish tenant context; each operation has its own throttle. Mobile sale sync also records API usage and enforces the tenant API quota. The compatibility sync routes apply the API-usage and quota middleware to their protected sync operations.
4. Tenant-owned controllers and models use scoped queries. Platform operations use explicit scope bypasses.

Other controls include login and registration rate limiting, a registration honeypot field, CSRF protection on web forms, active-account checks, manager-PIN verification for voids, and token revocation when a tenant is suspended. `TRUSTED_PROXIES` must contain the real upstream proxy addresses in production so forwarded HTTPS headers are trusted correctly.

The application sets `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, and `Permissions-Policy`. Production responses also set a Content Security Policy; HSTS is sent for secure requests.

### Privacy operations

- Tenant administrators can export workspace data as JSON or CSV.
- A deletion request disables the workspace and revokes its API tokens immediately. After a 30-day recovery period, a scheduled command anonymizes account identities and soft-deletes the tenant. Sales are retained for audit integrity.
- Cookie consent records essential/analytics/marketing choices, policy version, optional account/tenant references, and request IP.
- The default and demo invoices are simulated; no real payment gateway is connected.
- Legal pages and consent are implemented but are not a legal compliance certification. Have the privacy policy, retention period, and terms reviewed for the intended production operation.

## 7. Deployment, observability, and resilience

- **Container build:** `Dockerfile` uses Composer, Node, and PHP 8.3 Apache stages. The runtime installs `bcmath`, `gd`, `intl`, `pdo_mysql`, and `zip`, builds Vite assets, and caches Filament components/icons.
- **Compose:** `docker-compose.yml` runs the application and MySQL 8.4, persists MySQL and public-media volumes, and binds the app to localhost by default. It does not provide a public TLS proxy.
- **Health check:** Laravel exposes `/up`; Compose probes it with forwarded HTTPS metadata. There is no `/health` endpoint.
- **CI:** `.github/workflows/` runs migrations/seeding on SQLite, PHPUnit, Pint, the frontend build, Filament caches, and Composer advisory checks.
- **Scheduler and queue:** `routes/console.php` schedules subscription lifecycle processing hourly and deletion processing daily. Production must run Laravel's scheduler every minute and a queue worker as described in `README.md`.
- **Logging:** The example environment selects JSON logs with correlation/request and tenant context. External log shipping/alerting is not configured in the repository.
- **Backups:** `ops/backup.sh` backs up MySQL data. It does not include uploaded media. Configure encrypted off-site retention and rehearse a restore, including the media volume.
- **Storage:** The public disk is local/container-volume based in the supplied deployment. Multi-instance hosting needs shared object storage or a shared filesystem.
- **Performance:** Database indexes support common lookup and tenant/date access patterns. Uploaded images are resized to at most 1,200 px and limited to 12 megapixels before GD decoding. Vite production assets are built. No production load-test result or sub-two-second SLO is asserted.

## 8. Directory map and entry points

| Path                                                                              | Responsibility                                                                                                                                        |
| --------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| `app/Models/`                                                                     | Tenant, plan, subscription, user, catalog, sales, business-day, loyalty, shift, payment, and inventory Eloquent models.                               |
| `app/Models/Concerns/BelongsToTenant.php` and `app/Models/Scopes/TenantScope.php` | Shared-schema tenant assignment and query filtering.                                                                                                  |
| `app/Http/Controllers/`                                                           | Inertia web controllers, authentication, privacy, billing, and platform actions.                                                                      |
| `app/Http/Controllers/Api/`                                                       | Legacy sync plus versioned mobile authentication, bootstrap, PIN, shift/business-day, loyalty, sales-sync, and receipt endpoints.                     |
| `app/Http/Controllers/MobileAdminBridgeController.php`                            | Short-lived, single-use mobile-to-web admin session bridge.                                                                                           |
| `app/Http/Middleware/`                                                            | Tenant context, entitlement checks, request correlation, HTTPS, and security headers.                                                                 |
| `app/Services/`                                                                   | Entitlements, subscription lifecycle, business-day readings, PIN verification, sale tax/voiding, loyalty, audit logging, and tenant media processing. |
| `app/Filament/Resources/` and `app/Filament/Widgets/`                             | Platform-admin CRUD resources and dashboard widgets.                                                                                                  |
| `app/Providers/Filament/AdminPanelProvider.php`                                   | Filament `/admin` panel configuration and middleware.                                                                                                 |
| `resources/js/Pages/`                                                             | Inertia/Vue marketing, tenant, account, POS, and legal pages.                                                                                         |
| `resources/views/`                                                                | Blade shell and Filament modal views.                                                                                                                 |
| `routes/web.php`, `routes/api.php`, `routes/auth.php`, `routes/console.php`       | Web, API, authentication, and scheduled command entry points.                                                                                         |
| `database/migrations/`, `database/seeders/`                                       | Schema evolution and demo/production-safe seed behavior.                                                                                              |
| `../ca_pos_mobile/lib/`                                                           | Flutter Android POS: authentication, local SQLite persistence, offline PIN security, POS, operations, receipts, and admin WebView.                    |
| `../ca_pos_mobile/test/`                                                          | Flutter unit/widget tests for the mobile client.                                                                                                      |
| `backend-refactor/API_CONTRACT_V1.md`                                             | Versioned mobile endpoint schemas, auth, offline verifier, POS operations, and sync contract.                                                         |
| `docs/SHARED_SYSTEM_ARCHITECTURE.md`                                              | Shared system overview for the web app, backend, and mobile client.                                                                                   |
| `tests/Feature/`, `tests/Unit/`                                                   | Backend tenant isolation, POS sync, business-day, Filament RBAC, entitlements, authentication, and application tests.                                 |
| `Dockerfile`, `docker-compose.yml`, `.github/workflows/`, `ops/`                  | Container build, local deployment, CI, backup, and restore scripts.                                                                                   |
