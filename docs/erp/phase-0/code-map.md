# Phase 0 — ERP Code Map

Scope: core sales/billing (`App\Models`), the `Modules/Purchase` package, and cross-cutting infrastructure. Compiled from direct code reading (see `baseline.md` for method) and cross-checked against the live `civicdemo` MySQL schema. `Modules/UniversalBundle/Modules/Purchase/*` is a byte-identical staging copy of `Modules/Purchase/*` and is excluded below as a packaging artifact, not separately-maintained logic.

## Product

| | |
|---|---|
| Table | `products` |
| Model | `App\Models\Product` (`app/Models/Product.php`) |
| Also addressed as | `Modules\Purchase\Entities\PurchaseProduct` — **same table**, see [product-consolidation-plan.md](product-consolidation-plan.md) |
| Tenant scope | `HasCompany` ✅ |
| Key relations | `tax()` → `Tax` (`withTrashed()`), `category()`/`subCategory()`, `unit()` → `UnitType`, `orderItem()` → `OrderItems`, `inventory()` → `PurchaseStockAdjustment` (Purchase module) |
| Controller | `app/Http/Controllers/ProductController.php` |
| Notable fields | `type` (goods/service — services excluded from stock checks), `hsn_sac_code`, `taxes` (JSON list of Tax IDs), `track_inventory`, `opening_stock` |
| Tests | None |

## Sales Order

| | |
|---|---|
| Table | `orders` / `order_items` |
| Model | `Order`, `OrderItems` (`app/Models/Order.php`, `OrderItems.php`) |
| Tenant scope | `HasCompany` ✅ |
| Controller | `app/Http/Controllers/OrderController.php` |
| Numbering | `Order::lastOrderNumber()` (`Order.php:120-123`) — `latest()->first()`, no company filter param, no DB unique index, client-trusted on POST (`OrderController.php:251`) |
| Side effects | Completing an order **auto-creates an invoice, marks it paid, creates a Payment** (`OrderController.php:267-278, 479-482, 765-784`); refund triggers `createCreditNote()` (`:878-978`) |
| Transactions | Item rows created in `OrderObserver::created()` outside any transaction; `createCreditNote()` commits before creating `CreditNoteItem` rows (`:940` commit, `:942-972` item loop after) |
| Duplicate logic | A second, independent order→invoice→payment implementation exists in `makeInvoice()` (`OrderController.php:693-763`, Stripe flow) and again in `app/Traits/MakeOrderInvoiceTrait.php:50` |
| Tests | None |

## Invoice

| | |
|---|---|
| Table | `invoices` / `invoice_items` |
| Model | `Invoice`, `InvoiceItems` |
| Tenant scope | `HasCompany` ✅ |
| Controller | `app/Http/Controllers/InvoiceController.php` |
| Numbering | `Invoice::lastInvoiceNumber($companyId=null)` (`Invoice.php:259-266`) — `orderBy('id','desc')->first()`; **8 call sites**, only 1 (`AutoCreateRecurringInvoices.php:136`) passes `$companyId`; client-trusted on POST (`InvoiceController.php:311,897`) |
| DB unique index | `unique(invoice_number, company_id)` — retrofitted 2022, confirmed live |
| Cross-tenant risk | `PublicUrlController.php:285` calls `lastInvoiceNumber()` from an **unauthenticated** route where `CompanyScope` is a no-op — see [tenant-isolation-audit.md](tenant-isolation-audit.md) |
| Tax calc duplication | 5+ independent reimplementations: `InvoiceController.php:553-589, 655-690, 1001-1038`; `HomeController.php:102-177` (public hash view); mirrored again for Credit Notes and Proposals |
| Totals | `sub_total`/`discount`/`total`/`due_amount` trusted from client POST, not server-recalculated (`InvoiceController.php:296-300, 878-882`) |
| Tests | None |

## Credit Note

| | |
|---|---|
| Table | `credit_notes` / `credit_note_items` |
| Model | `CreditNotes`, `CreditNoteItem` |
| Tenant scope | `HasCompany` ✅ |
| Controller | `app/Http/Controllers/CreditNoteController.php` |
| Numbering | `CreditNotes::lastEstimateNumber()` (`CreditNotes.php:221-224`) — `latest()->first()`; no DB unique index (confirmed live); `cn_number` also computed via `CreditNotes::count()+1` in `OrderController.php:896` — two different generation strategies for the same field |
| Transactions | `store()` commits header+invoice-status change at `:224`, **then** creates `CreditNoteItem` rows at `:226-253` (after commit) — partial-write risk confirmed |
| Inconsistency | `destroy()` allows deleting any invoice regardless of position (guard commented out), while `CreditNoteController::destroy()` still enforces "last record only" |
| Tests | None |

## Tax

| | |
|---|---|
| Table | `taxes` |
| Model | `Tax` |
| Tenant scope | `HasCompany` ✅, `SoftDeletes` ✅ |
| Fields | `tax_name`, `rate_percent` (string), `to_keep_under_total_payment` (added 2026-03-05) |
| Storage model | Flat single-rate; no CGST/SGST/IGST split, no jurisdiction, no HSN linkage at the Tax-model level |
| Snapshot behavior | **Not snapshotted** — line items store only a JSON array of Tax IDs (`taxes` string column on `order_items`/`invoice_items`/`credit_note_items`); rate/name resolved live via `taxbyid($id)->withTrashed()` at render time. Editing a Tax's `rate_percent` retroactively changes all historical documents referencing it. See [tax-audit.md](tax-audit.md). |
| Tests | None |

## Payment

| | |
|---|---|
| Table | `payments` |
| Model | `Payment` |
| Tenant scope | `HasCompany` ✅ (but `company_id` is derived from `Currency`'s company in `PaymentObserver::creating()`, not directly from the invoice) |
| Side effects | `PaymentObserver::created()`/`deleting()` recompute `Invoice.due_amount`/`status` and write `BankTransaction`/`BankAccount` balance rows — multiple related writes, no explicit transaction |
| Tests | None |

## Company / CompanyAddress

| | |
|---|---|
| Model | `Company` (tenant root, no `HasCompany`), `CompanyAddress` (`HasCompany` ✅) |
| Tax-identity fields | `CompanyAddress.tax_number`/`tax_name`, `Company` → `InvoiceSetting.gst_number`/`show_gst`/`hsn_sac_code_show` |
| Missing | No `state_id`/state field on `CompanyAddress`; no `states`/`regions`/`provinces` table anywhere in the app |

## Tenant-scoping mechanism (cross-cutting)

- `app/Traits/HasCompany.php` — registers `App\Scopes\CompanyScope` as a global scope in `booted()`.
- `app/Scopes/CompanyScope.php` — adds `WHERE {table}.company_id = {current company}` **only if** `auth()->hasUser()` is true. No-op in console/queue/unauthenticated contexts. Does not verify the table has a `company_id` column.
- Confirmed in use on all ERP-relevant models (Product, Order, Invoice, CreditNotes, Tax, Payment, and every top-level Purchase entity). Full audit in [tenant-isolation-audit.md](tenant-isolation-audit.md).

## `Modules/Purchase`

| Entity | Table | Tenant scope | Notes |
|---|---|---|---|
| `PurchaseProduct` | `products` (same as core `Product`) | `HasCompany` ✅ | Not a separate master — see [product-consolidation-plan.md](product-consolidation-plan.md) |
| `PurchaseVendor` | `purchase_vendors` | `HasCompany` ✅ | No `state`/`country`/`gstin` columns; address is free-text `billing_address`/`shipping_address`; no unique index |
| `PurchaseOrder` | `purchase_orders` | `HasCompany` ✅ | Numbering `MAX(purchase_order_number)`, no unique index, client-trusted on POST |
| `PurchaseItem` | `purchase_items` | `HasCompany` ✅ | `product_id` → `App\Models\Product` (confirmed via FK + relation) |
| `PurchaseItemTax` | `purchase_item_taxes` | via parent | Normalized tax pivot (unlike Vendor Credit items, see below) |
| `PurchaseBill` | `purchase_bills` | `HasCompany` ✅ | Header-only; **no owned line items** — re-derives tax/lines live from the linked PO's `PurchaseItem`s. `PurchaseBillItem` entity exists but has **no migration/table** and no usages — dead code. |
| `PurchaseVendorCredit` | `purchase_vendor_credits` | `HasCompany` ✅ | Numbering `MAX(credit_note_no)`; displayed number (`id`-based) and suggested-next number (`credit_note_no`-based) use **different sequences** |
| `PurchaseVendorItem` | `purchase_vendor_items` | **None — no `company_id` column, no `HasCompany`** | Loose JSON-string `taxes` column (not normalized, unlike PO/Bill). Confirmed tenant-isolation gap — see [tenant-isolation-audit.md](tenant-isolation-audit.md). |
| `PurchaseInventory` | `purchase_inventory_adjustment` | `HasCompany` ✅ | Header row; only entity in the module with an explicit `DB::transaction()` (no rollback on exception) |
| `PurchaseStockAdjustment` | `purchase_stock_adjustments` | `HasCompany` ✅ | `product_id` → `PurchaseProduct` (same `products` table); `type` enum `quantity`/`value` on one shared row shape |

Purchase module conventions: routes under `auth` middleware + per-controller module-license check (`abort_403(!in_array(PurchaseSetting::MODULE_NAME, ...))`); authorization via a custom `user()->permission('<slug>')` helper (All/Added/Owned/Both/None), not Laravel Policies; permission slugs seeded via a dedicated migration following the app's `{add|view|edit|delete}_{noun}` convention. No automated tests exist for this module. `Modules/*` is **not** included in the `phpstan.neon.dist` analysis paths.

## `Modules/EInvoice` (relevant to future GST planning)

Romania/EU e-Factura (UBL2/Peppol XML) sales-invoice exporter — hardcoded to the `Romania` XML generator regardless of company country, uses `electronic_address`/`electronic_address_scheme` (Peppol identifiers) and reuses `ClientDetails.gst_number` generically as a tax ID in the XML. **No IRN/QR/GSTN integration, no purchase-side e-invoicing.** Does not conflict with a future India-GST module's data model, but the `EInvoice`/`einvoice` module alias and route names are already taken — a future module should use a different name (e.g. `IndianGst`, as already planned).

## Other tenant-scoped master data referenced across ERP

`UnitType` (`unit_types`), `Currency` (`currencies`), `BankAccount` (`bank_accounts`) — all use `HasCompany`, all actively cross-referenced by Order/Invoice/CreditNote/Purchase entities.

## Permission convention

`{add|view|edit|delete}_{singular_noun}` for record-scoped CRUD (All/Added/Owned/Both/None), `manage_{noun}` / `view_{noun}_report` for binary feature permissions. Core permissions live in `App\Models\Module::MODULE_LIST`; module permissions are seeded via a dedicated migration (Purchase's pattern: `Modules/Purchase/Database/Migrations/2023_05_03_112230_add_role_and_permission_in_permission_table.php`).

## Static analysis / test coverage gaps

- `phpstan.neon.dist`: level 2/8, analyzes `app/*` only — **`Modules/*` is not statically analyzed at all**.
- `phpunit.xml`: no sqlite/in-memory test DB configured (commented out) and no `.env.testing` — tests run against the real MySQL connection unless a test class opts into isolation itself. `TestCase` base class has no `RefreshDatabase` trait.
- Existing tests (`tests/Unit/*`, `tests/Feature/*`): 8 files total, all unrelated to ERP (attendance, monitor screenshots, mobile app settings, framework placeholders). **Zero regression coverage for Product/Order/Invoice/CreditNote/Tax/Payment/Purchase.**
