# Phase 0 — Schema Audit

Source: live `civicdemo` MySQL/MariaDB schema (`information_schema.COLUMNS`/`STATISTICS`), cross-checked against migrations. All monetary columns in this domain are `double` (not `decimal`) — a pre-existing, app-wide choice, not something introduced by this phase; flagged as a Phase 1 consideration (see [phase-1-schema-proposal.md](phase-1-schema-proposal.md)) rather than changed here, since altering column types on live financial tables is out of Phase 0 scope. Machine-readable version: [schema-inventory.json](schema-inventory.json).

## Table-by-table inventory

### `products`
- **Purpose**: Shared product/service master used by both core Sales and the Purchase module (via `PurchaseProduct`, which targets this same table).
- **PK**: `id`. **FKs**: `company_id`→companies, `category_id`/`sub_category_id`, `added_by`/`last_updated_by`→users, `unit_id`→unit_types.
- **Tenant scope**: `company_id` present + `HasCompany` on both `App\Models\Product` and `Modules\Purchase\Entities\PurchaseProduct`.
- **Status columns**: `status` enum(`active`,`inactive`); `type` enum(`goods`,`service`); `track_inventory`/`allow_purchase`/`downloadable` tinyint flags; `purchase_information` enum(`1`,`0`) — **inconsistent boolean encoding** (`tinyint(1)` in most places, but `enum('1','0')` here and on `purchase_information`, and again on `invoices.is_timelog_invoice`/`payment_status` — three different boolean representations in the schema).
- **Monetary**: `price`, `purchase_price` are `varchar(191)` (**strings, not numeric types** — no DB-level guarantee of numeric content); `rate_per_unit` is `double`.
- **JSON/text-encoded**: `taxes` (`varchar(191)`, JSON-encoded array of Tax IDs — see tax-audit.md).
- **Unique indexes**: none beyond PK.
- **Soft delete**: no.
- **Suspected integrity gaps**: `price`/`purchase_price` as free-text strings rather than decimal; no unique constraint on `sku` (per company or globally).

### `orders` / `order_items`
- **Purpose**: Sales order header/lines.
- **PK**: `id`. **FKs**: `company_id`, `client_id`, `project_id`, `currency_id`, `company_address_id`, `unit_id`; `order_items.order_id`→orders, `.product_id`→products, `.unit_id`.
- **Tenant scope**: `company_id` + `HasCompany` on `Order`; `order_items` has no `company_id` (scoped indirectly via `order_id`).
- **Status**: `orders.status` enum(`pending`,`on-hold`,`failed`,`processing`,`completed`,`canceled`,`refunded`).
- **Monetary**: `sub_total`/`discount`/`total` `double`; `order_items.quantity`/`unit_price`/`amount` `double`.
- **Unique indexes**: **none on `order_number`** (confirmed live — only FK indexes exist on `orders`). This is the most significant integrity gap in this table.
- **Soft delete**: no.
- **Suspected integrity gaps**: no unique index on `order_number` (see transaction-safety-audit.md); `order_items.taxes` is a loose JSON-in-string column like the rest of the app.

### `invoices` / `invoice_items`
- **Purpose**: Sales invoice header/lines — the most mature/hardened table in this domain.
- **PK**: `id`. **FKs**: extensive (`company_id`, `client_id`, `project_id`, `order_id`, `estimate_id`, `currency_id`, `default_currency_id`, `company_address_id`, `bank_account_id`, `offline_method_id`, `invoice_payment_id`, `invoice_recurring_id`, `parent_id`, `created_by`, `added_by`, `last_updated_by`, `unit_id`).
- **Tenant scope**: `company_id` + `HasCompany`.
- **Status**: `status` enum(`paid`,`unpaid`,`partial`,`canceled`,`draft`,`pending-confirmation`); `payment_status` enum(`'1'`,`'0'`) — string-enum boolean, inconsistent with `send_status`/`credit_note` which are `tinyint(1)`.
- **Monetary**: `sub_total`/`discount`/`total`/`due_amount` `double`.
- **Unique indexes**: `invoices_invoice_number_company_id_unique (invoice_number, company_id)` — **the one table in this domain with a real, correctly company-scoped uniqueness guarantee**; `invoices_transaction_id_unique` (global, not company-scoped, but `transaction_id` is a payment-gateway reference so global uniqueness is arguably correct there).
- **Soft delete**: no (`invoices` has no `deleted_at`; deletion is hard-delete via `InvoiceController::destroy()`).
- **Suspected integrity gaps**: `hash` (used for the public invoice link, `HomeController::invoice($hash)`) has **no unique index** — collision would let one client's public link resolve another's invoice if `hash` generation (`md5(microtime())`) ever collided; low probability but structurally unenforced.

### `credit_notes` / `credit_note_items`
- **Purpose**: Sales credit notes.
- **PK**: `id`. **FKs**: `company_id`, `project_id`, `client_id`, `invoice_id`, `currency_id`, `unit_id`, `added_by`/`last_updated_by`; `credit_note_items.credit_note_id`, `.product_id`, `.unit_id`.
- **Tenant scope**: `company_id` + `HasCompany`.
- **Status**: `status` enum(`closed`,`open`).
- **Monetary**: `discount`/`sub_total`/`total`/`adjustment_amount` `double`.
- **Unique indexes**: **none on `cn_number`** (only FK indexes present, confirmed live).
- **Soft delete**: yes (`deleted_at` present — the only header table in this set of tables with soft delete; `credit_note_items` itself is not soft-deletable, so a soft-deleted credit note's items remain hard rows with no corresponding "deleted" marker on the child).
- **Suspected integrity gaps**: no unique index on `cn_number`; two independent number-generation strategies exist in application code (`CreditNotes::count()+1` vs `latest()->first()`), see code-map.md.

### `taxes`
- **Purpose**: Flat, single-rate tax master.
- **PK**: `id`. **FK**: `company_id`.
- **Tenant scope**: `company_id` + `HasCompany`.
- **Monetary**: `rate_percent` is `varchar(191)` — **a rate stored as a string**, not a numeric/decimal type.
- **Soft delete**: yes (`deleted_at`).
- **Suspected integrity gaps**: no jurisdiction/type distinction (flat rate only); `rate_percent` as a string permits non-numeric garbage at the DB layer (relies entirely on app-level validation); no snapshot mechanism — see tax-audit.md for the full implication.

### `payments`
- **Purpose**: Payment records against invoices/orders/credit notes.
- **PK**: `id`. **FKs**: `company_id`, `project_id`, `invoice_id`, `order_id`, `credit_notes_id`, `currency_id`, `default_currency_id`, `offline_method_id`, `added_by`/`last_updated_by`, `bank_account_id`.
- **Tenant scope**: `company_id` + `HasCompany` (derived from Currency's company at write time — see code-map.md, a latent correctness dependency rather than a confirmed bug).
- **Status**: `status` enum(`complete`,`pending`,`failed`).
- **Monetary**: `amount`, `exchange_rate` `double`.
- **Unique indexes**: none beyond PK (no index checked separately for payments in this pass — not in the original index query scope; flagged as unverified rather than confirmed-absent).

### `client_details`
- **Tax-identity fields present**: `tax_name`, `gst_number` (both `varchar(191)`, generic — not GSTIN-validated), `state` (**free-text `varchar(191)`, not a foreign key to a structured states table**), `country_id` (FK, structured), `electronic_address`/`electronic_address_scheme` (EU e-invoicing, from `Modules/EInvoice`).
- **Suspected integrity gap**: `state` as free text makes CGST/SGST-vs-IGST determination unreliable without normalization — directly relevant to any future GST work.

### `company_addresses`
- **Tax-identity fields present**: `tax_number`, `tax_name` (both `varchar(191)`, generic), `country_id` (FK). **No `state_id`/`state` column at all.**
- **Suspected integrity gap**: no state/jurisdiction field on the company's own address — the same "no states table" gap noted for clients, but here there isn't even a free-text fallback.

### `invoice_settings`
- Company-level document-numbering configuration (`invoice_prefix`/`_number_separator`/`_digit` and equivalents for estimate/credit_note/contract/estimate_request/order/proposal) plus `gst_number`/`show_gst`/`hsn_sac_code_show` — **this is the authoritative source for numbering *format* (prefix/padding), but the actual next-integer sequence is computed separately in application code (see code-map.md numbering table), not derived from anything in this table.**

### `purchase_vendors`
- **Purpose**: Purchase module vendor master.
- **PK**: `id`. **FKs**: `company_id`, `currency_id`, `category_id`, `added_by`/`last_updated_by`.
- **Tenant scope**: `company_id` + `HasCompany`.
- **Confirmed**: **no `state`/`country`/`gstin` columns**; `billing_address`/`shipping_address` are free-text `varchar(256)`.
- **Monetary**: `opening_balance` `double`.
- **Unique indexes**: **none at all** — not even on `email`.

### `purchase_orders` / `purchase_items` / `purchase_item_taxes`
- **Purpose**: Purchase order header/lines/normalized tax pivot.
- **PK**: `id`. **FKs**: `purchase_orders`: `company_id`, `vendor_id`, `bank_account_id`, `address_id`, `currency_id`, `default_currency_id`, `added_by`/`last_updated_by`; `purchase_items`: `purchase_order_id`, `product_id`(→`products`), `unit_id`, `company_id`; `purchase_item_taxes`: `purchase_order_id`, `purchase_item_id`, `tax_id`.
- **Tenant scope**: `company_id` + `HasCompany` on `purchase_orders`/`purchase_items`; `purchase_item_taxes` has no `company_id` (scoped indirectly via parent, consistent with the app's line-item convention).
- **Status**: `purchase_status` enum(`draft`,`open`,`issued`,`accepted`,`rejected`,`canceled`,`closed`) with **default `'open'`** — the enum's own values are lowercase but the confirmed migration-level default literal was `'Open'` (mixed case); live schema shows the default normalized to `'open'`, so this specific casing risk did not materialize in the live DB, but is worth a defensive check in Phase 1 tooling. `billed_status` enum(`billed`,`unbilled`); `delivery_status` enum(`delivered`,`delivery_failed`,`in_transaction`,`not_started`).
- **Monetary**: `double` throughout; `purchase_order_number` is `int(11)` (numeric, unlike `orders.order_number`/`invoices.invoice_number` which are `varchar`) — an inconsistent type choice across the app's numbering columns.
- **Unique indexes**: **none on `purchase_order_number`.**
- **Suspected integrity gaps**: `purchase_items` has a normalized `purchase_item_taxes` pivot (good — unlike vendor credits), but there is still no unique index protecting `purchase_order_number` uniqueness.

### `purchase_bills`
- **Purpose**: Purchase bill header — **no owned line-items table** (re-derives tax/lines live from the linked `purchase_order`'s `purchase_items`; see code-map.md). `purchase_bill_items` **does not exist** in the live schema (confirmed via `SHOW TABLES`) despite the `PurchaseBillItem` Eloquent entity existing in code — dead code.
- **PK**: `id`. **FKs**: `company_id`, `purchase_vendor_id`, `purchase_order_id`, `added_by`.
- **Tenant scope**: `company_id` + `HasCompany`.
- **Status**: `status` enum(`draft`,`open`,`paid`,`partially_paid`).
- **Monetary**: `double`; `purchase_bill_number` is `int(11)` (again, unlike `invoices.invoice_number`'s `varchar`).
- **Unique indexes**: none on `purchase_bill_number`.

### `purchase_vendor_credits` / `purchase_vendor_items`
- **Purpose**: Vendor credit header/lines — the ITC-reversal-relevant document for any future GST work.
- **PK**: `id`. **FKs**: `purchase_vendor_credits`: `company_id`, `vendor_id`, `currency_id`, `product_id`, `bill_id`, `payment_id`, `added_by`/`last_updated_by`; `purchase_vendor_items`: `company_id` (added — see below), `credit_id`, `product_id`, `unit_id`.
- **Tenant scope**: `purchase_vendor_credits` has `company_id` + `HasCompany`. **`purchase_vendor_items` previously had NO `company_id` column and no `HasCompany` trait — the CRITICAL tenant-isolation gap (finding C1) fully fixed in this pass.** Two additive, reversible migrations (`2026_08_10_120001_add_nullable_company_id_to_purchase_vendor_items_table.php`, `2026_08_10_120002_backfill_and_enforce_company_id_on_purchase_vendor_items_table.php`) add `company_id` (nullable → backfilled from `credit_id → purchase_vendor_credits.company_id` → validated → `NOT NULL` + FK to `companies.id`, cascade delete/update), and `PurchaseVendorItem` now uses `HasCompany`. See tenant-isolation-audit.md for the full call-site remediation.
- **Status**: `status` enum(`open`,`closed`).
- **Monetary**: `double`; `credit_note_no` is `varchar(191)`, **nullable** (unlike other number columns which are `NOT NULL`).
- **JSON/text-encoded**: `purchase_vendor_items.taxes` — loose `varchar(191)` JSON string, **not** a normalized pivot like `purchase_item_taxes` — an inconsistency within the same module (unchanged by this pass — the C1 fix addressed tenant isolation, not this separate tax-storage inconsistency).
- **Unique indexes**: none.
- **Indexes**: `purchase_vendor_items` gained `(company_id, credit_id)` (composite, added by this pass's migration — matches the dominant "items for this company's vendor credit" query shape used throughout `VendorCreditController`).

### `purchase_inventory_adjustment` / `purchase_stock_adjustments`
- **Purpose**: Inventory adjustment header/lines. `type` enum(`quantity`,`value`) present on **both** tables, distinguishing which pair of fields (`net_quantity`/`quantity_adjustment` vs `changed_value`/`adjusted_value`) is meaningful on a given `purchase_stock_adjustments` row.
- **PK**: `id`. **FKs**: `purchase_inventory_adjustment`: `company_id`, `reason_id`; `purchase_stock_adjustments`: `company_id`, `inventory_id`, `product_id`(→`products`, via `PurchaseProduct`), `reason_id`.
- **Tenant scope**: `company_id` + `HasCompany` on both.
- **Status**: `purchase_stock_adjustments.status` enum(`draft`,`converted`).
- **Monetary**: `net_quantity`/`changed_value`/`adjusted_value` `double`; `quantity_adjustment` `int(11)` — a mixed int/double representation of quantity across the same conceptual field family (`net_quantity` is `double`, `quantity_adjustment` is `int`).
- **Suspected integrity gap**: as documented in code-map.md, two structurally different code paths write to `purchase_stock_adjustments` (the dedicated `PurchaseInventoryController` flow with an `inventory_id` header link, and an ad-hoc bump from `PurchaseOrderObserver` on delivery with `inventory_id` left null) — the schema itself doesn't prevent this dual-path inconsistency; a Phase 1 stock-ledger redesign should resolve it structurally, not just in application code.

## Cross-cutting schema observations

1. **No `states`/`regions`/`provinces` table exists anywhere in the live schema** (confirmed via `SHOW TABLES LIKE '%states%'`/`'%region%'` — zero results). This is the single largest structural gap for any future India-GST work (place-of-supply/CGST-SGST-vs-IGST determination fundamentally needs a structured state reference with GST state codes).
2. **Monetary columns are `double` throughout**, not `decimal`. This is consistent app-wide (not a one-off), so treating it as a Phase 1 concern (proposed but not applied) rather than a Phase 0 fix is the right scope boundary — changing numeric column types on live financial tables is exactly the kind of destructive-adjacent change Phase 0's rules exclude.
3. **Boolean representation is inconsistent**: `tinyint(1)` (most flags), `enum('1','0')` (`products.purchase_information`, `invoices.is_timelog_invoice`, `invoices.payment_status`), and genuine semantic enums (`orders.status`, etc.) are all used interchangeably for "flag-like" columns across the schema.
4. **Numbering column types are inconsistent**: `invoices.invoice_number`/`orders.order_number`/`credit_notes.cn_number` are `varchar`, while `purchase_orders.purchase_order_number`/`purchase_bills.purchase_bill_number` are `int(11)` — this matters for any future unified numbering/sequence design (Phase 1).
5. **Unique-index coverage is uneven and is the single most concrete, fixable finding of this audit**: only `invoices.invoice_number` (composite with `company_id`) has real DB-level protection. `orders.order_number`, `credit_notes.cn_number`, `purchase_orders.purchase_order_number`, `purchase_bills.purchase_bill_number`, and `purchase_vendor_credits.credit_note_no` all have **zero** DB-level uniqueness protection today.
