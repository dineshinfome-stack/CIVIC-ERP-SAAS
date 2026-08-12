# Phase 1 — Inventory Data Profile (Task 1)

Read-only profile of `civicdemo`. No write, migrate, seed, or alteration
was performed against it at any point — every query below is a plain
`SELECT`/`SHOW`/`information_schema` read. Per instruction, this document
contains counts, IDs, and safe aggregates only — no product names,
descriptions, customer, or vendor content. Full structured detail (every
column, type, nullability, FK, and delete rule) is in
`schema-inventory.json`; this document is the narrative summary.

## 1. Environment

`civicdemo` runs on **MariaDB 10.4.32**, InnoDB throughout. This matters
for Phase 1's design (`proposed-schema.md`):

- CHECK constraints are supported (MariaDB added them in 10.2.1) — usable for invariants.
- MariaDB's `JSON` type is a `LONGTEXT` alias with an automatic CHECK constraint, not a native binary JSON type — a `metadata` column will store and round-trip JSON correctly but is not natively indexable/queryable the way MySQL 8's JSON type is.
- InnoDB confirms `SELECT ... FOR UPDATE` row-locking is available for the posting service's locking strategy.

## 2. What already exists

No warehouse, bin, batch, serial, or ledger/movement table exists
anywhere in `civicdemo`'s schema today (confirmed via `SHOW TABLES LIKE`
across `%warehouse%`, `%batch%`, `%serial%`, `%ledger%`, `%movement%`).
**Phase 1 is greenfield for all of these** — no naming collisions or
legacy schema to reconcile against.

The existing inventory-adjacent tables are: `products`, `unit_types`,
`purchase_inventory_adjustment` (an adjustment "header"),
`purchase_stock_adjustments` (its per-product "lines"),
`purchase_stock_adjustment_reasons`, `purchase_product_histories` and
`purchase_inventory_histories` (audit-log tables), plus the ordinary
line-item tables (`purchase_items`, `order_items`, `estimate_items`,
`invoice_items`, `invoice_recurring_items`) that reference `products.id`
without touching any stock quantity themselves (confirmed no
stock-writing trigger exists on any of these — see
`stock-semantics-audit.md` for the code-level confirmation).

## 3. `products` — the current stock model, headline finding

**There is no "current stock" column on `products` at all.** The only
stock-shaped field is `opening_stock` (`int(11)`, nullable) — and, per
the code audit in `stock-semantics-audit.md`, this value is set once at
product creation and never updated again by any write path found. There
is no accessor, no computed property, and no cached "quantity on hand"
anywhere on the `Product` model itself (`app/Models/Product.php` was read
directly — its only inventory-related relation is `inventory()`, a
`hasMany` to `PurchaseStockAdjustment`; there is no `getStockAttribute()`
or equivalent). Whatever "current stock" a screen shows today must be
computed on demand by summing `purchase_stock_adjustments` rows —
confirmed against the actual controller code in `inventory-code-map.md`.

`opening_stock` is declared `INT`, not `DECIMAL` — **fractional opening
stock (e.g., 12.5 kg) cannot be represented in the current schema at
all.** `purchase_stock_adjustments.net_quantity` is `DOUBLE` (no fixed
precision/scale — floating point), while its sibling column
`quantity_adjustment` is `INT`. This is an internally inconsistent
precision model already, before Phase 1 adds anything — see §8 for the
resulting recommendation.

`products.type` is `enum('goods','service')`, defaulting to `'goods'`.
`products.track_inventory` is `enum('1','0')` — a boolean modeled as a
string enum, not a real boolean. Both matter for Phase 1: `type='service'`
and/or `track_inventory='0'` products should never generate stock
movements, and the posting service must check this explicitly rather than
assume every product line participates.

## 4. Uniqueness — a real gap, not just an audit note

`products.sku` has **no unique index of any kind** — not even a
non-unique index; it's a bare `varchar(191)` column, confirmed via
`SHOW INDEX FROM products` (only the primary key and foreign-key indexes
exist). Whatever SKU-uniqueness the UI implies today is enforced, if at
all, purely in application code. `unit_types` has the same gap: no
`(company_id, unit_type)` uniqueness, and no database-level guarantee
that only one row per company can have `default = 1`.

This is a direct, concrete precedent for the "overly broad uniqueness
mistake previously discovered" language in the Phase 1 brief (referring
to Phase A.1's corrected finding about the estimate-number constraint) —
here the situation is the *opposite* problem: a uniqueness guarantee that
was apparently *never* added at the database level, only assumed.
Phase 1's own tables must not repeat this — see `proposed-schema.md`'s
explicit constraint list.

## 5. Delete behavior — a concrete, current data-loss risk

`purchase_stock_adjustments.product_id` has an **`ON DELETE CASCADE`**
foreign key to `products.id` (confirmed via
`information_schema.REFERENTIAL_CONSTRAINTS`). **Deleting a product today
permanently destroys its entire stock-adjustment history**, with no
warning and no soft-delete recovery path (no table in this cluster has a
`deleted_at` column — every delete found is a hard delete). The same
`CASCADE` rule applies to `purchase_items` and `purchase_vendor_items`.

By contrast, the *sales*-side tables (`order_items`, `estimate_items`,
`invoice_items`) all use `ON DELETE SET NULL` on their `product_id`
foreign key — the line item survives, only the product reference is
nulled. This asymmetry (purchase side destroys history, sales side
preserves it) is an existing inconsistency, not something Phase 1
introduced, and is called out because the new `stock_movements` ledger
must not inherit the purchase-side behavior: a posted movement must
survive product/warehouse deletion by construction (see
`proposed-schema.md`'s FK design — `RESTRICT`, not `CASCADE`, on
anything a posted movement references).

## 6. Data volume in `civicdemo`

Effectively zero, consistent with every prior phase's findings for other
document types:

| Table | Rows |
|---|---|
| `companies` | 1 |
| `products` | 1 |
| `unit_types` | 1 |
| `purchase_inventory_adjustment` | 1 |
| `purchase_stock_adjustments` | 1 |
| `purchase_product_histories` | 1 |
| `purchase_inventory_histories` | 1 |
| `purchase_orders` | 0 |
| `purchase_items` | 0 |
| `purchase_bills` | 0 |
| `purchase_vendors` | 0 |
| `orders` / `order_items` | 0 / 0 |
| `estimates` / `estimate_items` | 0 / 0 |
| `invoices` / `invoice_items` | 0 / 0 |

The single `products` row (id 1) has `opening_stock = 25`. The single
`purchase_stock_adjustments` row has `net_quantity = 25`,
`quantity_adjustment = 0`, `status = 'converted'`, and a `date` matching
the product's creation date — this is strong evidence (confirmed against
code in `stock-semantics-audit.md`) that this row was **auto-generated to
record the product's opening stock**, not a manual adjustment a user
entered through the adjustment UI. `quantity_adjustment = 0` specifically
rules out this being a delta-style adjustment.

**Migration/backfill conclusion**: `civicdemo`'s own data volume is
trivial — a real migration script would touch at most one product's
worth of history here. The migration plan (`migration-and-cutover-plan.md`)
is nonetheless written for general production readiness, not sized to
this specific instance, since this codebase is a SaaS template deployed
to real customers with real data elsewhere.

## 7. Integrity checks — all clean

Every check below returned zero:

- Duplicate SKUs within the same company.
- The same SKU reused across different companies.
- `purchase_stock_adjustments.company_id` mismatched against its
  `product_id`'s own `company_id` (cross-tenant reference).
- Orphaned `products.company_id` (referencing a non-existent company).
- Orphaned `purchase_stock_adjustments.product_id` (referencing a
  non-existent product).
- Negative, fractional, zero, or null `opening_stock` (trivially true at
  n=1, not a strong signal either way — but recorded for completeness).

These are clean *because the data volume is near-zero*, not because the
schema enforces any of them (see §4) — this distinction matters: Phase 1
must not read "no violations found" as "no violation is possible."

## 8. Precision recommendation, informed by this profile

The current schema's quantity columns are inconsistent (`INT` on
`products.opening_stock` and `purchase_stock_adjustments.quantity_adjustment`,
`DOUBLE` on `net_quantity` and every item-table `quantity` column).
`DOUBLE` in particular accumulates floating-point rounding error under
repeated arithmetic — exactly the failure mode an immutable, summed
ledger is most exposed to over time. **Recommendation carried into
`proposed-schema.md`**: `stock_movements.quantity` (and any balance
projection) should be `DECIMAL` with an explicit, documented
precision/scale (e.g., `DECIMAL(15,4)`) sufficient for both whole-unit
goods and fractional-quantity goods (weight, length, volume), never
`DOUBLE`/`FLOAT`. This is a Phase 1 decision point, not yet finalized —
see the review-gate response, §17.

## 9. What Task 1 could not determine from data alone

Because `civicdemo` has essentially no purchase-order, purchase-bill, or
vendor-credit data, several behavioral questions (does a bill affect
stock? does a vendor credit reduce it? how does partial delivery post?)
could not be answered by inspecting rows — they are answered from code
in `stock-semantics-audit.md` instead, and flagged there as
code-derived, not data-confirmed, where no real transaction exists to
observe.
