# Phase 0 Legacy Audit and Migration Plan

Status: **Stage 1 specification only**. This document describes verified current code and the required future migration. It does not authorize or implement a cutover.

## 1. Repository audit findings

### 1.1 Route inventory

`routes/api.php` and `routes/web.php` were inspected verbatim. "Legacy Web POS" includes both browser routes under `/pos/*` and API routes under `/api/pos/*` and `/api/sync/*`.

| Existing route(s) | Controller/action | Verified responsibility | Target disposition |
|---|---|---|---|
| `POST /api/auth/login` | `AuthController@login` | Legacy login | `KEEP_COMPATIBLE` temporarily |
| `POST /api/auth/logout` | `AuthController@logout` | Legacy logout | `KEEP_COMPATIBLE` temporarily |
| `POST /api/pos/pin/verify` | `PosPinController@verify` | PIN verification | `REFACTOR_SYNC` compatibility endpoint |
| `POST /api/pos/shifts/start` | `PosShiftController@start` | Shift start | `REFACTOR_SYNC` |
| `POST /api/pos/shifts/{uuid}/end` | `PosShiftController@end` | Shift close | `REFACTOR_SYNC` |
| `GET /api/pos/shifts/current/x-reading` | `PosBusinessDayController@xReading` | X reading | `REFACTOR_SYNC` |
| `GET /api/pos/business-day/current` | `PosBusinessDayController@current` | Business-day state | `REFACTOR_SYNC` |
| `POST /api/pos/business-day/start` | `PosBusinessDayController@start` | Start day | `REFACTOR_SYNC` |
| `POST /api/pos/business-day/reopen` | `PosBusinessDayController@reopen` | Same-day reopen | `REFACTOR_SYNC`; legacy-only compatibility |
| `GET /api/pos/business-day/z-reading-preview` | `PosBusinessDayController@zReadingPreview` | Z preview | `REFACTOR_SYNC` |
| `POST /api/pos/business-day/end` | `PosBusinessDayController@end` | Z close | `REFACTOR_SYNC` |
| `GET /api/sync/pull` | `SyncController@pull` | Delta catalog/bootstrap pull | `REFACTOR_SYNC` |
| `POST /api/sync/push` | `SyncController@push` | Legacy batch sync | `REFACTOR_SYNC` |
| `GET /api/shifts/{uuid}/summary` | `ShiftSummaryController@show` | Shift summary | `REFACTOR_SYNC` |
| `/api/v1/mobile/*` routes | Mobile controllers | Mobile auth, bootstrap, PIN, bridge, day, shift, loyalty, sync | `KEEP_COMPATIBLE` and extend |
| `GET /` `/terms` `/privacy` | Marketing/static controllers | Public pages | `KEEP_COMPATIBLE` |
| `GET /dashboard` | `DashboardController` | Cloud HQ dashboard | `KEEP_COMPATIBLE`; allowed Admin Portal target |
| `GET /pos/terminal` | `PosTerminalController@index` | Live browser POS screen | `REDIRECT_TO_DASHBOARD` after cutover |
| `/pos/terminal/sync/pull`, `/sync/push`, `/cart-void`, `/inventory/quick-stock-in` | `SyncController` | Live browser POS pulls/writes | `DEPRECATE_410_LATER` |
| `/pos/terminal/customers`, `/pin/verify`, `/shifts/*`, `/business-day/*`, `/sales/*/void` | POS controllers | Browser mutation/workflow | `DEPRECATE_410_LATER` |
| `GET /loyalty`, `/loyalty POST`, `/products`, `/categories`, `/inventory`, `/sales`, `/store-settings`, `/users`, `/shifts` | `LoyaltySettingsController`, `PosAdminController` | Cloud/admin management | `KEEP_COMPATIBLE` |
| `/sales/{sale}/receipt/reprint`, `/sales/{sale}/void`, `/pos/terminal/sales/{saleUuid}/void`, `/sale-items/{saleItem}/service-status` | `PosAdminController` | Receipt/void/service operations | `REFACTOR_SYNC` or `DEPRECATE_410_LATER` |
| `/platform/*` | `PlatformAdminController`/Filament | SaaS platform admin | `KEEP_COMPATIBLE` |
| `/billing`, `/account/*`, settings/auth routes | Various | Account and billing | `KEEP_COMPATIBLE` |

### 1.2 Verified implementation gaps

The current repository has no:

- `stores` table or immutable `store_uuid` on tenant/operational records.
- `sale_refunds`, `sale_refund_items`, or `refund_settlements` tables.
- `drawer_movements` table. It only has decimal `cash_movements`.
- points-loyalty tables, `points_balance`, or points event keys.
- `store_licenses`, `license_signing_requests`, or `license_public_keys`.
- `tax_regime` column or a complete product/sale tax-regime snapshot.
- centavo columns on `sales`, `sale_items`, `payments`, shifts, or business days.
- database triggers protecting closed shifts or append-only ledgers.
- terminal endpoints for petty-cash sync or refund/settlement sync.

Existing `loyalty_transactions` is stamp-card history: tenant, customer, sale, `type`, `stamps_delta`, and `notes`. It must not be renamed or repurposed as points loyalty.

## 2. Canonical ownership and tenancy model

```text
tenant
  1 ---- many stores
          1 ---- many users? staff remain tenant-owned with optional store assignment
          1 ---- many shifts
          1 ---- many sales
                    1 ---- many sale_items
                    1 ---- many sale_payments
                    0 ---- many sale_refunds
          1 ---- many drawer_movements
          1 ---- many customers
          1 ---- many loyalty_transactions
```

For Stage 2:

- `tenants` remains the SaaS billing/access boundary.
- `stores` is the new operational/store boundary. Every store has `tenant_id`, immutable `store_uuid CHAR(36)`, and a unique `(tenant_id, store_uuid)`/global `store_uuid` unique constraint.
- `tenants (1) -> stores (many)` is mandatory. The current database has a tenant but no branch/store row.
- Until a tenant is migrated, create exactly one store per existing tenant and set `stores.store_uuid = tenants.uuid`. This preserves existing single-store systems and provides a deterministic migration key.
- Terminal/API tokens belong to a tenant and must also prove branch/store ownership before any store-scoped operation.
- `tenant_scope` remains the outer authorization boundary. `store_uuid` is the operational secondary boundary and must be checked explicitly for every mutable request.

Existing integer `tenants.id` is the billing and authorization boundary. Existing `tenants.uuid` is the only available compatible source for initial store identity. It must not change after store creation.

## 3. Legacy route and UI decommission policy

The browser `/pos/terminal` live register is explicitly decommissioned. It must not remain a write surface.

Recommended cutover order:

1. Prove mobile sync parity for sales, shifts, voids, stock, and Z readings.
2. Complete legacy-to-v15 backfill and reconciliation.
3. Add new refund/petty-cash/points-ledger endpoints and contract tests.
4. Stop browser mutations. Return `410 Gone` from legacy live register write routes.
5. Redirect `GET /pos` and `/pos/terminal` to `/dashboard`.
6. Preserve `/mobile-bridge/login` interception and `/dashboard`, `/products`, `/inventory`, `/sales`, `/reports`, `/settings` allowlist.

No route is removed or deprecated during this Stage 1 audit.

## 4. Legacy-to-v15 schema mapping

### 4.1 Money conversion

MySQL legacy decimal values are already decimal pesos. Conversion formula:

```sql
CAST(ROUND(amount * 100) AS SIGNED) 
```

Nearest-centavo rounding must use PHP decimal or SQL `ROUND(..., 0)` at the migration boundary, not floating-point application arithmetic.

Unknown `sale_items.unit_cost`/`total_cost` values are not 0-cost values. Preserve unknown cost as `NULL` and report it separately. Only a confirmed source cost may be backfilled.

| Legacy source | Legacy column/type | v15 target | Backfill formula |
|---|---|---:|---|
| `sales` | `subtotal decimal(12,2)` | `gross_centavos BIGINT` | `ROUND(subtotal * 100)` |
| `sales` | `discount_amount decimal(12,2)` | `discount centavos` fields | allocate; do not invent cart/line split |
| `sales` | `loyalty_discount_php decimal(10,2)` | `loyalty discount centavos` | `ROUND(... * 100)` |
| `sales` | `grand_total decimal(12,2)` | `net_centavos BIGINT` | `ROUND(grand_total * 100)` |
| `sales` | `taxable_sales_total decimal(12,2)` | taxable centavos | `ROUND(... * 100)`, nullable treated as 0 only when exact 0 known |
| `sales` | `vat_amount decimal(12,2)` | VAT centavos | `ROUND(... * 100)` |
| `sales` | `vat_exempt_sales_total decimal(12,2)` | VAT-exempt centavos | `ROUND(... * 100)` |
| `sales` | `zero_rated_sales_total decimal(12,2)` | zero-rated centavos | `ROUND(... * 100)` |
| `sales` | `senior_pwd_discount_amount decimal(12,2)` | SC/PWD centavos | `ROUND(... * 100)` |
| `sales` | `total_cost decimal(12,2)` | sale cost snapshot only for allocation | convert line cost only when reliable |
| `sale_items` | `quantity decimal(12,2)` | `quantity DECIMAL(12,4)` | copy and extend precision only if source permits |
| `sale_items` | `unit_cost decimal(12,2)` | `unit_cost_centavos BIGINT NULL` | `NULL` if unknown; otherwise `ROUND(unit_cost * 100)` |
| `sale_items` | `unit_price decimal(12,2)` | gross/net calculation source | derive from line snapshot + target tax fields |
| `sale_items` | `line_total decimal(12,2)` | gross centavos before discounts | `ROUND(line_total * 100)` |
| `payments` | `amount decimal(12,2)` | `applied_centavos BIGINT` | `ROUND(amount * 100)` |
| `payments` | `amount_tendered decimal(12,2)` | `tendered_centavos BIGINT` | `ROUND(... * 100)`, 0/NULL rules preserved |
| `payments` | `change_amount decimal(12,2)` | `change_centavos BIGINT` | `ROUND(... * 100)` |
| `shifts` | `opening_cash decimal(12,2)` | `opening_float_cents BIGINT` | `ROUND(opening_cash * 100)` |
| `shifts` | `total_cash_sales/...` | computed snapshot/totals | prefer derive from migrated sales/payment and drawer data |
| `cash_movements` | `amount decimal(12,2)` | drawer movement centavos | signed conversion by existing `type` |
| `business_days` | decimal totals | Z snapshot centavos | `ROUND(... * 100)` |
| `products` | `cost_price/selling_price decimal(12,2)` | catalog boundary decimals | keep legacy decimal fields; cost snapshot remains on sale item |
| `products` | `stock_qty decimal(12,2)` | stock decimal | copy as `DECIMAL(12,4)` |

### 4.2 Store/identifier mapping

| Legacy record | Initial store mapping |
|---|---|
| Tenant row | create one store; `store_uuid = tenants.uuid` |
| Tenant products/categories/customer/users/settings | tenant and first store rows |
| Shift | store from containing tenant; preserve current integer ID and add stable `shift_id` UUID/text |
| Sale | preserve `sales.uuid` as client/server canonical ID where valid; store `(store_uuid, client_sale_id)` |
| Sale item/payment | migrate by parent sale IDs; preserve UUIDs |
| Business day | map to store and tenant; preserve audit history |
| Stamp loyalty customer | no migration into points customer |

Legacy `sales.uuid` and `sale_items.uuid` are UUID-valued and suitable as stable IDs, but existing database does not prove uniqueness across tenant in all replay contexts. v15 uniqueness will be `(store_uuid, client_sale_id)`.

### 4.3 Duplicate resolution

- Preserve the original legacy integer and UUID identifiers in migration audit JSON.
- Reject migration only for duplicate tenant/UUID where row identity cannot be established.
- For duplicate `order_number`/`daily_order_no`, retain both rows where possible and assign a new immutable v15 `sale_id` only if both UUIDs differ.
- Never merge sales solely because receipt/order numbers match.
- If two rows share a UUID inside the same store, quarantine both and require operator resolution unless a byte-for-byte duplicate can be proven; then retain one canonical row and audit the duplicate.
- For duplicate SKU/barcode, follow the existing tenant/store identity and quarantine ambiguous mappings.

### 4.4 Stamp loyalty versus points loyalty

Stamp loyalty currently means `customers`, `loyalty_programs`, and `loyalty_transactions` with `stamps_delta`. It is a tenant-scoped server stamp card.

Points loyalty means the future Flutter local/contract ledger with `customers.points_balance` and append-only `loyalty_transactions` event keys. It must not share migration tables or event keys.

Migration action:

- Copy legacy stamp customers to `loyalty_customers`/stamp-card staging tables with balances.
- Preserve stamp earn/redeem/void/reversal rows.
- Do not create points transactions for historical stamp activity.
- Create future points customers only from an explicit v15 source or leave empty.

### 4.5 Z-reading/backfill

For each closed `business_days` row with `z_reading_number`, build `z_snapshot_json` from available data. For shifts, derive legacy shift totals from linked sales/payments/cash movements where closed-shift records exist.

Required exact 29-key output is specified in `API_CONTRACT_V1.md` and must use:

- `snake_case` compatibility keys for the first fields and
- existing/canonical `camelCase` drawer/tax keys.

When source data is unknown, preserve `NULL` or 0 only according to source confidence; never fabricate a physical drawer balance from sales alone.

### 4.6 Rollback and cutover

Before migration:

1. Export a database backup and identify each migration checksum.
2. Create additive tables/columns. Do not rename or delete legacy tables.
3. Run migration in a transaction per store or in a resumable Artisan command.
4. Write a reconciliation report and retain legacy/target ID maps.
5. Require zero unresolved duplicate/quarantine rows and zero reconciliation mismatches.
6. Flip read/write cutover only after a restore rehearsal.
7. Rollback by switching application cutover flags back to legacy tables; additive v15 tables remain for replay/reconciliation and must not be deleted.

Post-migration reconciliation SQL:

```sql
-- Sales net centavos must equal each store's legacy net pesos converted once.
SELECT s.store_uuid,
       SUM(ROUND(lg.grand_total * 100)) AS legacy_net_centavos,
       SUM(v.sales.net_centavos) AS migrated_net_centavos
FROM legacy_sales_bridge lg
JOIN legacy_sale_store_map m ON m.legacy_sale_id = lg.id
JOIN stores s ON s.store_uuid = m.store_uuid
JOIN sales v ON v.store_uuid = s.store_uuid
            AND v.client_sale_id = lg.uuid
GROUP BY s.store_uuid
HAVING legacy_net_centavos <> migrated_net_centavos;
```

Additional required checks:

```sql
-- One opening float event per shift
SELECT shift_id
FROM drawer_movements
WHERE movement_type = 'OPENING_FLOAT'
GROUP BY shift_id
HAVING COUNT(*) <> 1;

-- No duplicate event keys within a store
SELECT store_uuid, event_key
FROM drawer_movements
GROUP BY store_uuid, event_key
HAVING COUNT(*) <> 1;

-- Legacy and migrated payment totals agree
SELECT s.store_uuid,
       SUM(ROUND(p.amount * 100)) AS legacy_payment_centavos,
       SUM(sp.applied_centavos) AS migrated_payment_centavos
FROM legacy_payments_bridge p
JOIN legacy_sale_store_map m ON m.legacy_sale_id = p.sale_id
JOIN stores s ON s.store_uuid = m.store_uuid
JOIN sales v ON v.store_uuid = s.store_uuid
            AND v.client_sale_id = m.client_sale_id
JOIN sale_payments sp ON sp.sale_id = v.id
GROUP BY s.store_uuid
HAVING legacy_payment_centavos <> migrated_payment_centavos;
```

Arbitrary migration commands must emit a machine-readable JSON reconciliation report containing store_uuid, entity, source count, target count, source centavos, target centavos, duplicate count, unknown-cost count, and status.

## 5. Business-day and shift reopen policy

### 5.1 Verified legacy behavior

- `PosBusinessDayController::reopen()` archives the prior Z snapshot in `tenant_audit_logs`, clears `z_reading_number`, clears close metadata, and sets the same business day back to open.
- `PosAdminController::closeShift()` closes a shift and is not reopen-enabled.
- `SyncController::syncShift()` accepts `status = closed` and can close an existing shift. Reopen of an already closed shift is not explicitly represented in that implementation.
- `PosShiftController::end()` rejects an already closed shift.
- `SaleVoidingService` allows a manager to void current-shift sales and permits only a tenant_admin to void prior-shift sales.

### 5.2 v15 compatibility policy

- Legacy reopened business-day rows and audit snapshots remain readable and archived.
- No new v15 `CLOSED` shift may reopen. `CLOSED` is terminal.
- New adjustments after close must use an open refund shift or open petty-cash shift plus an audited reason/authorizer.
- Legacy browser reopen remains only for migration compatibility and must be disabled after cutover.
- Z snapshots are immutable once created.
- Any legacy reopen audit row must be preserved without rewriting the original snapshot.

## 6. MySQL enforcement blueprint

### 6.1 Required constraints and indexes

```sql
ALTER TABLE stores
  ADD CONSTRAINT stores_store_uuid_immutable UNIQUE (store_uuid);

ALTER TABLE sales
  ADD UNIQUE KEY sales_store_client_sale_unique (store_uuid, client_sale_id);

ALTER TABLE sale_items
  ADD UNIQUE KEY sale_items_sale_line_unique (sale_id, line_index);

ALTER TABLE sale_payments
  ADD UNIQUE KEY sale_payments_sale_payment_unique (sale_id, id);

ALTER TABLE drawer_movements
  ADD UNIQUE KEY drawer_store_event_unique (store_uuid, event_key);

ALTER TABLE loyalty_transactions
  ADD UNIQUE KEY loyalty_store_event_unique (store_uuid, event_key);

ALTER TABLE shifts
  ADD UNIQUE KEY shifts_store_shift_unique (store_uuid, shift_id);

ALTER TABLE refunds
  ADD UNIQUE KEY refunds_store_refund_unique (store_uuid, id);
```

Additional table-specific `CHECK` constraints:

- Monies are `BIGINT` and no signed transactional field uses `FLOAT`/`DOUBLE`.
- `shifts.status IN ('OPEN','CLOSED')`.
- `sales.status IN ('COMPLETED','VOIDED')`.
- `sale_payments.tendered/applied/change >= 0`.
- `sale_items.net/gross/discount/vat >= 0`.
- `sale_refund_items.quantity > 0`, refund amount > 0.
- `refund_settlements.amount_centavos > 0`.
- `loyalty_transactions.points_delta <> 0`.

### 6.2 Required triggers

**Immutable `stores.store_uuid`:**

```sql
CREATE TRIGGER stores_store_uuid_before_update
BEFORE UPDATE ON stores
FOR EACH ROW
BEGIN
  IF NOT (OLD.store_uuid <=> NEW.store_uuid) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'store_uuid is immutable';
  END IF;
END;
```

**Immutable CLOSED shifts:**

```sql
CREATE TRIGGER shifts_closed_before_update
BEFORE UPDATE ON shifts
FOR EACH ROW
BEGIN
  IF OLD.status = 'CLOSED'
     AND (
       NOT (OLD.opening_float_cents <=> NEW.opening_float_cents)
       OR NOT (OLD.z_snapshot_json <=> NEW.z_snapshot_json)
       OR OLD.status <> NEW.status
     ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'closed shift is immutable';
  END IF;
END;

CREATE TRIGGER shifts_before_delete
BEFORE DELETE ON shifts
FOR EACH ROW
BEGIN
  IF OLD.status = 'CLOSED' THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'closed shift cannot be deleted';
  END IF;
END;
```

**One opening-float event:**

```sql
CREATE TRIGGER drawer_opening_float_before_insert
BEFORE INSERT ON drawer_movements
FOR EACH ROW
BEGIN
  IF NEW.movement_type = 'OPENING_FLOAT'
     AND EXISTS (
       SELECT 1 FROM drawer_movements
       WHERE shift_id = NEW.shift_id
         AND movement_type = 'OPENING_FLOAT'
     ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'shift already has an opening float';
  END IF;
END;
```

The event-key unique index remains the replay/idempotency guard.

**Append-only ledgers:**

Apply equivalent `BEFORE UPDATE` and `BEFORE DELETE` triggers to:

- `drawer_movements`
- `loyalty_transactions`
- `sale_refunds`
- `sale_refund_items`

Updates/deletes must always raise `SQLSTATE 45000`.

**Settlement transition:**

```sql
CREATE TRIGGER refund_settlements_before_update
BEFORE UPDATE ON refund_settlements
FOR EACH ROW
BEGIN
  IF OLD.settlement_state <> 'PENDING'
     OR NEW.settlement_state <> 'CONFIRMED'
     OR NOT (OLD.refund_id <=> NEW.refund_id)
     OR NOT (OLD.refund_method <=> NEW.refund_method)
     OR NOT (OLD.amount_centavos <=> NEW.amount_centavos)
     OR OLD.created_at <> NEW.created_at THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'invalid refund settlement transition';
  END IF;
END;
```

Settlement delete trigger must always reject deletion.

**Customer balance consistency:**

Point balance changes must be performed atomically with loyalty transaction insertion in one database transaction and row lock. `loyalty_transactions.balance_after` must equal the customer's prior balance plus `points_delta`. Reject mismatches with a trigger or transactional stored procedure. Stamp loyalty must use its separate customer/balance tables and must not update points balances.
