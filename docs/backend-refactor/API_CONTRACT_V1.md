# API Contract V1

Status: **Implemented V1 wire reference.** This document describes the live
backend's top-level response shapes and headers. Accounting and synchronization
requirements below are compatibility guidance; a field shown in a sample is
not necessarily required by every legacy payload.

## 1. Implemented V1 headers and response shapes

Mobile JSON requests use:

```http
Accept: application/json
Content-Type: application/json
Authorization: Bearer <sanctum-token>
```

`Authorization` is required on protected endpoints and omitted for login.
`X-Request-Id` is optional. The backend generates a UUID when it is missing or
invalid and echoes the resolved value in the `X-Request-Id` response header.
The request ID is not added to the JSON body. V1 does not require or interpret
`X-API-Version`.

V1 does not have one shared response envelope. Login, bootstrap, and sales
sync return their documented fields at the top level; refund, petty-cash, and
points sync currently place `summary` and `results` under a top-level `data`
key, without a `request_id`. Other endpoints use their own top-level fields.
Laravel validation errors use the framework's
`{ "message": "...", "errors": {...} }` shape. Authentication, authorization,
quota, and partial-sync errors may also be endpoint-specific; clients must
check the HTTP status and endpoint response.

### V1 mobile event sync and connectivity

Completed sales are the only mobile events supported by the V1 offline queue.
The client persists sales locally and sends them to
`POST /api/v1/mobile/sales/sync` when a connection is available. Refunds
(`POST /api/v1/mobile/refunds/sync`), petty cash
(`POST /api/v1/mobile/drawer/petty-cash/sync`), and points loyalty
(`POST /api/v1/mobile/loyalty/points/sync`) are online-only in V1 and require
an active internet connection when the operation is performed. V1 does not
provide an offline queue or later replay guarantee for these event types.

All sync routes require Sanctum authentication and validate each selected
`store_uuid` against the authenticated user's authorized stores. Invalid
request shapes return JSON validation errors; item-level rejections follow the
endpoint-specific partial-sync response documented below.

Mobile Cloud identity is consistent across login, `/auth/me`, and bootstrap.
It includes `stores[]` (`store_uuid`, `name`), `entitlements.plan`
(`id`, `name`, `slug`, SaaS `code`), `entitlements.features`,
`entitlements.limits`, the three separate module lists, and a top-level
`subscription` object (`status`, `cancel_at_period_end`, `trial_ends_at`,
`current_period_end`, `grace_period_ends_at`). `store_settings` includes
`allow_negative_stock`, `require_pin_for_line_void`, `vat_registered`,
`vat_rate`, `payment_config`, and `updated_at`; bootstrap adds selected
`store_uuid` and `tax_regime`. Receipt identity uses
`receipt_settings.receipt_tin` and `receipt_settings.receipt_header_note`.

`StoreSetting.vat_registered` and `vat_rate` are authoritative in bootstrap:
`tax_regime` is `VAT_REGISTERED` when registration is enabled and `NON_VAT`
otherwise. Cloud clients resolve entitlements from this persisted SaaS
payload. Signed `CAPOS1` license verification is restricted to Standalone
mode and must not overwrite Cloud entitlements.

Authenticated POS/workspace mutations and settings enforce subscription
usability. Login/logout remain available. `POST /api/v1/mobile/sales/sync`
deliberately omits `subscription.access` so queued sales can replay when
billing is unusable; normal API usage and plan quotas still apply. Cloud
clients retain each queued sale's originating `store_uuid`; a per-sale UUID
takes precedence over the optional top-level default.

The implemented mobile routes are `POST /auth/login`, `POST /auth/logout`,
`GET /auth/me`, `GET /bootstrap`, `PATCH /store-settings`,
`POST /admin-bridge-token`, `POST /pin/verify`,
`GET /business-day/current`, `POST /business-day/start`,
`POST /business-day/reopen`, `GET /business-day/z-reading-preview`,
`POST /business-day/end`, `POST /shifts/start`,
`GET /shifts/current/x-reading`, `POST /shifts/end`,
`GET|POST /loyalty/customers`, `POST /sales/sync`,
`GET /sales/{sale}/receipt`, `POST /refunds/sync`,
`POST /drawer/petty-cash/sync`, and `POST /loyalty/points/sync`.

## 2. Authentication

### `POST /api/v1/mobile/auth/login`

Request:

```json
{
    "email": "store.admin@example.test",
    "password": "secret",
    "device_name": "cashier-tablet-01"
}
```

`200`:

```json
{
    "token": "<sanctum-token>",
    "user": {
        "id": 42,
        "name": "Store Owner",
        "email": "store.admin@example.test",
        "role": "tenant_admin"
    },
    "stores": [{"store_uuid": "550e8400-e29b-41d4-a716-446655440000", "name": "Example Store"}],
    "tenant": {
        "id": 7,
        "uuid": "550e8400-e29b-41d4-a716-446655440000",
        "name": "Example Store",
        "slug": "example-store",
        "status": "active",
        "store_archetype": "retail"
    },
    "entitlements": {
        "plan": {
            "id": 3,
            "name": "Premium",
            "slug": "premium",
            "code": "cloud_premium"
        },
        "features": {},
        "limits": {},
        "available_modules": ["retail", "cafe", "restaurant"],
        "enabled_modules": ["retail", "cafe"],
        "archetype_modules": ["retail"]
    },
    "subscription": {
        "status": "trialing",
        "cancel_at_period_end": false,
        "trial_ends_at": "2026-12-27T00:00:00+00:00",
        "current_period_end": "2027-01-13T00:00:00+00:00",
        "grace_period_ends_at": null
    },
    "store_settings": {
        "allow_negative_stock": true,
        "require_pin_for_line_void": false,
        "vat_registered": true,
        "vat_rate": "12.00",
        "payment_config": {"cash": {"enabled": true}},
        "updated_at": "2026-12-13T00:00:00+00:00"
    },
    "receipt_settings": {}
}
```

The live login response returns a top-level `token` and the identity fields
shown above. It does not return `token_type`, `expires_in`, or a generic
`request_id`. Invalid credentials use Laravel's validation error response
with HTTP 422.

### `POST /api/v1/mobile/auth/logout`

Requires bearer authentication.

Request: `{}`.

`200`:

```json
{
    "message": "Logged out."
}
```

### `GET /api/v1/mobile/auth/me`

`200`:

```json
{
    "user": {
        "id": 42,
        "name": "Store Owner",
        "email": "store.admin@example.test",
        "role": "tenant_admin"
    },
    "tenant": {},
    "stores": [],
    "entitlements": {
        "plan": {
            "id": 3,
            "name": "Premium",
            "slug": "premium",
            "code": "cloud_premium"
        },
        "features": {},
        "limits": {},
        "available_modules": ["retail", "cafe", "restaurant"],
        "enabled_modules": ["retail", "cafe"],
        "archetype_modules": ["retail"]
    },
    "subscription": {
        "status": "trialing",
        "cancel_at_period_end": false,
        "trial_ends_at": "2026-12-27T00:00:00+00:00",
        "current_period_end": "2027-01-13T00:00:00+00:00",
        "grace_period_ends_at": null
    },
    "store_settings": {
        "allow_negative_stock": true,
        "require_pin_for_line_void": false,
        "vat_registered": true,
        "vat_rate": "12.00",
        "payment_config": {"cash": {"enabled": true}},
        "updated_at": "2026-12-13T00:00:00+00:00"
    },
    "receipt_settings": {
        "receipt_tin": null,
        "receipt_header_note": null
    }
}
```

## 3. Bootstrap

### `GET /api/v1/mobile/bootstrap`

Returns top-level bootstrap fields consumed by `PosDatabase.hydrate`, including
`tenant`, `entitlements`, `store_settings`, `stores`, `receipt_settings`,
`categories`, `products`, `staff`, `loyalty_program`, `loyalty_customers`,
`business_day`, `current_shift`, `latest_z_reading`, and `synced_at`. The live
backend accepts an optional `store_uuid` query parameter. It resolves the
store automatically only when the authenticated user has exactly one
authorized store. With multiple authorized stores, omission returns HTTP 422
with a `store_uuid` validation error. Supplied UUIDs must belong to a store
authorized for that user; invalid or unassigned UUIDs also return HTTP 422.
The offline license's local Store ID is a separate client-side identifier and
must not be sent in place of this server `store_uuid`.

Request:

```http
GET /api/v1/mobile/bootstrap?store_uuid=550e8400-e29b-41d4-a716-446655440000
```

Schema:

```json
{
    "tenant": {},
    "entitlements": {
        "plan": {
            "id": 3,
            "name": "Premium",
            "slug": "premium",
            "code": "cloud_premium"
        },
        "features": {},
        "limits": {},
        "available_modules": ["retail", "cafe", "restaurant"],
        "enabled_modules": ["retail", "cafe"],
        "archetype_modules": ["retail"]
    },
    "subscription": {
        "status": "trialing",
        "cancel_at_period_end": false,
        "trial_ends_at": "2026-12-27T00:00:00+00:00",
        "current_period_end": "2027-01-13T00:00:00+00:00",
        "grace_period_ends_at": null
    },
    "receipt_settings": {},
    "store_settings": {
        "allow_negative_stock": false,
        "require_pin_for_line_void": true,
        "vat_registered": true,
        "vat_rate": "12.00",
        "tax_regime": "VAT_REGISTERED",
        "payment_config": {
            "cash": {"enabled": true},
            "gcash": {"enabled": false}
        },
        "updated_at": "2026-12-13T00:00:00+00:00",
        "store_uuid": "550e8400-e29b-41d4-a716-446655440000"
    },
    "stores": [],
    "categories": [],
    "products": [],
    "staff": [],
    "loyalty_program": null,
    "loyalty_customers": [],
    "business_day": null,
    "current_shift": null,
    "latest_z_reading": null,
    "synced_at": "2026-12-13T00:00:00Z"
}
```

Server-owned records must include stable integer or UUID identifiers. Local BLOB fields `store_logo_blob`, `gcash_qr_blob`, `maya_qr_blob`, and local printer/UI preferences are not replacement fields; bootstrap must preserve terminal-local values.

The bootstrap response includes the latest authorized `stores` list so clients
can replace their cached list after each successful refresh. SaaS entitlement
data is authoritative in Cloud mode; Standalone mode alone uses signed
`CAPOS1` licenses. Neither mode may overwrite the other's entitlement source.

### `PATCH /api/v1/mobile/store-settings`

Requires a valid bearer token, an authorized `store_uuid`, and the current
`store_settings.updated_at` value from bootstrap. The settings are workspace-wide;
the UUID is used to authorize the selected branch, not to create branch-specific
settings. A stale precondition returns `409 Conflict` and the client should
refresh bootstrap before retrying.

Owners (`tenant_admin`) may update workspace identity, receipt settings,
payment-method enabled flags, business `store_mode`, VAT controls, and the two
POS controls below. Managers may update only `allow_negative_stock` and
`require_pin_for_line_void`; other roles receive `403 Forbidden`.

```json
{
    "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
    "updated_at": "2026-12-13T00:00:00+00:00",
    "store_name": "Candera Store",
    "store_mode": "retail",
    "receipt_paper_width": "58mm",
    "payment_config": {
        "cash": {"enabled": true},
        "gcash": {"enabled": false}
    }
}
```

Success returns the canonical `store_settings` object with its new
`updated_at`. When another update has won the race, the response is:

```json
{
    "message": "Workspace settings have changed. Refresh the settings and review the latest values before saving again.",
    "current_updated_at": "2026-12-13T00:00:01+00:00"
}
```

Settings updates enforce subscription usability and return `422` with a
`subscription` validation error when access is paused. Cloud clients must not
queue workspace settings while offline. Terminal-local
printer and POS appearance preferences remain local and are preserved by
bootstrap hydration.

`StoreSetting.vat_registered` and `vat_rate` are the authoritative mobile VAT
values. Bootstrap derives `store_settings.tax_regime` from
`vat_registered`, so changing VAT settings round-trips without falling back to
the Store model's stale tax regime. Receipt settings use the canonical
`receipt_tin` and `receipt_header_note` keys; clients must retain these when
saving unrelated settings.

## 4. PIN and admin bridge

### `POST /api/v1/mobile/pin/verify`

Request:

```json
{
    "pin": "123456",
    "user_id": 42
}
```

`200`:

```json
{
    "matches": [
        {
            "user": {
                "id": 42,
                "name": "Store Owner",
                "role": "tenant_admin"
            },
            "offline_verifier": {
                "salt": "<hex-salt>",
                "hash": "<sha256-hash>"
            }
        }
    ]
}
```

Raw PINs are never returned, persisted, or logged.

### `POST /api/v1/mobile/admin-bridge-token`

Request:

```json
{
    "pin": "123456",
    "target": "/products"
}
```

Allowed targets:

- `/dashboard`
- `/products`
- `/inventory`
- `/sales`
- `/reports`
- `/settings`

`200`:

```json
{
    "bridge_url": "https://hq.example.test/mobile-bridge/login?token=<short-lived-random-token>",
    "expires_in": 60
}
```

The live URL uses the configured HQ origin, expires after 60 seconds, and is
consumed once. The request currently accepts `pin` and an optional allowlisted
`target`; `store_uuid` is not part of the live request contract.

## 5. Business day and shift endpoints

### `POST /api/v1/mobile/business-day/start`

```json
{
    "pin": "123456",
    "notes": null
}
```

`store_uuid` may be supplied in the request body. It may be omitted only when
the user has exactly one authorized store. `201` returns the existing
top-level `business_day` object, including its selected store's `store_uuid`.
Business days are store-scoped: each store may open and close its own day on
the same date, and Z-Reading numbers are sequenced independently per store.

An already-open business day for the selected store, a business date already
used by that store, or an invalid/missing required store selection returns a
Laravel validation response (`422`).

### `GET /api/v1/mobile/business-day/current`

Accepts `store_uuid` as a query parameter and uses the same authorized-store
selection rules as bootstrap. Returns the existing top-level `business_day`,
`latest_z_reading`, `business_date_today`, and `generated_at` fields, scoped
to that store.

### `GET /api/v1/mobile/business-day/z-reading-preview`

Accepts `store_uuid` as a query parameter and returns the existing top-level
`business_day`, `can_close`, `open_shifts_count`, and `message` fields for
that store.

### `POST /api/v1/mobile/business-day/end`

```json
{
    "pin": "123456",
    "notes": "Closed with counted cash",
    "store_uuid": "550e8400-e29b-41d4-a716-446655440000"
}
```

`store_uuid` may be supplied in the request body and is required when the
user has multiple authorized stores. `200` returns the existing top-level
`business_day`, `latest_z_reading`, `business_date_today`, and `closed_by`
fields. Open shifts prevent close with a Laravel validation response (`422`).

### `POST /api/v1/mobile/business-day/reopen`

Request:

```json
{
    "pin": "123456",
    "reason": "Correction required",
    "store_uuid": "550e8400-e29b-41d4-a716-446655440000"
}
```

`200` returns top-level `business_day`, `latest_z_reading`,
`business_date_today`, and `reopened_by`, scoped to the selected store.
`store_uuid` follows the same request selection rules.

### `POST /api/v1/mobile/shifts/start`

```json
{
    "uuid": "b2a9f35e-7c00-4e8a-bbf2-7fe2f6d52f31",
    "pin": "111111",
    "cashier_id": 42,
    "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
    "opening_cash": 250.0,
    "device_name": "register-01"
}
```

`store_uuid`, `cashier_id`, and `device_name` are optional. If `store_uuid` is
omitted, the backend resolves the sole authorized store or returns HTTP 422
when the user has multiple authorized stores. `opening_cash` is the legacy
peso-decimal field. `201` returns a top-level `shift` object.

### `GET /api/v1/mobile/shifts/current/x-reading`

An optional `shift_uuid` and `store_uuid` may be supplied. Returns top-level
`reading`, `shift`, `totals`, and `generated_at`, scoped to the selected store.

### `POST /api/v1/mobile/shifts/end`

```json
{
    "shift_uuid": "b2a9f35e-7c00-4e8a-bbf2-7fe2f6d52f31",
    "pin": "111111",
    "actual_cash": 1400.0
}
```

`user_id` is optional. `actual_cash` is a legacy peso-decimal field. The
response has top-level `shift`, `cash_variance`, and
`digital_payment_total`; closing persists an immutable Z snapshot.

## 6. Loyalty stamp and points APIs

### `GET /api/v1/mobile/loyalty/customers`

Query `search` to filter customers. The response has a top-level `customers`
array.

### `POST /api/v1/mobile/loyalty/customers`

```json
{
    "name": "Member",
    "phone": "09171234567",
    "privacy_consent": true
}
```

`201` for a new customer or `200` for an existing customer returns a top-level
`customer` object.

`POST /api/v1/mobile/loyalty/points/sync` is implemented. Its response is
`{ "data": { "summary": {...}, "results": [...] } }` (without `request_id`).
Points sync must not mutate stamp balances.

## 7. Batch sale sync

### `POST /api/v1/mobile/sales/sync`

Request body:

```json
{
    "sales": [
        {
            "client_sale_id": "client-generated-uuid-v4",
            "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
            "shift_uuid": "b2a9f35e-7c00-4e8a-bbf2-7fe2f6d52f31",
            "order_number": "SERVER-OR-CLIENT-RECEIPT-NUMBER",
            "status": "COMPLETED",
            "tax_regime": "VAT_REGISTERED",
            "gross_centavos": 13600,
            "line_discount_centavos": 0,
            "allocated_cart_discount_centavos": 0,
            "sc_pwd_discount_centavos": 2000,
            "vat_exempt_centavos": 8000,
            "vat_amount_centavos": 600,
            "net_centavos": 13600,
            "sc_pwd_id": "SC-001",
            "sc_pwd_name": "Juan Dela Cruz",
            "discount_authorized_by_user_id": "42",
            "discount_authorized_by_role": "tenant_admin",
            "discount_reason": "Senior citizen discount",
            "sold_at": "2026-12-11T01:00:00Z",
            "offline_queued": true,
            "sale_items": [
                {
                    "id": "line-uuid",
                    "line_index": 0,
                    "product_id": "100",
                    "variant_id": null,
                    "is_open_price": false,
                    "quantity": "1.0000",
                    "gross_centavos": 11200,
                    "line_discount_centavos": 0,
                    "allocated_cart_discount_centavos": 0,
                    "sc_pwd_discount_centavos": 2000,
                    "vat_exempt_centavos": 8000,
                    "vat_amount_centavos": 0,
                    "net_centavos": 9200,
                    "unit_cost_centavos": 3500,
                    "is_sc_pwd_eligible": true,
                    "tax_category": "standard",
                    "json": {}
                }
            ],
            "payments": [
                {
                    "id": "payment-uuid-cash",
                    "tender_method": "CASH",
                    "tendered_centavos": 10000,
                    "applied_centavos": 8000,
                    "change_centavos": 2000
                },
                {
                    "id": "payment-uuid-gcash",
                    "tender_method": "GCASH",
                    "tendered_centavos": 5600,
                    "applied_centavos": 5600,
                    "change_centavos": 0
                }
            ]
        }
    ]
}
```

Raw legacy decimal fields may remain only in a versioned compatibility adapter. V1 terminal contract accepts both centavo fields and documented legacy catalog fields; transactional money fields are always returned in centavos.

Partial-batch response:

```json
{
    "sales": [],
    "errors": [],
    "synced_uuids": [],
    "summary": {
        "accepted": 1,
        "already_synced": 0,
        "accepted_updated": 0,
        "rejected": 1
    },
    "results": [
        {
            "client_sale_id": "sale-a",
            "outcome": "ALREADY_SYNCED",
            "server_sale_id": "server-sale-a",
            "receipt": {}
        },
        {
            "client_sale_id": "sale-b",
            "outcome": "VALIDATION_ERROR",
            "code": "VALIDATION_ERROR",
            "message": "The sale contains invalid data."
        }
    ]
}
```

The live sales-sync response uses top-level `sales`, `errors`,
`synced_uuids`, `summary`, and `results`. It returns HTTP `207` when one or
more items are rejected; there is no generic `data` or `request_id` wrapper.
An optional top-level `store_uuid` supplies the default store for sales that
do not include their own `store_uuid`. Any supplied top-level or per-sale UUID
must identify a store authorized for the authenticated user. When a sale has
no per-sale or top-level store UUID, the user must have exactly one authorized
store; multiple-store accounts receive HTTP 422 and must identify the store.
The selected store must also match the sale's shift.

### Void sync

A void is submitted as a completed-sale replay with `status: "VOIDED"` plus:

```json
{
    "void_reason": "Wrong item",
    "void_authorized_by_user_id": "42",
    "void_authorized_by_role": "tenant_admin",
    "manager_pin": "123456"
}
```

The PIN key is sanitized before logging/persistence. State transition `COMPLETED -> VOIDED` requires same original shift and valid authorizer. Only payment `applied_centavos` is reversed. `change_centavos` does not enter the cash reversal.

## 8. Refund sync

### `POST /api/v1/mobile/refunds/sync`

```json
{
    "refunds": [
        {
            "id": "refund-uuid",
            "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
            "original_sale_id": "server-sale-a",
            "refund_shift_id": "refund-shift-uuid",
            "total_refund_centavos": 2500,
            "reason": "Customer return",
            "authorized_by_user_id": "42",
            "authorized_by_role": "tenant_admin",
            "refund_items": [
                {
                    "sale_item_id": "line-uuid",
                    "product_id": "100",
                    "variant_id": null,
                    "quantity": "0.5000",
                    "refund_amount_centavos": 2500,
                    "stock_disposition": "RESTOCK",
                    "is_open_price": false
                }
            ],
            "settlements": [
                {
                    "id": "settlement-uuid",
                    "refund_method": "CASH",
                    "amount_centavos": 2500,
                    "settlement_state": "PENDING"
                }
            ]
        }
    ]
}
```

`settlement_state: CONFIRMED` may be used in a subsequent confirmation payload. Net Sales deducts the refund at refund creation regardless of pending payout. Only `CASH + CONFIRMED` writes `REFUND_CASH_OUT`.

### Settlement confirmation

```json
{
    "settlements": [
        {
            "id": "settlement-uuid",
            "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
            "refund_id": "refund-uuid",
            "refund_method": "GCASH",
            "amount_centavos": 2500,
            "settlement_state": "CONFIRMED"
        }
    ]
}
```

Only `PENDING -> CONFIRMED` is accepted; amount, refund ID, and method are immutable.

## 9. Petty cash sync

### `POST /api/v1/mobile/drawer/petty-cash/sync`

```json
{
    "movements": [
        {
            "id": "petty-cash-uuid",
            "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
            "shift_id": "shift-uuid",
            "movement_type": "PETTY_CASH_OUT",
            "amount_centavos": 500,
            "source_type": "PETTY_CASH",
            "source_id": "petty-cash-uuid",
            "authorized_by_user_id": "42",
            "authorized_by_role": "tenant_admin",
            "reason": "Ice delivery",
            "created_at": "2026-12-11T01:00:00Z"
        }
    ]
}
```

Movement type/out sign:

- `PETTY_CASH_IN`: positive
- `PETTY_CASH_OUT`: negative

Event key is `petty_cash:{normalizedPettyCashId}:in` or `petty_cash:{normalizedPettyCashId}:out`.

## 10. Points loyalty sync

### `POST /api/v1/mobile/loyalty/points/sync`

```json
{
    "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
    "transactions": [
        {
            "event_key": "sale:client-sale-a:loyalty:earn",
            "customer_id": "customer-uuid",
            "sale_id": "server-sale-a",
            "refund_id": null,
            "transaction_type": "EARN",
            "points_delta": 10,
            "balance_after": 25,
            "authorized_by_user_id": "42",
            "authorized_by_role": "tenant_admin",
            "reason": "Purchase points"
        }
    ]
}
```

Stamp loyalty and points loyalty are separate. Points sync never writes `customers.stamps_balance`.

## 11. Reporting and pagination (planned; no mobile V1 report route)

The mobile API currently has no reporting endpoint. These filters and the
response below are a future compatibility target, not a live V1 response.

Allowed store filters:

- `store_uuid` optional for tenant-wide reporting
- `from` ISO 8601/`YYYY-MM-DD`
- `to` ISO 8601/`YYYY-MM-DD`
- `cursor` opaque cursor for keyset pagination
- `page` and `per_page` only for explicitly page-based reports
- `per_page` range `1..100`

Planned report response:

```json
{
    "rows": [],
    "summary": {
        "net_sales_centavos": 0,
        "completed_sales_centavos": 0,
        "refunds_centavos": 0,
        "voided_sales_centavos": 0,
        "physical_drawer_expected_centavos": 0,
        "gcash_centavos": 0,
        "maya_centavos": 0,
        "loyalty_tender_centavos": 0,
        "tracked_profit_centavos": 0,
        "uncosted_revenue_centavos": 0,
        "uncosted_line_count": 0
    },
    "next_cursor": null
}
```

Net Sales = completed sales minus refunds, excluding voided sales. Physical drawer is computed only from `drawer_movements`.

## 12. Exact Z-snapshot keys

```json
{
    "shift_id": "shift-uuid",
    "opening_float_cents": 25000,
    "completed_sales_count": 3,
    "completed_sales_total_cents": 13600,
    "voided_sales_count": 1,
    "voided_sales_total_cents": 5000,
    "cash_sales_cents": 8000,
    "gcash_sales_cents": 5600,
    "maya_sales_cents": 0,
    "tax_regime_sales": "VAT_REGISTERED",
    "taxableSalesCentavos": 5000,
    "vatExemptSalesCentavos": 8000,
    "zeroRatedSalesCentavos": 0,
    "vatAmountCentavos": 600,
    "seniorPwdDiscountCentavos": 2000,
    "accountantReviewRequired": false,
    "expected_cash_cents": 33000,
    "openingFloatCentavos": 25000,
    "cashSalesInCentavos": 8000,
    "voidCashOutCentavos": 0,
    "refundCashOutCentavos": 0,
    "pettyCashInCentavos": 0,
    "pettyCashOutCentavos": 0,
    "expectedCashCentavos": 33000,
    "counted_cash_cents": 32900,
    "variance_cents": -100,
    "closed_at": "2026-12-11T08:00:00Z",
    "closed_by_user_id": "42",
    "closed_by_role": "tenant_admin"
}
```

This is exactly 29 keys.

## 13. Idempotency precedence matrix

For sales and ledger events:

1. Ownership mismatch: token/tenant does not own `store_uuid` → `403 FORBIDDEN`, checked before replay lookup.
2. Identical replay of committed sale/event with identical canonical data → `ALREADY_SYNCED`, canonical server ID/receipt.
3. Legitimate state progression:
    - `COMPLETED -> VOIDED` with valid same-shift void, or
    - `PENDING -> CONFIRMED` settlement.
4. Conflicting replay with same `client_sale_id` or event key but altered ID, centavos, items, payment method, store, or state outside legal progression → `409 CONFLICT`.
5. Invalid request/domain item:
    - wrong shift, missing stock, invalid refund quantity, invalid customer, or malformed payload → `422 VALIDATION_ERROR`.
6. Not found hidden record:
    - owned tenancy cannot access it → `404 NOT_FOUND`.

Per-item outcomes:

- `ACCEPTED`
- `ALREADY_SYNCED`
- `ACCEPTED_UPDATED`
- `CONFLICT`
- `VALIDATION_ERROR`
- `FORBIDDEN`
- `NOT_FOUND`

Each result includes `client_id`/`event_key`, `server_id`, `outcome`, and optional `receipt` or `details`.

Conflict audit records containing canonical payload hashes are a planned
hardening requirement, not a current V1 guarantee. Live sales sync returns
conflict outcomes but does not persist the expected/received canonical hashes
described by that target.

## 14. Web POS decommission

Before cutover:

- Legacy web write routes may remain temporarily.
- No browser POS route may become a write surface after cutover.

After parity/backfill verification:

- `GET /pos`, `GET /pos/terminal` → `302 /dashboard`.
- Browser POST live-register mutation routes → `410 GONE`.
- Mobile Admin Bridge navigation to `/pos` is intercepted by the Flutter client and stays native POS.
- `/dashboard`, `/products`, `/inventory`, `/sales`, `/reports`, `/settings` remain bridge destinations.

## 15. Offline isolated license signing

Laravel must never store or receive the Ed25519 private key.

### Tables

`license_signing_requests`:

- `id`
- `store_uuid`
- `tenant_id`
- `tier`
- `licensee`
- `duration_days` nullable
- `lifetime` boolean
- `status` in `PENDING_SIGNATURE`, `ISSUED`, `CANCELLED`, `SUPERSEDED`
- `unsigned_payload_sha256`
- `replaced_store_uuid`
- `requested_by_user_id`
- timestamps

`license_public_keys`:

- `key_id`
- `public_key_base64`
- `status` in `ACTIVE`, `VERIFY_ONLY`, `RETIRED`
- `valid_from`
- `retired_at`

Workflow:

1. Admin UI creates `PENDING_SIGNATURE`.
2. Server exports unsigned canonical payload plus CLI command. Private key is not included.
3. Isolated signing machine signs `CAPOS1.<payload-part>` or stores an Ed25519 signature in an approved HSM/KMS.
4. Signed token is submitted to Laravel.
5. Laravel verifies only with public keys.
6. On success, store `token_hash`, issue metadata, and mark request `ISSUED`.

No private key endpoint, private key field, or private key environment variable is permitted on the web host.

## Planned V2 Spec (not implemented)

The following standard envelope and versioned headers are a future API
proposal. They are not requirements for V1 clients and must not be added to
live V1 responses without a coordinated versioned migration.

### Planned V2 headers

```http
Accept: application/json
Content-Type: application/json
Authorization: Bearer <sanctum-token>
X-Request-ID: <uuid-or-client-trace-id>
X-API-Version: 2
```

`X-Request-ID` would be optional for public login and required for mutation
endpoints. V2 would echo it in both the response header and JSON body.

### Planned V2 success envelope

```json
{
    "data": {},
    "request_id": "018f..."
}
```

Endpoint-specific examples may place the primary resource directly in `data`.
A `207` response must include `summary` and `results`.

### Planned V2 error envelope

```json
{
    "code": "VALIDATION_ERROR",
    "message": "The request contains invalid fields.",
    "details": {
        "field_name": ["Human-readable error"]
    },
    "request_id": "018f..."
}
```

| Status | Code                | Meaning                                                     |
| ------ | ------------------- | ----------------------------------------------------------- |
| `200`  | success code        | Read or idempotent mutation succeeded                       |
| `201`  | `CREATED`           | Resource created                                            |
| `207`  | `PARTIAL_BATCH`     | At least one batch item committed and at least one rejected |
| `401`  | `UNAUTHENTICATED`   | Missing, invalid, expired, or revoked token                 |
| `403`  | `FORBIDDEN`         | Valid token lacks permission or store/tenant ownership      |
| `404`  | `NOT_FOUND`         | Resource absent or intentionally tenant-hidden              |
| `409`  | `CONFLICT`          | Replay conflict or state/ledger conflict                    |
| `410`  | `GONE`              | Permanently retired endpoint                                |
| `422`  | `VALIDATION_ERROR`  | Valid request violates domain validation                    |
| `429`  | `TOO_MANY_REQUESTS` | Throttle or quota limit reached                             |
