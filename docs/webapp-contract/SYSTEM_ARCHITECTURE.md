# CA-POS Web App Architecture

This document focuses on the browser application and its server boundary.
The [web app contract](./README.md) defines client-visible behavior. The
[shared system architecture](../SHARED_SYSTEM_ARCHITECTURE.md) remains the overview
for both Laravel and Flutter.

## 1. Runtime

CA-POS is a Laravel application with a Vue 3/Inertia browser client. Laravel
serves both the HTML shell and the page data; the browser is not a separately
deployed SPA. Vite builds the client assets.

The browser surface includes:

- Public marketing and legal pages.
- Session-authenticated tenant pages for dashboards, reports, catalog,
  inventory, sales, shifts, settings, staff, workspaces, and billing.
- A platform administration surface, including the Inertia `/platform`
  routes and the platform-admin Filament panel at `/admin`.
- Same-origin JSON calls for reports, billing, CSV import/export, and platform
  administration.

MySQL is the production/container database configuration. SQLite is used by
local development and automated tests. Both use a shared-schema tenant model;
the application does not create a database per business.

## 2. Request paths

### Inertia page requests and form submissions

```text
Browser
  -> Laravel web route
  -> session, CSRF, security, and request-context middleware
  -> authentication / tenant / role / subscription checks
  -> controller and domain services
  -> tenant-scoped database operations
  -> Inertia page props, redirect, or validation errors
```

Web routes are declared in `routes/web.php`, with session authentication
routes in `routes/auth.php` and account settings in `routes/settings.php`.
`HandleInertiaRequests` shares the current user, workspace selection, SaaS
status, flash prompts, and mobile-WebView state with Vue pages. Controllers
provide additional page-specific props.

Inertia visits preserve the web session. Validation failures are returned
through Laravel's web redirect/error-bag behavior, not the mobile JSON
contract.

### Same-origin JSON calls

```text
Vue page
  -> apiFetch()
  -> same-origin /api/... route with session cookie and CSRF header
  -> auth:sanctum and endpoint-specific tenant/role/plan middleware
  -> API controller and domain services
  -> endpoint-specific JSON or file response
```

`bootstrap/app.php` enables Sanctum's stateful API middleware. The
`resources/js/lib/api.ts` helper initializes the XSRF cookie when needed and
sends same-origin credentials. It does not attach a bearer token. Current
response shapes and known inconsistencies are listed in the web app contract.

The native client follows a different path through `/api/v1/mobile/*`, using
its own bootstrap and offline-sync contract. Do not route native POS
transactions through Inertia pages or browser-only session state.

## 3. Tenant and workspace resolution

Tenant data lives in a shared database. Tenant-owned models and services use
`TenantContext` and tenant scopes to keep reads and writes within the
authorized tenant.

An account may own a root tenant and additional workspace tenant records.
`TenantWorkspaceService` resolves the root account, validates workspace
membership, and creates workspaces. `SetTenantContext` establishes the
workspace context for a request using an authorized workspace UUID, the
active browser session, or a store UUID where supported.

Important identity distinctions:

- `tenant_id` is the database key for tenant-owned records.
- A workspace UUID identifies a business tenant/workspace.
- A store UUID identifies a store location belonging to a tenant.
- The browser stores its selected workspace UUID in the session as
  `active_workspace_uuid`; switching workspaces is a server-validated
  operation.

The client may request a workspace or store scope, but the backend verifies
that the authenticated user is authorized for it. Tenant status, subscription
access, role checks, and plan entitlements are enforced server-side.

## 4. Route surfaces

| Surface                 | Route families                                                                                                    | Responsibility                                                                |
| ----------------------- | ----------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------- |
| Public web              | `/`, `/legal/*`, `/login`, `/register`, password routes                                                           | Marketing, legal content, and account entry                                   |
| Tenant Inertia pages    | `/dashboard`, `/reports`, `/products`, `/inventory`, `/sales`, `/shifts`, `/store-settings`, `/loyalty`, `/users` | Tenant operations and administration                                          |
| Account management      | `/workspaces`, `/billing`, `/settings/*`, `/account/*`                                                            | Workspace selection, SaaS account, profile, security, and privacy             |
| Platform administration | `/platform/*`, `/admin/*`                                                                                         | Cross-tenant administration, restricted to platform administrators            |
| Browser JSON            | `/api/reports/*`, `/api/csv/*`, `/api/v1/billing/*`, `/api/v1/tenant/*`, `/api/v1/platform/*`                     | Data loading and mutations used by selected Vue pages                         |
| Mobile API              | `/api/v1/mobile/*`                                                                                                | Native authentication, bootstrap, POS operations, and offline synchronization |

The browser live-register routes are not a supported write surface. `/pos`
redirects to the dashboard, `/pos/terminal` is disabled unless legacy
compatibility is explicitly enabled, and retired browser register mutations
return `410 Gone`. Administrative views such as Products, Inventory, Sales,
and Reports remain available according to their route permissions.

## 5. Application and data boundaries

- Laravel controllers validate requests and call application/domain services;
  Vue pages do not access the database directly.
- Tenant and store ownership is checked on the server even when the browser
  supplies a workspace or store identifier.
- Catalogs remain isolated by workspace. Portfolio reporting is an explicit
  aggregation, not cross-workspace catalog access.
- Plan quotas and effective limits are calculated by backend services. The
  browser displays returned usage and limits but cannot grant capacity.
- Browser reports and Android synchronization must retain the shared
  centavo, refund, void, drawer, loyalty, and tax meanings in the mobile
  backend-refactor contract.
- Product catalog `selling_price` and `cost_price` remain peso-decimal
  boundary fields. Transactional totals and analytics use integer centavos;
  any migration of catalog wire fields requires coordinated versioning.

## 6. Mobile admin bridge

The mobile app may open selected tenant administration pages in a WebView.
The mobile client requests a short-lived bridge link after PIN authorization.
The browser consumes the one-time link to establish a normal web session.
The Sanctum bearer token is not passed to the WebView, and bridge targets are
allowlisted same-origin paths.

This bridge grants access to the web administration surface; it does not
replace mobile POS APIs, offline authentication, or local cashier workflows.

## 7. Source map

| Path                                                       | Responsibility                                                            |
| ---------------------------------------------------------- | ------------------------------------------------------------------------- |
| `bootstrap/app.php`                                        | Route registration, middleware aliases, stateful API, exception rendering |
| `routes/web.php`, `routes/auth.php`, `routes/settings.php` | Browser and session routes                                                |
| `routes/api.php`                                           | Browser JSON APIs and separate mobile API routes                          |
| `app/Http/Middleware/HandleInertiaRequests.php`            | Shared Inertia page props                                                 |
| `app/Http/Middleware/SetTenantContext.php`                 | Tenant/workspace resolution and context                                   |
| `app/Services/TenantWorkspaceService.php`                  | Root-account and workspace membership rules                               |
| `resources/js/lib/api.ts`                                  | Same-origin JSON fetch and CSRF handling                                  |
| `resources/js/pages/`                                      | Inertia/Vue pages                                                         |
| `app/Http/Controllers/`                                    | Browser page controllers and actions                                      |
| `app/Http/Controllers/Api/`                                | JSON API controllers                                                      |
| `app/Services/`                                            | Shared domain logic and business services                                 |
| `docs/mobile-contract/`                                    | Flutter client manual, architecture, and compatibility requirements       |
