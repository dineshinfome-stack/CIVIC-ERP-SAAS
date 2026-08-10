# Phase 1 — Foundation Schema Proposal (design only, not applied in Phase 0)

This proposes the additive migrations Phase 1 (warehouse-based inventory, a real stock ledger, opening-balance conversion) would need. Nothing here is applied in Phase 0 — no migration file exists yet. The design deliberately reuses patterns already validated and accepted in this codebase's other in-flight planning work (the Indian GST module plan): `HasCompany` on every new table, `DECIMAL(18,2)`/`DECIMAL(8,4)` precision, append-only event rows with a separate "current pointer" table rather than mutable status flags, and effective-dated master data instead of hardcoded business rules.

## Why a real stock ledger, not just more columns on `purchase_stock_adjustments`

Per `workflows.md`/`schema-audit.md`, today's inventory has **two structurally different, uncoordinated write paths** into `purchase_stock_adjustments` (the dedicated Inventory Adjustment flow, and an ad-hoc bump from `PurchaseOrderObserver` on delivery) with no shared invariant enforcing that `net_quantity` actually reflects the sum of all movements. Warehouses, serials, batches, and Delivery Challan/Goods Receipt (future phases) all need a single, append-only **stock movement ledger** as their common foundation — the same "immutable event + derived current position" pattern already proven out for GST's ITC event chain, applied here to inventory quantity/value.

## Proposed tables

### `warehouses`
`id`, `company_id`, `code`, `name`, `address_line`, `state_id` (nullable FK — deliberately reuses whatever `states` table the GST module plan introduces, rather than this phase inventing a second one), `country_id`, `is_default` (bool), `status` (`active`/`inactive`), audit fields (`added_by`, `last_updated_by`, timestamps). `HasCompany`. `UNIQUE(company_id, code)`.

### `warehouse_bins` (optional sub-location within a warehouse; schema-ready, not required for v1 of Phase 1)
`id`, `company_id`, `warehouse_id`, `code`, `name`, `status`. `HasCompany`. `UNIQUE(company_id, warehouse_id, code)`.

### `product_inventory_settings` (one row per product, replacing the current bare `products.track_inventory` flag with real configuration)
`id`, `company_id`, `product_id` (FK `products.id` — the canonical identity confirmed in `product-consolidation-plan.md`), `tracking_mode` (`none` / `quantity_only` / `serial` / `batch` — schema-ready for future phases, only `none`/`quantity_only` actually enforced in Phase 1), `valuation_method` (`fifo` / `weighted_average` — **a real, stated choice per product, not implied by whatever the last adjustment happened to compute**), `reorder_level` (nullable), `default_warehouse_id` (nullable FK). `HasCompany`. `UNIQUE(company_id, product_id)`.

### `stock_movements` — the ledger itself, append-only
```
id, company_id, product_id, warehouse_id,
movement_type (opening_balance / purchase_receipt / sales_issue / adjustment_increase /
    adjustment_decrease / transfer_in / transfer_out / reversal),
source_document_type (nullable - e.g. purchase_bill / sales_invoice / stock_adjustment /
    delivery_challan / goods_receipt - schema-ready for documents Phase 1+ introduces),
source_document_id (nullable),
posting_key (string, NOT NULL - see idempotency below),
quantity_delta (DECIMAL(18,4) - signed: positive for in, negative for out),
unit_cost (DECIMAL(18,2), nullable - required for valuation_method=fifo/weighted_average
    movements, null for pure quantity-only tracking),
value_delta (DECIMAL(18,2), nullable - signed, same sign convention as quantity_delta),
reverses_movement_id (nullable, FK -> stock_movements.id - see reversal model below),
movement_date (date), reason_id (nullable FK, reusing purchase's existing
    stock-adjustment-reason master data rather than inventing a parallel one),
note (nullable text), created_by, created_at
UNIQUE(company_id, posting_key)
```
**Append-only, exactly like the GST module's `gst_transaction_lines`**: no update/delete path. A correction is a new `reversal` movement referencing the original via `reverses_movement_id`, never an edit to `quantity_delta`/`value_delta` on an existing row. This is what finally gives quantity-vs-value adjustments (today's `purchase_stock_adjustments.type` split) and every future movement source (Delivery Challan, Goods Receipt, sales/purchase returns) **one shared, auditable trail**, instead of each document type inventing its own ad hoc stock-touching logic the way `PurchaseOrderObserver`'s delivery-triggered bump does today.

**Idempotent posting keys**: `posting_key` is a deterministic, caller-supplied string (e.g. `"purchase_bill:{id}:v{version}"`, `"stock_adjustment:{id}"`) with a real `UNIQUE(company_id, posting_key)` constraint — this is the structural fix for the "duplicate posting on retries" risk flagged in `transaction-safety-audit.md`: a retried request that attempts to post the same movement again hits a unique-constraint violation instead of silently double-counting stock, the same way `invoices.invoice_number`'s composite unique index already protects numbering today (see `schema-audit.md`).

### `stock_positions` — the derived "current balance" pointer table
```
id, company_id, product_id, warehouse_id,
quantity_on_hand (DECIMAL(18,4)), average_cost (DECIMAL(18,2), nullable),
stock_value (DECIMAL(18,2)), last_movement_id (FK -> stock_movements.id),
updated_at
UNIQUE(company_id, product_id, warehouse_id)
```
Exactly the same "immutable ledger + separate mutable pointer" split as the GST plan's `gst_current_transaction_snapshots` — `stock_movements` rows are never touched again after insert; `stock_positions` is the one row per product+warehouse that's genuinely allowed to change, recomputed (not hand-edited) from the ledger every time a movement posts, inside the same `DB::transaction()` as the movement insert. This directly replaces the current unenforced expectation that `purchase_stock_adjustments.net_quantity` "just happens" to stay correct.

### `stock_reservations` (schema-ready for Phase 1, needed once Delivery Challan exists)
`id`, `company_id`, `product_id`, `warehouse_id`, `reserved_quantity` (DECIMAL(18,4)), `source_document_type`, `source_document_id`, `status` (`active`/`released`/`fulfilled`), `expires_at` (nullable). `HasCompany`. Not consumed by anything in Phase 1 itself if Delivery Challan is deferred, but the table's existence lets `quantity_available = quantity_on_hand - SUM(active reservations)` be computed correctly from day one rather than retrofitted later.

### `stock_opening_balances` — the conversion entry point
```
id, company_id, product_id, warehouse_id,
quantity (DECIMAL(18,4)), unit_cost (DECIMAL(18,2), nullable),
as_of_date (date), status (draft / posted),
posted_movement_id (nullable, FK -> stock_movements.id - set once posting creates
    the corresponding opening_balance stock_movements row)
UNIQUE(company_id, product_id, warehouse_id)
```
One row per product+warehouse, entered once during Phase 1 rollout (or per-product as tracking is enabled), reviewed as `draft`, then **posted** — posting is the one action that writes the actual `stock_movements` row (`movement_type=opening_balance`) and flips `status=posted`, never re-postable (idempotent via the same `posting_key` mechanism: `"opening_balance:{id}"`).

## Precision/tenant-isolation standard applied throughout

Every table above uses `HasCompany` + a real `company_id` FK (per `tenant-isolation-audit.md`'s findings on where this app's existing Purchase-module tables have gotten this wrong — e.g. `purchase_vendor_items`). Every quantity column is `DECIMAL(18,4)` (finer-grained than money, since fractional units are common); every monetary column is `DECIMAL(18,2)`, matching the precision standard already adopted in the GST module plan — **not** the `double` type this app's existing tables use throughout (see `schema-audit.md`'s cross-cutting observations), since a new stock-valuation ledger is exactly the kind of table where float rounding drift is least acceptable.

## Migration order

1. `create_warehouses_table`, `create_warehouse_bins_table` (independent, no dependents yet)
2. `create_product_inventory_settings_table` (depends on `products`, `warehouses`)
3. `create_stock_movements_table` (depends on `products`, `warehouses`)
4. `create_stock_positions_table` (depends on `stock_movements`)
5. `create_stock_reservations_table` (depends on `products`, `warehouses`)
6. `create_stock_opening_balances_table` (depends on `stock_movements`, for the `posted_movement_id` FK)
7. A default `warehouses` row seeded per existing company (so existing `track_inventory=1` products have somewhere to attach a warehouse-scoped position without a forced UI migration step)

One focused migration per table, per this app's own established convention (confirmed in the GST module plan and consistent with `Modules/Purchase`'s existing migration granularity).

## Backfill strategy

**No automatic backfill in the migration itself** (consistent with governing rule 6 from the GST module plan, which applies equally well here: no silent historical reclassification). Instead:
1. Migrations create the tables, empty.
2. A default warehouse is seeded per company (step 7 above) — additive, no behavior change for companies not yet using warehouse-based inventory.
3. For each product with `track_inventory=1` and a nonzero `opening_stock` (today's flat field on `products`), an **explicit, admin-triggered** conversion step creates one `stock_opening_balances` row per product (defaulting `warehouse_id` to the seeded default warehouse, `quantity = products.opening_stock`), left in `draft` status for review before posting — never auto-posted.
4. `purchase_stock_adjustments` (today's table) is **left untouched and continues working exactly as it does now** — this is additive, not a replacement, until a company is deliberately migrated onto the new ledger. The two systems coexisting is acceptable for the same reason the GST module's `Tax`/JSON mirror coexists with the new `gst_transaction_lines`: the old path must show zero behavior change for anyone not opted in.

## Rollback strategy

Every migration in this batch is purely additive (new tables, no columns added to or dropped from existing tables) except the default-warehouse seed, which is reversible by truncating the seeded rows. Rolling back is therefore a standard `migrate:rollback` with no data-loss risk to existing `products`/`purchase_stock_adjustments`/orders/invoices — nothing existing is touched.

## Expected impact on existing modules

- **Zero impact** on core Sales (Order/Invoice/CreditNote) and existing Purchase flows in Phase 1 itself — none of these tables are wired into any existing controller/observer yet; wiring (e.g. Purchase Bill receipt posting a `stock_movements` row) is explicitly Phase 2+ work, not part of this proposal.
- **`purchase_stock_adjustments`'s two write paths** (dedicated controller vs. ad-hoc `PurchaseOrderObserver` delivery bump, per `code-map.md`/`transaction-safety-audit.md`) are the clearest future consumers of this ledger — migrating them onto `stock_movements` is the natural Phase 2 task that finally gives both paths one shared, auditable, idempotent posting mechanism instead of two.
- **Serial and batch tracking tables are deliberately NOT included** here beyond the `tracking_mode` enum placeholder on `product_inventory_settings` — per the original brief, they're marked as a future design appendix rather than built now:

### Future design appendix (not proposed for implementation yet)

`product_serials` (`id`, `company_id`, `product_id`, `serial_number`, `status` [`in_stock`/`sold`/`returned`], `current_warehouse_id`, `stock_movement_id` linkage) and `product_batches` (`id`, `company_id`, `product_id`, `batch_number`, `expiry_date`, `manufactured_date`) would each need their own `stock_movements`-referencing linkage table (a movement can affect one or many serials/one batch-quantity) — sketched here only so `tracking_mode`'s `serial`/`batch` values have a stated shape to grow into, not because this phase is designing them in full.
