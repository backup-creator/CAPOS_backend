# CA-POS Web App Contract

Status: current browser contract and cross-client alignment rules.

This document describes the Laravel/Vue web application as it is implemented
today. It is the browser-facing counterpart to the
[mobile contract](../mobile-contract/BACKEND_REFACTOR_CONTRACT.md). The two
clients share business rules and tenant data, but do not share the same
authentication or transport.

For the web runtime and request/data flow, see
[SYSTEM_ARCHITECTURE.md](./SYSTEM_ARCHITECTURE.md). The
[shared system architecture](../SHARED_SYSTEM_ARCHITECTURE.md) remains at `docs/`
because it covers both web and mobile.

## Web app documents

- [SYSTEM_ARCHITECTURE.md](./SYSTEM_ARCHITECTURE.md) - web runtime, request
  paths, tenant context, and mobile integration boundary.
- [USER_MANUAL.md](./USER_MANUAL.md) - browser workflows for business owners
  and staff.
- [OPERATIONS_AND_DEPLOYMENT.md](./OPERATIONS_AND_DEPLOYMENT.md) - local
  setup, deployment, monitoring, and recovery.

`MUST`, `MUST NOT`, and `SHOULD` state requirements for future changes. This
document records current behavior; it does not claim that every existing
endpoint already follows one standardized API envelope.

## 1. Client boundaries

| Concern                        | Web application                                                                                            | Android application                               |
| ------------------------------ | ---------------------------------------------------------------------------------------------------------- | ------------------------------------------------- |
| Main UI                        | Vue pages delivered with Inertia                                                                           | Flutter native POS                                |
| Browser/admin authentication   | Laravel `web` session                                                                                      | Sanctum personal access token                     |
| Same-origin API authentication | Session cookies through Sanctum's stateful API middleware                                                  | `Authorization: Bearer <token>`                   |
| Request protection             | Session cookie plus CSRF token for mutations                                                               | HTTPS and bearer-token authorization              |
| POS operation                  | Admin, reports, catalog, inventory, and account management; legacy browser register is disabled by default | Local-first cashiering and queued synchronization |
| API namespace                  | Existing `/api/...` and `/api/v1/...` endpoints                                                            | `/api/v1/mobile/...`                              |

Web and mobile transports MUST remain separate unless a coordinated
versioned migration explicitly changes them. The Android app MUST NOT depend
on browser cookies, Inertia page props, or browser-only routes. The browser
MUST NOT store or use the Android Sanctum token.

The mobile API's request and domain requirements are documented in
[API_CONTRACT_V1.md](../backend-refactor/API_CONTRACT_V1.md) and
[BACKEND_REFACTOR_CONTRACT.md](../mobile-contract/BACKEND_REFACTOR_CONTRACT.md).
Those documents describe mobile compatibility requirements and future
refactor expectations; check the live route/controller before assuming a
specific endpoint has already implemented every requirement.

## 2. Browser page contract

### Page visits and forms

- Browser pages are Laravel routes that return Inertia responses. Vue page
  props are supplied by the page controller and shared middleware.
- Browser mutations use Laravel web routes and session authentication. They
  MUST use Inertia's form/router patterns or a normal same-origin form so
  Laravel session validation errors and redirect behavior are preserved.
- Public registration creates a tenant administrator and sends email
  verification. A signed verification link is required before the new account
  can use verified tenant pages; login alone does not bypass this requirement.
- Login uses the browser `/login` route. Platform administrators are directed
  to `/admin`; tenant users are directed to `/pos/terminal`; tenant
  administrators use the tenant workspace.
- The authenticated user's permissions are enforced server-side. Hiding a
  control in Vue is not authorization.
- Login, registration, password reset, verification, and logout use the
  session routes in `routes/auth.php`. A browser login is not the mobile
  `/api/v1/mobile/auth/login` flow.

The shared Inertia props currently include:

| Prop                   | Current meaning                                     |
| ---------------------- | --------------------------------------------------- |
| `auth.user`            | Authenticated user, or `null`                       |
| `workspaces`           | Workspaces available to a tenant administrator      |
| `currentWorkspaceUuid` | UUID for the selected workspace                     |
| `workspaceTheme`       | Theme resolved for the selected workspace           |
| `saasStatus`           | Tenant/subscription status, or `null`               |
| `flash.upgradePrompt`  | Optional plan-entitlement prompt                    |
| `flash.categoryNotice` | Optional category notice                            |
| `isMobileWebview`      | Whether the request is from the mobile admin bridge |

Shared props are not a versioned Android payload. Page-specific props may
change with their page contract; mobile bootstrap data MUST continue to follow
the mobile contract.

### Main page routes

| Route                                                                         | Purpose                               | Access boundary                                                                         |
| ----------------------------------------------------------------------------- | ------------------------------------- | --------------------------------------------------------------------------------------- |
| `/`, `/legal/terms`, `/legal/privacy`                                         | Marketing and legal pages             | Public                                                                                  |
| `/login`, `/register`, password routes                                        | Account authentication                | Guest/session routes                                                                    |
| `/dashboard`, `/reports`                                                      | Tenant dashboard and reporting        | Authenticated, tenant context, subscription access                                      |
| `/workspaces`, `/billing`                                                     | Workspace and subscription management | Tenant administrator                                                                    |
| `/products`, `/inventory`, `/sales`, `/shifts`, `/store-settings`, `/loyalty` | Store administration and reports      | Authenticated tenant context; write permissions and entitlements are enforced per route |
| `/users`                                                                      | Tenant staff administration           | Tenant administrator                                                                    |
| `/platform/*`, `/admin/*`                                                     | Platform operations                   | Active platform administrator; Filament checks `User::canAccessPanel`                   |

The browser POS terminal is available at `/pos/terminal` by default. Set
`CAPOS_LEGACY_POS_COMPATIBILITY=false` to disable it and return `410 Gone` for
retired browser register mutations. The Android POS MUST continue to use its
native local-first workflow and the mobile sync API.

## 3. JSON requests made by the web app

The browser helper in `resources/js/lib/api.ts` uses same-origin `fetch`,
includes credentials, obtains the `XSRF-TOKEN` cookie when needed, and sends
`Accept: application/json`, `X-Requested-With`, and `X-XSRF-TOKEN`. Laravel's
`statefulApi()` middleware allows these browser requests to use the signed-in
session. The helper does not attach a bearer token.

Current browser API use includes:

| Endpoint                                                          | Purpose                                         | Current response shape                                                  |
| ----------------------------------------------------------------- | ----------------------------------------------- | ----------------------------------------------------------------------- |
| `GET /api/v1/plans`                                               | Public plan definitions                         | `{ "plans": [...] }`                                                    |
| `GET /api/v1/tenant/usage`                                        | Plan, subscription, usage, and effective limits | Top-level `plan`, `subscription`, `usage`, and `limits`                 |
| `GET /api/v1/billing/invoices`                                    | Account invoices                                | Top-level `invoices`                                                    |
| `POST /api/v1/billing/checkout` and `/store-addons/checkout`      | Create sandbox invoices                         | Top-level `invoice` and checkout metadata                               |
| `POST /api/v1/billing/checkout/simulate`, `/downgrade`, `/cancel` | Sandbox payment and subscription actions        | Endpoint-specific top-level fields                                      |
| `GET /api/reports/cloud-hq`                                       | Selected business report                        | `{ "data": { "summary": ..., "next_cursor": ... }, "request_id": ... }` |
| `GET /api/reports/cloud-hq/portfolio`                             | Account-wide report                             | `{ "data": { "portfolio": ... }, "request_id": ... }`                   |
| `/api/csv/inventory/*`, `/api/csv/sales/export`                   | CSV import/export                               | JSON preview/commit responses or file downloads                         |
| `GET /api/shifts/{uuid}/summary`                                  | Shift report                                    | JSON report response                                                    |
| `/api/v1/platform/tenants*`                                       | Platform tenant administration                  | Platform-admin-only JSON                                                |

The list is a map of current browser usage, not an exhaustive public API
catalog. Route authorization and plan entitlements remain authoritative even
when the UI has already hidden an action.

### Response and error behavior

There is no single response envelope across the current web APIs. Some
endpoints return a `data` object, while billing and usage endpoints return
their resource fields at the top level. Validation errors generally follow
Laravel's JSON validation shape (`message` and `errors`); domain errors may
use a nested `error` object. A client MUST check the HTTP status and handle
the endpoint's documented shape; it MUST NOT infer a universal envelope from
another endpoint.

The server generates a UUID request ID when `X-Request-Id` is absent or
invalid, and echoes it in the `X-Request-Id` response header. The web
`apiFetch` helper currently does not generate a request ID. Some JSON
controllers also include `request_id` in the response body only when the
request supplied that header. Do not rely on the body field being present.

Before normalizing response envelopes, error codes, or request-ID behavior,
update this contract, browser clients, and mobile API documentation together.
Do not silently reshape an existing endpoint that has an active client.

## 4. Authentication, workspace, and store scope

### Authentication

- Web page routes use Laravel's session guard. Login establishes a session;
  logout invalidates it.
- New tenant registrations must verify their email before using routes behind
  the `verified` middleware. Verification links are signed and rate-limited;
  resend is available to the authenticated user.
- The Filament panel uses the web guard at `/admin`. Only an active
  `platform_admin` may access it; tenant administrators and staff use `/login`
  for the tenant app and MUST NOT be granted Filament access.
- The legacy `/platform/*` interface is separately guarded by the
  `platform.admin` middleware. Both platform surfaces enforce authorization
  server-side.
- Browser JSON calls use the same-origin session through Sanctum's
  stateful API middleware and must include CSRF protection for mutations.
- Native mobile requests use the mobile API and a Sanctum bearer token as
  described in the mobile contract.
- Platform administrators, tenant administrators, and tenant users are
  distinct authorization roles. Route middleware and server-side policies
  decide access.

### Workspace selection

The web app stores the selected workspace's **tenant UUID** in the session as
`active_workspace_uuid`. `POST /workspaces/switch` accepts
`workspace_uuid` and an optional local `return_to` path; the server verifies
that the user may access that workspace before changing session state.

For tenant-context API requests, the server resolves scope from an authorized
`X-Workspace-UUID` header or `workspace_uuid` input first, then the active
browser session. Where supported, `store_uuid` can resolve a store's owning
workspace. The server verifies ownership and active status; a client-provided
UUID is never proof of access.

The **workspace UUID** identifies a business tenant. A **store UUID**
identifies a store location. They are different identifiers and MUST NOT be
substituted for each other. The Android client should use the store/workspace
identifiers defined by its mobile endpoint rather than copying the browser
session key.

An account's workspace/location limits and access to another workspace are
server-owned. Clients MUST display returned usage/limits and MUST NOT
calculate authorization or create a workspace/store based solely on a local
counter.

## 5. Shared domain and data rules

The web UI and Android client MUST observe the same server-side ownership,
subscription, and business rules. Vue and Flutter are presentation/transport
clients, not sources of truth for authorization or persisted totals.

- Use the Laravel domain services and route validation for workspace/store
  access, subscription limits, inventory changes, and account operations.
- Transactional money fields in the mobile/reporting contract use integer
  centavos. The web UI formats centavos for display; catalog
  `selling_price`/`cost_price` fields remain a legacy peso-decimal boundary
  unless a versioned migration explicitly changes them.
- Quantities may be fractional. Do not convert money to floating-point
  arithmetic for transaction totals.
- Net sales, refunds, voids, physical drawer cash, loyalty, and tax snapshots
  retain the definitions and field compatibility rules in the mobile
  backend-refactor contract. Web reports MUST NOT redefine those concepts.
- Catalog data remains isolated by workspace. Account-wide portfolio reports
  are an explicit aggregate and do not make one workspace's catalog available
  to another.
- Raw PINs, bearer tokens, and token-bearing bridge URLs MUST NOT be stored
  in page props, logs, or analytics. Mobile admin access uses the short-lived
  allowlisted bridge flow, not a Sanctum token passed into a WebView.

## 6. Cross-client change process

For a change affecting both clients:

1. Define the shared domain behavior and identifiers before changing either
   client.
2. Keep the web session transport and mobile bearer transport distinct unless
   a versioned migration says otherwise.
3. Make the server enforce authorization, tenant scope, and plan limits.
4. Prefer additive fields and stable enum/identifier meanings. A breaking
   mobile wire change requires an explicit API version and a migration plan.
5. Update the relevant web and mobile contract documents, then update both
   clients and focused server/client tests.
6. Record current implementation gaps instead of describing a planned
   endpoint or response shape as already shipped.

Current alignment gaps to keep visible:

- The web JSON API does not have one envelope or one error shape.
- Some web API paths are versioned (`/api/v1/...`) and others are not.
- The web API helper does not send `X-API-Version` or `X-Request-Id`.
- The Android API is separately namespaced under `/api/v1/mobile` and has its
  own authentication, bootstrap, offline queue, and synchronization rules.

These are documentation of the current state, not permission to introduce
incompatible behavior. Standardizing them is a coordinated API/client change.
