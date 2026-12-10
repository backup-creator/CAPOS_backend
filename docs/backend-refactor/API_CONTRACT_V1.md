# API Contract V1

Status: **normative Stage 1 specification**, replacing the missing `MOBILE_API_CONTRACT.md` as the versioned contract for future implementation.

## 1. Standard envelope

### Headers

```http
Accept: application/json
Content-Type: application/json
Authorization: Bearer <sanctum-token>
X-Request-ID: <uuid-or-client-trace-id>
X-API-Version: 1
```

`X-Request-ID` is optional on public login but required for mutation endpoints. The server echoes it in success and error responses.

### Success envelope

```json
{
  "data": {},
  "request_id": "018f..."
}
```

Endpoint-specific examples may place the primary resource directly in `data`. A 207 response never omits `summary` or `results`.

### Error envelope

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

Status mapping:

| Status | Code | Meaning |
|---:|---|---|
| `200` | success code | Read or idempotent mutation succeeded |
| `201` | `CREATED` | Resource created |
| `207` | `PARTIAL_BATCH` | At least one batch item committed and at least one was rejected |
| `401` | `UNAUTHENTICATED` | Missing, invalid, expired, or revoked token |
| `403` | `FORBIDDEN` | Valid token lacks permission or store/tenant ownership |
| `404` | `NOT_FOUND` | Resource absent or intentionally tenant-hidden |
| `409` | `CONFLICT` | Replay conflict or state/ledger conflict |
| `410` | `GONE` | Permanently retired endpoint |
| `422` | `VALIDATION_ERROR` | Validly formed request violates domain validation |
| `429` | `TOO_MANY_REQUESTS` | Throttle/quota limit reached |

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
  "data": {
    "token": "<sanctum-token>",
    "token_type": "Bearer",
    "expires_in": null,
    "user": {
      "id": 42,
      "name": "Store Owner",
      "email": "store.admin@example.test",
      "role": "tenant_admin"
    },
    "tenant": {
      "id": 7,
      "name": "Example Store",
      "slug": "example-store"
    }
  },
  "request_id": "018f..."
}
```

Possible errors: `422 VALIDATION_ERROR`, `401 UNAUTHENTICATED`, `403 FORBIDDEN` for suspended tenant, `429 TOO_MANY_REQUESTS`.

### `POST /api/v1/mobile/auth/logout`

Requires bearer authentication.

Request: `{}`.

`200`:

```json
{
  "data": {
    "logged_out": true
  },
  "request_id": "018f..."
}
```

### `GET /api/v1/mobile/auth/me`

`200`:

```json
{
  "data": {
    "user": {
      "id": 42,
      "name": "Store Owner",
      "email": "store.admin@example.test",
      "role": "tenant_admin",
      "tenant_id": 7
    },
    "tenant": {
      "id": 7,
      "name": "Example Store",
      "slug": "example-store"
    }
  },
  "request_id": "018f..."
}
```

## 3. Bootstrap

### `GET /api/v1/mobile/bootstrap`

Returns exactly the 12 datasets consumed by `PosDatabase.hydrate`. Store UUID must be resolved by authenticated tenant and optional `store_uuid` query parameter.

Request:

```http
GET /api/v1/mobile/bootstrap?store_uuid=550e8400-e29b-41d4-a716-446655440000
```

Schema:

```json
{
  "data": {
    "tenant": {},
    "entitlements": {},
    "receipt_settings": {},
    "store_settings": {
      "allow_negative_stock": false,
      "require_pin_for_line_void": true,
      "vat_registered": true,
      "vat_rate": "12.00",
      "tax_regime": "VAT_REGISTERED"
    },
    "categories": [],
    "products": [],
    "staff": [],
    "loyalty_program": null,
    "loyalty_customers": [],
    "business_day": null,
    "current_shift": null,
    "latest_z_reading": null
  },
  "request_id": "018f..."
}
```

Server-owned records must include stable integer or UUID identifiers. Local BLOB fields `store_logo_blob`, `gcash_qr_blob`, `maya_qr_blob`, and local printer/UI preferences are not replacement fields; bootstrap must preserve terminal-local values.

Server bootstrap entitlement data must describe server plan availability but must never elevate local offline Pro entitlements. Pro remains valid only after the Flutter client verifies a signed `CAPOS1` license.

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
  "data": {
    "verified": true,
    "authorized_by": {
      "id": 42,
      "name": "Store Owner",
      "role": "tenant_admin"
    }
  },
  "request_id": "018f..."
}
```

Raw PINs are never returned, persisted, or logged.

### `POST /api/v1/mobile/admin-bridge-token`

Request:

```json
{
  "pin": "123456",
  "target": "/products",
  "store_uuid": "550e8400-e29b-41d4-a716-446655440000"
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
  "data": {
    "bridge_url": "https://hq.example.test/mobile-bridge/login?token=<short-lived-random-token>",
    "expires_in": 300
  },
  "request_id": "018f..."
}
```

The URL must use the configured same-origin HQ origin. It must contain no Sanctum token and must not appear in API logs. `expires_in` must be positive. Consume-once. Non-allowlisted targets or wrong store ownership return `403 FORBIDDEN`.

## 5. Business day and shift endpoints

### `POST /api/v1/mobile/business-day/start`

```json
{
  "pin": "123456",
  "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
  "opening_notes": null
}
```

`201` returns `business_day`, `latest_z_reading`, and `business_date_today`.

Duplicate open day or reused date: `422 BUSINESS_DAY_CONFLICT`.

### `GET /api/v1/mobile/business-day/current`

Returns open day, live totals, latest Z reading, and `business_date_today`.

### `GET /api/v1/mobile/business-day/z-reading-preview`

Returns frozen preview fields, open-shift count, and `can_close`.

### `POST /api/v1/mobile/business-day/end`

```json
{
  "pin": "123456",
  "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
  "actual_cash_centavos": 125500,
  "notes": "Closed with counted cash"
}
```

Open shift prevents close: `422 OPEN_SHIFTS`.

### `POST /api/v1/mobile/business-day/reopen`

Legacy compatibility only. Request:

```json
{
  "pin": "123456",
  "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
  "reason": "Correction required"
}
```

After v15 cutover, legacy reopen is `410 GONE`; historical reopened rows remain readable.

### `POST /api/v1/mobile/shifts/start`

```json
{
  "uuid": "b2a9f35e-7c00-4e8a-bbf2-7fe2f6d52f31",
  "pin": "111111",
  "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
  "opening_cash_centavos": 25000,
  "device_name": "register-01"
}
```

`201` returns shift state and opening-float event key.

### `GET /api/v1/mobile/shifts/current/x-reading`

Query `store_uuid` and optional `shift_uuid`. Returns `reading: "X-Reading"`, shift, exact centavo totals, and physical-drawer totals.

### `POST /api/v1/mobile/shifts/end`

```json
{
  "shift_uuid": "b2a9f35e-7c00-4e8a-bbf2-7fe2f6d52f31",
  "pin": "111111",
  "store_uuid": "550e8400-e29b-41d4-a716-446655440000",
  "counted_cash_centavos": 140000
}
```

Closing creates an immutable Z snapshot. `422 SHIFT_ALREADY_CLOSED` for replay is not terminal conflict; identical replay may be `ALREADY_SYNCED`.

## 6. Loyalty stamp and points APIs

### `GET /api/v1/mobile/loyalty/customers`

Query `store_uuid` and `search`. Returns server stamp-loyalty customers only.

### `POST /api/v1/mobile/loyalty/customers`

```json
{
  "name": "Member",
  "phone": "09171234567",
  "privacy_consent": true,
  "store_uuid": "550e8400-e29b-41d4-a716-446655440000"
}
```

`201` returns stamp-loyalty customer.

Future `/api/v1/mobile/loyalty/points/sync` is points-only and must not mutate stamp balances.

## 7. Batch sale sync

### `POST /api/v1/mobile/sales/sync`

Envelope:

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
  "data": {
    "summary": {
      "accepted": 1,
      "already_synced": 1,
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
        "outcome": "CONFLICT",
        "code": "CONFLICT",
        "message": "The replayed sale conflicts with committed line or payment data.",
        "details": {
          "field": "net_centavos"
        }
      }
    ]
  },
  "request_id": "018f..."
}
```

HTTP `200` when every item is accepted or already synced, `207` with one or more valid partial results and one or more errors.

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

## 11. Reporting and pagination

Allowed store filters:

- `store_uuid` optional for tenant-wide reporting
- `from` ISO 8601/`YYYY-MM-DD`
- `to` ISO 8601/`YYYY-MM-DD`
- `cursor` opaque cursor for keyset pagination
- `page` and `per_page` only for explicitly page-based reports
- `per_page` range `1..100`

Report response:

```json
{
  "data": {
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
  },
  "request_id": "018f..."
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

A conflict creates a tamper/conflict audit entry containing tenant/store, actor, replay ID/event key, expected canonical hash, received hash, reason code, and request ID. Raw PIN is always removed.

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
