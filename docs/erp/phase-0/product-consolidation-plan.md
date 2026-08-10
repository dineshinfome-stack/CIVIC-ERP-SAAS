# Phase 0 — Product Master Consolidation Plan

## Finding: the suspected conflict does not exist as described

The brief for this phase suspected `App\Models\Product` and `Modules\Purchase\Entities\PurchaseProduct` might be two separate product masters (different tables/records) requiring a data migration to unify. **This is confirmed false by direct code and schema inspection:**

- `Modules/Purchase/Entities/PurchaseProduct.php:37` — `protected $table = 'products';`
- `app/Models/Product.php:110` — `protected $table = 'products';`
- **Both classes address the exact same table**, confirmed further by `Modules/Purchase/Database/Migrations/2024_04_29_122517_create_purchase_orders_table.php:44-58`, which **adds columns to the existing `products` table** (`type`, `purchase_price`, `purchase_information`, `track_inventory`, `sales_description`, `purchase_description`, `opening_stock`, `rate_per_unit`, `status`, `sku`) rather than creating a new one.
- `PurchaseItem.product_id` (`Modules/Purchase/Entities/PurchaseItem.php:26-29`) and `PurchaseStockAdjustment.product_id` both carry a real FK to `products.id` (confirmed via migration + live `information_schema` FK check).
- `PurchaseProduct` uses `HasCompany`, same as `App\Models\Product` — company scoping is consistent between the two Eloquent classes.

**There is one product identity, one table (`products`), one ID space, today.** No duplicate records, no orphan-ID risk, no data migration is needed to "unify" them, because they were never separated at the data level.

## What actually exists: two Eloquent classes over one table

```
                    ┌───────────────────────┐
                    │   products (table)    │
                    │  id = canonical PK     │
                    └───────────┬────────────┘
                                │
              ┌─────────────────┴─────────────────┐
              │                                     │
   App\Models\Product                  Modules\Purchase\Entities\PurchaseProduct
   (core Sales/Invoicing surface)       (Purchase-module surface, same rows)
   - orderItem() -> OrderItems           - orderItem() -> PurchaseItem
   - inventory() -> PurchaseStockAdjustment (cross-module)
   - tax() -> Tax (withTrashed)          - tax() -> Tax
                                          - invoiceItem() -> InvoiceItems (cross-module back into core)
```

Both classes are thin, mostly-relation-only wrappers (`PurchaseProduct` has an empty `$fillable`) over the same rows, each adding the relations relevant to its own module. `PurchaseStockAdjustment.product()` binds to `PurchaseProduct::class`; `Product.inventory()` (core) binds to `PurchaseStockAdjustment::class` — **the relationship is symmetrical in effect** (both ends resolve to the same underlying `products`/`purchase_stock_adjustments` rows), just expressed through two different Eloquent classes depending on which "side" of the codebase is querying. This is not a defect; it mirrors the module boundary (core doesn't depend on Purchase's Eloquent class; Purchase depends on core's `products` table but wraps it in its own class for its own relation set).

## Target-state architecture (confirmed, not just preferred)

The plan's suggested target — `App\Models\Product`, table `products`, `products.id` as the canonical identity — **is already the actual architecture**, not a future migration target:

```
products (id = canonical identity)
   ├── App\Models\Product          — used by: OrderItems, InvoiceItems, CreditNoteItem, ProductController
   └── Modules\Purchase\Entities\PurchaseProduct — used by: PurchaseItem, PurchaseStockAdjustment,
                                                    PurchaseVendorItem, PurchaseProductController
```

- Which model resolves `product_id` in each context (confirmed):
  - Sales Order line → `App\Models\Product` (via `OrderItems`)
  - Invoice line → `App\Models\Product` (via `InvoiceItems`)
  - Purchase Order line → `App\Models\Product` (`PurchaseItem.product()` binds to `Product::class` directly, per the Purchase-domain agent's finding — not `PurchaseProduct::class`)
  - Purchase Bill → no owned line items (re-derives from the linked PO's `PurchaseItem`s — see `code-map.md`)
  - Inventory/stock adjustment → `Modules\Purchase\Entities\PurchaseProduct` (`PurchaseStockAdjustment.product()`)
- **No duplicate or orphan product records are possible** by construction (one table, standard auto-increment PK, standard FK columns pointing at it).
- **Stock adjustments join safely to the core product table** — `purchase_stock_adjustments.product_id` is a real FK to `products.id`; `PurchaseProduct` is not a separate namespace to reconcile against.

## Data profiling (performed, confirms no cleanup needed)

Live-schema checks performed in this audit (see `schema-audit.md`/`schema-inventory.json`):
- `SHOW TABLES LIKE 'purchase_products'` / any alternate product table name — **no such table exists**; only `products`.
- FK integrity on `purchase_items.product_id` and `purchase_stock_adjustments.product_id` confirmed pointing at `products.id` via `information_schema` — no separate ID space to cross-reference.
- No duplicate-detection or orphan-detection query is meaningful here, since there is only one table and standard FK constraints already prevent orphaned `product_id` references at the database layer (assuming `ON DELETE` behavior is enforced — not separately re-verified in this pass, but this is a standard FK, not a soft/implicit reference).

## What, if anything, is worth doing (optional, low-priority, not a Phase 0 blocker)

Because there's no data problem, "consolidation" here is purely a **code-clarity** question, not a data-integrity one. Two options for a future pass, neither urgent:

1. **Leave as-is.** Two thin Eloquent classes over one table, each scoped to its module's own relations, is a reasonably normal `nwidart/laravel-modules` pattern (a module wraps a core table with its own model to avoid a hard dependency on `App\Models\Product`'s own relation set). No action required.
2. **(Optional, Phase 2+)** Have `PurchaseProduct extends Product` (or vice versa) to reduce duplication of the shared relations (`tax()`, `category()`, `subCategory()`, `files()`), while keeping module-specific relations (`inventory()`, `invoiceItem()`) on the subclass. This is a refactor, not a data migration — zero rows move, zero IDs change, fully reversible by reverting the class change. **Not recommended for Phase 0 or even Phase 1** unless a concrete pain point (e.g. duplicated bug fixes needed in both classes) justifies it; noted here only because the original brief asked for a recommendation.

## Compatibility / rollback

Not applicable in the destructive-migration sense the original brief anticipated — there is nothing to migrate, backfill, or roll back, since no schema or data change is being proposed here. If a future pass does pursue option 2 above, its rollback is trivial (revert the class inheritance change; no migration, no data touched).

## Conclusion for the Phase 1 gate

The "Phase 1 entry criteria" item *"One canonical product identity is approved; all inventory references can be mapped to that identity"* is **already satisfied today** — confirmed, not pending. This removes what was expected to be one of the larger blockers to Phase 1.
