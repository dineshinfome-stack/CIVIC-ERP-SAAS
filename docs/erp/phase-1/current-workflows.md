# Phase 1 — Current Inventory-Relevant Workflows (Task 0)

Traced, request to final DB state, for every workflow that touches or
should touch stock. Companion to `docs/erp/phase-0/workflows.md` (which
traces the broader ERP surface at a point before this table's deeper
issues were found) — this document is scoped specifically to inventory.
Citations are to `inventory-call-sites.json`'s site IDs.

## Workflow 1 — Create a stock-tracked product

1. User submits the product form with `track_inventory` checked and an
   `opening_stock` value.
2. `PurchaseProductController::store()` saves the `products` row
   (`ProductObserver`/`PurchaseProductObserver` stamp `company_id`,
   `added_by`; no stock logic in either observer).
3. **Separately, unwrapped in any transaction** (site W3): a
   `purchase_inventory_adjustment` header is created, then a
   `purchase_stock_adjustments` row is found via an **unfiltered**
   `->where('product_id', ...)->first()` (which, for a brand-new product,
   finds nothing and creates fresh) with `net_quantity = opening_stock`,
   `status = 'converted'`.
4. **Outcome**: product exists with a stock row. **Risk**: if this is
   *not* a brand-new product (e.g., re-enabling tracking on an existing
   product that already has a manual-adjustment or auto-tracked row),
   step 3's unfiltered lookup can find and overwrite the wrong row (W3).

## Workflow 2 — Manual stock adjustment

1. User submits the "Add Inventory Adjustment" form for one or more
   products.
2. `PurchaseInventoryController::store()` opens
   `DB::beginTransaction()` (no `try`/`catch`), creates one
   `purchase_inventory_adjustment` header, then loops products creating
   **new** `purchase_stock_adjustments` rows (`inventory_id` set to the
   header) — genuinely new rows each time, not overwrites (W2).
3. `PurchaseInventoryObserver::saved()` logs generic audit-log rows to
   `purchase_inventory_histories`, reading straight from `request()`
   inside a model observer.
4. `DB::commit()`.
5. **Outcome**: N new adjustment rows, one shared header. **Risk**: no
   lock, no idempotency (a double-submit creates two full sets of rows);
   no rollback path on exception; the shared header becomes a
   cross-product cascade-delete liability the moment any one of its
   products is later deleted (W5).

## Workflow 3 — Purchase order delivery

1. User marks a `PurchaseOrder`'s `delivery_status` as `'delivered'`
   (on create, or via update) inside `PurchaseOrderController`'s own
   `DB::transaction($closure, DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS)`.
2. `PurchaseOrderObserver::created()`/`updated()` fires; for each PO item,
   `incrementStockAdjustment()` locks the parent `PurchaseProduct` row,
   then locks/finds-or-creates the one `type='quantity' AND inventory_id
   IS NULL` row for that product, and increments `net_quantity` by the
   item's ordered quantity (W1).
3. **Outcome**: the auto-tracked row's balance grows by the delivered
   quantity, race-safe against **concurrent** deliveries.
4. **Risk, confirmed reachable**: `updated()` re-runs this loop on
   **every** save of an already-`delivered` order — editing an unrelated
   field (e.g. a note) re-adds the same item quantities again. No
   "already posted this delivery" check exists. Deleting the PO
   afterward does not reverse the increment.

## Workflow 4 — Invoice creation with stock check

1. User submits an invoice with product lines, `do_it_later` at its
   default (`'direct'`).
2. If `module_enabled('Purchase')` and the user has the `purchase`
   module permission, `InvoiceController::store()` sums each
   non-service product's requested quantity, reads
   `SUM(purchase_stock_adjustments.net_quantity)` per product, subtracts
   a live re-sum of quantity already committed on other **unpaid**
   invoices, and blocks the save if projected demand exceeds the result
   (R1).
3. If the check passes (or doesn't run — see Workflow 5), the invoice
   and its `InvoiceItems` are created via `InvoiceObserver`. **Nothing
   is decremented from stock at any point** — the check is advisory
   only, re-evaluated fresh on every submission.
4. **Risk**: unlocked, unlocked TOCTOU race between two concurrent
   invoice submissions for the same product; a confirmed logic bug in
   `update()`'s equivalent guard (R1) can silently skip the block.

## Workflow 5 — Paths that bypass the invoice stock check entirely

Three independent code paths create invoices without ever running
Workflow 4's check:

- **`PublicUrlController::estimateAccept()`** (GAP1) — public,
  unauthenticated estimate-to-invoice conversion.
- **REST API** `POST api/v1/invoice` (GAP2) — no stock logic in the API
  controller at all.
- **`AutoCreateRecurringInvoices` scheduled command** (GAP3) — recurring
  invoice materialization.

All three copy item quantities into the new invoice with zero
stock-awareness.

## Workflow 6 — Product deletion

1. User deletes a product. `PurchaseProductController::destroy()`
   explicitly loops and deletes every linked `PurchaseInventory` header
   and `PurchaseStockAdjustment` row before deleting the product itself
   (redundant with, but matching the intent of, the DB-level `ON DELETE
   CASCADE` on `purchase_stock_adjustments.product_id`).
2. **Risk, confirmed reachable (W5)**: if the product's adjustment
   header is **shared** with other products (Workflow 2's batch
   submission pattern — confirmed live by `InventoryTableSeeder`, which
   attaches one header to 5 products per seed iteration), deleting this
   one product's header cascades and destroys the stock history of every
   other, unrelated product sharing that batch.

## Workflow 7 — Reading "current stock" for display

Four independent formulas, none reconciled against each other, coexist
live (`inventory-call-sites.json`'s `reports_and_dashboards`):

| Surface | Formula |
|---|---|
| Product grid "Stock on Hand" | First (unordered/unfiltered) row of the `inventory` relation |
| Inventory Summary report | `SUM(delivered PO item quantity) - SUM(unpaid/partial/paid invoice item quantity)`, floored at 0 |
| Inventory Valuation report | Raw `net_quantity` column, labeled "Stock on Hand" |
| Product overview page | Correctly filtered `->where('type','quantity')->latest()->first()` — the one right pattern |
| Product overview "Committed Stock" | A separate, independently-computed live `InvoiceItems` sum |

## Workflow 8 — What never happens today (confirmed absent, not assumed)

- No workflow reserves stock when a Sales Order is created or completed.
- No workflow issues/decrements stock when an invoice is paid.
- No workflow restores stock when an order is refunded, a credit note
  is issued, or an invoice/estimate/order is deleted.
- No scheduled job reconciles `net_quantity` against source transactions
  — the only such reconciliation ever performed was the one-time,
  already-run backfill migration (`inventory-code-map.md` §4).
- No workflow anywhere touches warehouse, bin, batch, serial, or
  reservation data, because none of that exists yet — confirmed clean
  slate (`inventory-code-map.md` §19).

## Reconciliation with `docs/erp/phase-0/workflows.md`

That document traces the broader ERP surface (15 workflows across
Sales/Invoice/Credit-Note/Purchase) at a point before this audit's
deeper Purchase-module findings (the unfiltered `->first()` collisions,
the non-idempotent PO-delivery re-fire, the shared-header cascade-delete
risk) were made. Nothing in this document contradicts it; this document
adds inventory-specific depth Phase 0's broader pass did not scope in.
