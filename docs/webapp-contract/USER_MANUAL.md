# CA-POS Web App User Manual

This manual covers the browser-based Cloud HQ and store administration
screens. Cashiering, offline sales, and shift operations belong to the native
POS workflow; see the [mobile user manual](../mobile-contract/USER_MANUAL.md).

## 1. Sign in and select a business

1. Open the CA-POS site and sign in with your account at `/login`. New
   registrations must verify their email from the signed link before opening
   tenant workspace pages. If the link expires, sign in and request another
   verification email.
2. Use **Business workspaces** (`/workspaces`) to see businesses available to
   your account. Choose **Switch to business** to change the active business.
3. Use **Add a business** to create a separate workspace and its first store.
   Products, settings, staff, and reports are isolated by workspace.
4. Check the displayed account-wide workspace and store-location usage before
   adding another business. The server applies the current plan limits. The
   currently configured Premium plan includes three locations; each extra
   location is priced at PHP 199 per month. Review the current price shown in
   the app before checkout.

The selected business is retained in the browser session. When changing
businesses from another page, the app returns to that page when it is safe to
do so. Staff accounts are restricted to their authorized workspace.

## 2. Dashboard and reports

- **Dashboard** (`/dashboard`) shows the selected business's operational
  summary and recent activity available to your role.
- **Cloud HQ Reports** (`/reports`) shows analytics for a date range. Tenant
  administrators can choose **This business** or **All my businesses**.
  Portfolio totals are an explicit aggregate; they do not combine catalogs.
- **EOD Readings** (`/eod-reports`) shows available end-of-day readings and
  supports printing a report.
- **Shifts** (`/shifts`) and **Sales Log** (`/sales`) provide management
  views and available receipt or service-status actions. Browser routes do
  not replace native checkout, shift close, void, or refund workflows.

Some reporting and low-stock features depend on the subscription plan and
your role. If an action is unavailable, check the plan status and access
message rather than attempting to bypass the restriction.

## 3. Products and catalog

Open **Products & Catalog** (`/products`) for the active business:

1. Create a category before assigning products, if needed.
2. Add a product with its name, selling price, SKU/barcode, inventory
   settings, tax/discount eligibility, and any relevant options.
3. Add variants or modifiers where the business type uses them.
4. Use **Edit** to update a record. **Archive** removes it from the active
   catalog while preserving history where supported.

The product page identifies the selected business and shows stock for the
selected branch. Switching businesses does not copy or merge their catalogs.

## 4. Inventory and CSV

Open **Inventory** (`/inventory`) to:

- Receive stock and record stock adjustments or spoilage with a reason.
- Review the inventory movement log and reconcile negative stock.
- Download an inventory CSV.
- Import inventory using a preview, a duplicate-handling mode, and a separate
  commit step.

Review the preview carefully before committing. Keep a backup before a large
import. CSV import and other bulk actions may require an eligible plan.

## 5. Store settings, staff, and loyalty

### Store settings

In **Store Settings** (`/store-settings`), authorized users can manage the
store profile, receipt details, business type/modules, inventory controls,
tax settings, and accepted payment methods. Save changes and verify the
resulting receipt/settings in the native POS before relying on them.

### Users and cashiers

Tenant administrators can use **Users & Cashiers** (`/users`) to create or
edit staff accounts, assign available roles, activate/deactivate accounts,
and manage access credentials. Give each person an individual account. Never
share passwords or PINs, and do not send credentials in support screenshots
or messages.

### Loyalty program

Use **Loyalty Program** (`/loyalty`) to choose either a stamp card or
spend-based points for any business type. Points settings define how much
qualifying spend earns one point and the peso discount value of each point.
The defaults are ₱100 qualifying spend per point and ₱1 discount per point.
The web loyalty program and Android local points ledger remain separate;
their balances do not update each other.

## 6. Plan, billing, and account controls

Tenant administrators can open **Plan & Billing** (`/billing`) to review plan
limits, usage, invoices, and available plan actions.

The current checkout is in Test Mode: it simulates outcomes and does not
collect a real payment. The additional-location add-on grants one month of
capacity after simulated success and does not renew automatically; purchase
again when needed. A failed add-on payment does not increase the location
limit.

Use the account controls for data export or deletion only after reviewing the
confirmation and retention details. Deletion requests are delayed and sales
records may be retained for audit requirements.

Profile, password, and appearance options are available under account
settings. Sign out on shared devices.

## 7. Platform administration

The `/platform` and `/admin` areas are for active platform administrators,
not tenant staff. Tenant admins and cashiers sign in through `/login`; only
the dedicated `platform_admin` role can access the Filament `/admin` panel.
These areas provide platform-level tenant, plan, or licensing operations. Do
not use platform tools to work around tenant authorization or subscription
limits.

Platform administrators can manage public app releases in **App Downloads**
under `/admin/download-releases`. Upload a signed APK and, optionally, a ZIP
package; verify the version, release notes, and generated SHA-256 checksums.
Keep releases as drafts until they are ready, then publish them to make them
available at `/downloads`. Unpublish a release before replacing its version or
files. Files are stored privately and are only served through the published
download page.

## 8. Native POS tasks

The browser is not the supported live register. Use the CA-POS Android app for
offline setup, cashier shifts, checkout, tender, parked orders, voids,
refunds, and local POS workflows. The browser may display related sales and
reports, but native POS synchronization remains governed by the
[mobile contract](../mobile-contract/BACKEND_REFACTOR_CONTRACT.md).
