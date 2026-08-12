# Phase 1 — Current Stock Semantics Audit (Task 2)

Reconciles `inventory-code-map.md`/`inventory-call-sites.json` (code) and
`inventory-data-profile.md` (data) into precise answers for what today's
fields actually mean, and enumerates every place stock can currently go
wrong. Where `civicdemo`'s near-zero data volume couldn't confirm a
behavior, that's stated explicitly rather than inferred.

## 1. Field-by-field semantics

**`PurchaseProduct::net_quantity` (`purchase_stock_adjustments.net_quantity`,
`double`)**: not a per-product running balance in the schema sense — it's
a per-*row* stored value, and which row is "the" current balance depends
entirely on which write path last touched it. For the auto-tracked row
(`type='quantity' AND inventory_id IS NULL`), it behaves as a true
running balance (incremented by W1). For manual-adjustment rows
(`inventory_id NOT NULL`), each row is its own historical entry — `net_quantity`
on THAT row represents what the user typed as "quantity on hand" at that
adjustment's moment, not a delta. There is no code anywhere that sums
manual-adjustment rows together to produce "current stock" — the closest
thing (Inventory Valuation report, REP3) just reads whichever row and
labels it "Stock on Hand," which only happens to be correct if there is
exactly one meaningful row.

**`purchase_stock_adjustments.type` (`enum('quantity','value')`)**:
confirmed via every write site — `'quantity'` means `net_quantity`/
`quantity_adjustment` are meaningful; `'value'` means `changed_value`/
`adjusted_value` are meaningful (a cost/price revaluation, not a
quantity change). It does **not** encode manual-vs-automatic — that
distinction is carried structurally by `inventory_id` (NULL = automatic,
set = manual), never by `type`.

**Automatic PO-delivery adjustment rows**: created/incremented only by
`PurchaseOrderObserver::incrementStockAdjustment()` (W1), only when
`delivery_status === 'delivered'` at save time, one row per
(company, product), locked and race-safe for concurrent deliveries but
**not idempotent against repeated saves of the same delivered order**
(confirmed reachable — see §4).

**Manual adjustment history**: every row created by
`PurchaseInventoryController::store()` (W2) — genuinely new rows per
submission, correctly distinguished from the automatic row by a non-null
`inventory_id`. This is real, intentional history, confirmed by
`PurchaseOrderObserver`'s own docblock (which documents a previously
reverted attempt to add a uniqueness constraint that would have made
recording a second manual adjustment for the same product impossible —
direct precedent for "avoiding the overly broad uniqueness mistake
previously discovered").

**When purchase stock becomes available**: only on `delivery_status`
transitioning to (or already being) `'delivered'` at the PO **header**
level — there is no per-line delivery status, so partial delivery (some
items received, others not) has no representation in the current schema
at all. Marking a PO delivered increments **every** item's product by
its full ordered quantity in one pass.

**Whether purchase bills affect stock**: **No, confirmed by code**
(`PurchaseBillController` has zero quantity/stock references and no
owned line-items table).

**Whether vendor credits reduce stock**: **No, confirmed by code**
(`VendorCreditController`'s quantity references are value computation
only).

**Whether sales orders reserve or issue stock**: **No, confirmed by
code** — zero stock interaction anywhere in the Order lifecycle
(creation, completion, refund, delete).

**Whether invoices issue stock**: **No — invoices only *check* stock,
never issue/decrement it.** `InvoiceController::store()`/`update()`
block the save if projected demand would exceed a computed available
figure, but nothing is ever subtracted from `net_quantity` when an
invoice is actually created or paid. "Committed" demand for future
checks is inferred **live**, each time, by re-summing unpaid invoice
items — never persisted as a reservation.

**How cancelled/deleted documents affect quantity**: confirmed, by code,
that **nothing reverses**. Deleting a delivered PurchaseOrder does not
undo its stock increment. Deleting/declining an Estimate, cancelling an
Order, deleting an Invoice — none touch stock, because none ever wrote
to it in the first place (there was nothing to reverse). The one
place deletion *does* touch stock is destructively: deleting a Product
CASCADE-deletes its entire adjustment history (schema-level, confirmed
in `inventory-data-profile.md` §5), and deleting a product that shares a
manual-adjustment batch header with other products cascades and destroys
those other products' history too (W5).

**Whether negative stock is permitted**: **Yes, by omission, not
design.** No `CHECK` constraint on `net_quantity`/`quantity_adjustment`
at the database level; no application-level `numeric`/`min:0` validation
on `opening_stock`, `quantity_on_hand`/`quantity_adjusted` (manual
adjustment form), or the PO-delivery increment's input (though W1 itself
only ever adds a positive delta, so *it* cannot independently drive a
row negative — a manual adjustment or opening-stock edit could).
`civicdemo`'s single real row (`net_quantity=25`) offered no data
evidence either way; this is a code-derived finding, not a
data-confirmed one.

**Whether stock is tracked for services/non-stock products**: No.
`type='service'` products are explicitly excluded from the Inventory
Adjustment product list (`PurchaseProduct::where('type', '!=',
'service')`) and are treated as always-available in the invoice
stock-availability check (only non-service product IDs are summed at
all). There is no third "non-stock goods" category — `track_inventory`
is the only other gate, and it's checked independently of `type`.

**Whether unit conversions exist**: No. `unit_id` on `products`/line
items is a plain reference to `unit_types`, with no conversion-factor
table or logic anywhere found. A product's unit is fixed; there is no
"receive in cases, issue in units" capability today.

**How partial receipt/delivery is represented**: it isn't. As noted
above, `delivery_status` is a single PO-header-level enum
(`delivered`/`delivery_failed`/`in_transaction`/`not_started`) — there is
no per-line quantity-received field distinct from quantity-ordered.
Marking a PO delivered posts the full ordered quantity for every line in
one pass; a real partial receipt (accepting 8 of 10 ordered units, say)
cannot be represented, only worked around by editing the PO's items
before marking it delivered — which is itself a data-integrity concern,
not a supported workflow.

## 2. Reconciliation with real data

`civicdemo`'s single `purchase_stock_adjustments` row
(`net_quantity=25`, `quantity_adjustment=0`, `status='converted'`, no
`reason_id`) matches the shape produced by Workflow 1 (opening-stock
creation via `PurchaseProductController::store()`), not a manual
adjustment (which would carry a `reason_id` and a real `inventory_id`
distinct from an opening-stock-only header) and not the auto-tracked
PO-delivery row (which requires a delivered PO — `civicdemo` has zero
purchase orders). This is consistent with the code-level finding and
gives no evidence of a real manual adjustment or PO delivery having ever
occurred in this environment — those behaviors are confirmed from code
alone, not from observed data, and are called out as such throughout
this document.

## 3. Every place current stock can go wrong — cross-referenced

| Failure mode | Where | Evidence |
|---|---|---|
| **Double-post** | `PurchaseOrderObserver::updated()` re-fires the increment on every save of an already-delivered PO, not gated on the status having just changed | W1, `inventory-call-sites.json` |
| **Become stale** | Four independent "stock on hand" formulas (raw column, live PO-vs-invoice aggregate, first-row-of-unordered-relation, separate committed-stock figure) never reconciled against each other | §7 of `inventory-code-map.md` |
| **Lost on rollback** | `PurchaseInventoryController::store()`'s manual `beginTransaction()`/`commit()` has no `try`/`catch`/`rollBack()` — an exception mid-loop leaves the transaction in an undefined open state rather than cleanly rolling back | W2 |
| **Race under concurrency** | Every write site except W1 is unlocked, read-then-write. `InvoiceController`'s stock check (R1) is a plain unlocked read — two concurrent invoice submissions can both pass the same "available" check | W2, W3, W4, R1 |
| **Cross tenant boundaries** | Not confirmed reachable in this audit (unlike Phase 0's `purchase_vendor_items` finding) — every write site derives `company_id` either explicitly (W1) or via the `HasCompany`/`company()` session convention (W2-W4), consistent with the rest of this codebase's established (if session-reliant) pattern. Flagged as a design requirement regardless: the new ledger must not rely on this pattern alone (architectural constraint) | `inventory-call-sites.json` |
| **Recalculated inconsistently** | The one-time backfill migration computed `net_quantity` from a *third* formula (`SUM(delivered PO) - SUM(invoiced)`), different from both live report formulas and from the row-level increment/adjustment model — never re-run, so any drift since is permanent | §4, `inventory-code-map.md` |
| **Change without an audit trail** | `PurchaseProductController::store()`/`update()`/`updateInventory()`'s unfiltered `->first()` lookups can silently overwrite a *different* row than the one the user intended to touch (W3/W4) — the row's history (if any) is simply overwritten, not preserved | W3, W4 |
| **Destructive delete cascade** | Product deletion CASCADE-deletes stock history at the DB level; a shared manual-adjustment header cascades across unrelated products (W5) | `inventory-data-profile.md` §5, W5 |
| **Silent bypass of the one existing safeguard** | Three separate invoice-creation paths (estimate-accept, REST API, recurring) never run the one stock-availability check that exists | GAP1, GAP2, GAP3 |

## 4. What this means for Phase 1's design

Every failure mode above is a **structural** consequence of five
uncoordinated write paths and four uncoordinated read formulas sharing
one table with no schema-enforced identity or invariant — not a
collection of independent small bugs to patch individually.
`proposed-architecture.md`'s `stock_movements` ledger (immutable,
`posting_key`-unique, one write path through one posting service) is
designed specifically to make every row in this table structurally
impossible, not just less likely.
