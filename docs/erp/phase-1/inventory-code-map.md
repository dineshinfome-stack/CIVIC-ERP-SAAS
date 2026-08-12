# Phase 1 — Inventory Code Map (Task 0)

Full, independent, fresh audit of every inventory-related component in
this repository — not an assumption that any prior report was complete.
Method: two parallel full-codebase searches (one focused on
`Modules/Purchase`, one covering everything else), cross-checked against
direct reads of the most central files, and reconciled against
pre-existing Phase 0 documentation. Per-site technical detail (transaction
boundary, locks, idempotency, sign convention, tenant source, risk,
proposed ledger integration) lives in `inventory-call-sites.json`; this
document is the narrative map.

## Important: this is not a greenfield audit

`docs/erp/phase-0/` already contains a substantial, directly relevant
prior audit — `code-map.md`, `schema-audit.md`, `transaction-safety-audit.md`,
`tenant-isolation-audit.md`, `workflows.md`, `product-consolidation-plan.md`,
and, critically, **`phase-1-schema-proposal.md`** — a design-only (not
applied) proposal for exactly this ledger, explicitly named as "the
design starting point" in Phase 0's own `final-report.md` §10. This audit
does not re-derive that design from scratch; it verifies it against a
fresh read of the code and extends it where this phase's brief asks for
more than Phase 0 scoped (warehouse bins as first-class, source
document *and line* granularity, a full batch/serial design, a posting
service). Divergences and additions from Phase 0's proposal are called
out explicitly in `proposed-architecture.md`.

## 1. Headline finding

**Every stock-balance WRITE in the entire application lives inside
`Modules/Purchase`.** Outside it, exactly one stock-aware READ exists
(`InvoiceController`'s availability check) — it never writes anything,
and three separate paths bypass it entirely (estimate-to-invoice
conversion, the REST API, and scheduled recurring-invoice generation).
Sales Orders, Estimates, Credit Notes, Events/Listeners/Notifications,
the `ExternalOperation` outbox, and `CompanyObserver` all have zero
stock interaction, confirmed by directory-wide search, not sampling.

## 2. `App\Models\Product` / `Modules\Purchase\Entities\PurchaseProduct` / shared `products` table

One physical table, two thin Eloquent classes over it — already
conclusively established by Phase 0's `product-consolidation-plan.md`
("the suspected conflict does not exist"), re-confirmed here by direct
inspection of both model files. `App\Models\Product` is used by
Sales/Invoicing (`OrderItems`, `InvoiceItems`, `CreditNoteItem`);
`Modules\Purchase\Entities\PurchaseProduct` is used by `PurchaseItem`,
`PurchaseStockAdjustment`, `PurchaseVendorItem`. Both use `HasCompany`.
Neither carries a live "current stock" column or accessor — the only
stock-shaped field is `products.opening_stock` (see
`inventory-data-profile.md` §3), a one-time seed value, never a running
balance.

Two relation-level gaps found, not previously documented:
`PurchaseProduct::inventory()` (a `hasMany`) and `::quantityInventory()`
(a `hasOne`) are both **unfiltered and unordered** — `quantityInventory()`
in particular, as a `hasOne` with no `orderBy`, returns whichever row
MySQL happens to return first, not guaranteed to be the meaningful
`type='quantity'` row. `App\Models\Product::inventory()` has the identical
gap. This is the root cause of several of the reporting bugs in §7 below.

## 3. `products` type/SKU/unit/stock fields

`type` is a hard `enum('goods','service')` — the sole non-stock category
is `service`; there is no "digital"/"non-tracked" third option at the
schema or validation layer (`StorePurchaseProductRequest`/`UpdateRequest`
both enforce `in:goods,service`). `track_inventory` is `enum('1','0')` —
a boolean modeled as a string enum, consistent with the same pattern
flagged for `purchase_information` in Phase 0's `schema-audit.md`.
`sku` has **no unique index at all** (confirmed via `SHOW INDEX`, see
`inventory-data-profile.md` §4) — whatever uniqueness the UI implies is
enforced, if at all, purely in application code, never at the database.
`unit_id` is a real FK to `unit_types`, which itself has no
`(company_id, unit_type)` uniqueness or single-default enforcement.

## 4. `PurchaseStockAdjustment` / `purchase_stock_adjustments`

The central, most heavily-audited table. **Confirmed to be a genuine,
intentional one-to-many, multi-row-per-product table** in the current
(already-once-remediated) code: manual adjustments
(`PurchaseInventoryController::store()`, call site W2) always create a
**new** row per submission, with `inventory_id` pointing at a real
`purchase_inventory_adjustment` header; the automatic PO-delivery
increment (`PurchaseOrderObserver::incrementStockAdjustment()`, W1)
targets **one specific row per product** (`type='quantity' AND
inventory_id IS NULL`) and increments it in place, under
`lockForUpdate()`. This distinction — `inventory_id IS NULL` vs. a real
value — is the load-bearing invariant the whole table depends on, and it
is **not enforced by the schema**, only by each write site's own
discipline.

That discipline is broken in two places, found in this audit and not
previously documented: `PurchaseProductController::store()`/`update()`
(opening stock, W3) and `::updateInventory()` (W4) both look up the
row to touch via a **bare `->where('product_id', $id)->first()`**, with
no `type` or `inventory_id` filter — meaning either can find and silently
overwrite the auto-tracked PO-delivery row (W1's), corrupting its
`inventory_id IS NULL` invariant so the next delivery creates a second,
orphaned auto-row instead of finding the first one. See
`inventory-call-sites.json` sites W3/W4 for full detail, and
`stock-semantics-audit.md` §3 for the reconciliation against real data.

A one-time, already-run, non-repeatable backfill migration
(`Modules/Purchase/Database/Migrations/2026_04_14_090001_backfill_inventory_net_quantity_from_transactions.php`)
previously collapsed this table to one row per product and recomputed
`net_quantity` from `SUM(delivered PO quantities) - SUM(invoiced
quantities)` — a **third**, one-time-only formula, distinct from both
the live formulas in §7 and from the row-level `net_quantity`/
`quantity_adjustment` model. Its existence, and an earlier reverted
attempt at a `UNIQUE(company_id, product_id, type)` constraint
(documented in `PurchaseOrderObserver`'s own docblock as "wrong... has
been reverted"), is the concrete precedent behind this phase's
instruction to avoid "the overly broad uniqueness mistake previously
discovered."

## 5. `PurchaseInventoryController`

The dedicated manual-adjustment surface (`store()`, `changeStatus()`,
`destroy()`, read-only `show()`/`adjustInventory()`). `store()` uses a
manual `DB::beginTransaction()`/`commit()` with **no `try`/`catch`, no
rollback path, and no row locking** — the one flow Phase 0's
`transaction-safety-audit.md` already flagged as needing a rollback
safety net, still unaddressed. It does not use the
`DB::transaction($closure, DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS)`
retry pattern this codebase already established for numbering/posting
elsewhere (Phase A). Full method-by-method table in
`inventory-call-sites.json`.

## 6. `PurchaseOrder` and its observer

`PurchaseOrder` itself carries no stock fields. `PurchaseOrderObserver`
is the sole place a PO's `delivery_status` transitioning to (or already
being) `'delivered'` triggers a stock write — see W1. Confirmed, newly
in this audit: `updated()` re-runs the increment loop on **every** save
of an already-`delivered` order, not gated on the status having just
*changed* — editing an unrelated field on a delivered PO silently adds
its item quantities to stock again. Deleting a delivered PO
(`deleting()`, `:416-426`) does not reverse the increment — stock stays
permanently inflated after the delivery it came from is deleted.

## 7. Purchase bills and vendor credits

Confirmed, by full-file search, to have **zero** stock/quantity
interaction. `PurchaseBillController` has no owned line-items table at
all (re-derives display data from the linked PO's `purchase_items`).
`VendorCreditController`'s `quantity` references are credit-value
computation only. This directly answers two of Task 2's questions:
purchase bills do not affect stock today; vendor credits do not reduce
stock today.

## 8. Order completion and invoice creation

Sales `Order`/`OrderController`/`OrderObserver`/`MakeOrderInvoiceTrait`:
zero stock references anywhere, including completion, refund-to-credit-
note, and delete. `InvoiceController::store()`/`update()` contain the
**one** stock-aware read in the entire non-Purchase codebase — a
read-only availability check, not a write, gated behind
`module_enabled('Purchase')` + a permission + a hidden form field
defaulting to (but overridable away from) the checked state. Confirmed
logic bug in `update()`'s guard (`!empty($check && $productId)` — boolean
AND, not an array-emptiness test; see `inventory-call-sites.json` R1).
No transaction, no lock — a TOCTOU race between two concurrent
submissions. `InvoiceController.php` has a compile-time
`use Modules\Purchase\Entities\PurchaseStockAdjustment;` — a core
controller depending on a module's internal Entity class, a coupling
Phase 1's posting service removes.

## 9. Estimates and estimate items

Zero stock interaction anywhere, including on delete/decline
(`EstimateObserver`). `PublicUrlController::estimateAccept()` — the
public, unauthenticated estimate-to-invoice conversion — copies item
quantities into the new invoice **without ever running
`InvoiceController`'s availability check** (it's a structurally separate
code path). An estimate can be accepted into an invoice for quantities
that direct invoice creation would have blocked.

## 10. Stock-related services, traits, helpers

**None exist.** No `StockService`, `InventoryCalculator`, or similar
class anywhere in `app/Services`, `app/Traits`, `app/Helper`. Every
stock computation found is inlined separately in whichever
controller/observer/datatable needed it — the direct cause of §12's
conflicting-formula problem.

## 11. Product import/export

`app/Imports/ProductImport.php` declares exactly 7 importable columns
(`product_name`, `price`, `unit_type`, `product_category`,
`product_sub_category`, `sku`, `description`) — **no stock/quantity
field is importable**. Bulk import never touches stock. No
`ProductExport` class exists.

## 12. Seeders

`ProductTableSeeder` creates plain products, no stock rows.
`Modules/Purchase/Database/Seeders/InventoryTableSeeder.php` creates 5
iterations, each with **one shared `PurchaseInventory` header reused
across 5 random products** — this is the exact shape that makes the
cross-product cascade-delete risk (W5) reachable even from demo data,
and it seeds `status` randomly (draft/converted), not consistently.
`PurchaseOrdersTableSeeder` never sets `delivery_status` to `delivered`
— seeded purchase orders never exercise the W1 auto-increment path at
all, a gap for anyone using seed data to validate migration/backfill
logic.

## 13. API routes and controllers

`Modules/RestAPI/Http/Controllers/ProductController.php` is a thin
generic-CRUD wrapper with no stock logic; `opening_stock`/
`track_inventory` aren't even in its default/filterable field sets. No
`Purchase*`/`Vendor*`/`Bill*` REST controller exists at all. The REST
API's `InvoiceController`/`EstimateController` have zero stock
references — confirming GAP2 in `inventory-call-sites.json`.

## 14. Scheduled jobs and commands

No cron/scheduled command/queued job anywhere recalculates,
reconciles, or touches stock. `purchase_stock_adjustments.net_quantity`
is never recomputed from source transactions except by the one already-
run backfill migration (§4) — there is no ongoing reconciliation
mechanism today.

## 15. Reports and dashboards reading quantity

At least **four independently-computed, uncoordinated definitions** of
"stock on hand"/"committed stock" coexist live: an unordered-first-row
read of the adjustment relation (product grid), a `purchase_items −
invoice_items` live aggregate (Inventory Summary report), the raw
`net_quantity` column (Inventory Valuation report), and a fourth,
separately-implemented "committed stock" figure on the product overview
page. Full detail in `inventory-call-sites.json`'s
`reports_and_dashboards` section. This is the single clearest piece of
evidence for why a real, single-authority balance projection is needed.

## 16. Stock validation

The only stock-availability validation anywhere in the codebase is the
inline check in `InvoiceController` (§8) — not a `FormRequest` rule.
Directory-wide search of `app/Http/Requests` for `stock`/`quantity`
returned zero matches. Order/Estimate/RecurringInvoice creation have no
stock validation of any kind.

## 17. Delete/restore behavior

No soft-delete convention exists anywhere in this cluster of tables
(confirmed in `inventory-data-profile.md` §5 — no `deleted_at` column on
any of `products`, `purchase_orders`, `purchase_items`, `order_items`,
`estimate_items`, `invoice_items`, `purchase_stock_adjustments`,
`companies`). No observer, for Product, Order, Invoice, Estimate, or
PurchaseOrder, reverses or adjusts stock on delete. Deleting a Product
CASCADE-deletes its entire stock history at the database level (see
`inventory-data-profile.md` §5); deleting a delivered PurchaseOrder
leaves stock permanently inflated with no reversal. `CompanyObserver::deleting()`
cleans up only file storage and notifications — no ERP table cascade is
performed at the application layer; whatever tenant-scoped cleanup
happens relies entirely on DB-level FK behavior.

## 18. Notification and external-operation side effects

`app/Events`, `app/Listeners`, `app/Notifications` — zero stock-related
matches. `ExternalOperation`'s operation-type constants are exhaustively
PO-item-image-upload, invoice QuickBooks sync, invoice calendar sync,
and payment-receipt upload — no stock-related operation type exists.

## 19. Pre-existing warehouse/bin/batch/serial/ledger code

**Confirmed clean slate**, by exhaustive search (both agents,
independently, plus the direct schema check in `inventory-data-profile.md`
§2). No `warehouses` table, model, or field anywhere. "Batch" hits are
exclusively Laravel's job-batching for CSV imports, unrelated. "Serial"
hits are `Modules/Asset`'s company-physical-asset serial numbers
(laptops etc.) — a different domain, no product/stock relationship, safe
to ignore. No `Lot` concept. No `ledger`/`movement`/`stock_movement`
table or model exists except in the not-yet-implemented
`docs/erp/phase-0/phase-1-schema-proposal.md` design document itself.
**Phase 1 has zero naming or schema conflicts to reconcile.**

## 20. Conclusion feeding Task 2/3

The current system's core problem is not any single bug — it is that
**five structurally different write paths** (W1-W5) and **four
structurally different read formulas** (REP1-REP4) all target or derive
from the same table with different, undocumented assumptions about row
identity, none of them enforced by the schema. `stock-semantics-audit.md`
reconciles this against real data; `proposed-architecture.md` explains
precisely how the new ledger's invariants (one movement per posting key,
immutability, an explicit derived balance) structurally close every one
of these gaps at once rather than patching each write site individually.
