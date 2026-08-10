# Phase 0 — Tax Behavior Audit

Traced across Products, Sales Orders, Invoices, Credit Notes, Purchase Orders, Purchase Bills, Vendor Credits, PDF rendering, and reports. No GST engine is implemented in this phase — this document is diagnostic only.

## How tax IDs are stored

Every line-item table (`order_items`, `invoice_items`, `credit_note_items`, and — on the Purchase side — `purchase_vendor_items`) stores applied taxes as **a JSON-encoded array of `Tax` IDs in a plain `varchar(191)` string column** (`taxes`), decoded at read time via helpers like `InvoiceItems::decodeTaxIds()` (which also handles a legacy double-JSON-encoded format still present in some historical rows) and per-model `taxbyid($id)` lookups.

**One exception**: `Modules/Purchase`'s Purchase Order side (`purchase_items`) uses a **normalized pivot table**, `purchase_item_taxes` (`purchase_order_id`, `purchase_item_id`, `tax_id`), via `belongsToMany(Tax::class, 'purchase_item_taxes')`. This is the one place in the app where tax association is relational rather than JSON-in-string. **`purchase_vendor_items` (Vendor Credit lines) reverts to the loose JSON-string pattern**, despite being in the same module as the normalized PO pivot — an internal inconsistency, not a deliberate design split.

## Whether historical records depend on mutable tax masters — confirmed yes, this is the central finding

- **Tax rate is not snapshotted anywhere.** Only the Tax **ID** is persisted on a line item. Every render path (invoice/order/credit-note display, PDF generation, the public hash-based invoice view) calls `Tax::where('id', $id)->withTrashed()->first()` and uses that row's **current** `rate_percent`/`tax_name` at render time.
- **Consequence, stated plainly**: editing a `Tax` row's `rate_percent` after it has been applied to one or more finalized, historical documents **silently and retroactively changes the computed tax amount shown on every one of those historical documents** the next time they're viewed, re-PDF'd, or reported on. This is true even for `paid`/`closed` invoices.
- **Soft-delete does not protect against this.** `Tax` uses `SoftDeletes`, and every lookup path correctly uses `->withTrashed()` so a soft-deleted tax remains resolvable (good — a deleted tax doesn't break historical rendering). But soft-delete only prevents the tax from disappearing; it does nothing to prevent its `rate_percent`/`tax_name` from being edited in place while still active or even after being soft-deleted (a soft-deleted row can still be updated via `withTrashed()->update(...)` if any admin path allows that — not separately confirmed either way, but the schema provides no structural prevention regardless).
- **This is the single highest-impact tax-integrity finding in this audit.** It affects every document type uniformly (Order, Invoice, Credit Note, Purchase Order, Vendor Credit) because they all share the same `Tax` model and the same live-lookup pattern.

## When tax is calculated

**At render/display/PDF-generation time, not at document-save time.** The `taxes` column merely records *which* tax IDs apply; the actual amount (`quantity × rate × tax_rate/100`, with an `after_discount` variant) is computed fresh every time a document is shown, downloaded as PDF, or viewed via the public hash link — via five-plus independently-duplicated implementations of the same formula (see `code-map.md`/workflows.md): `InvoiceController.php` (×3), `HomeController.php` (invoice view + ×2 for proposals), `CreditNoteController.php` (×2), plus the Purchase-side equivalents in `PurchaseBillController.php`/`VendorCreditController.php`. **Totals stored on the header (`sub_total`/`total`) at save time are trusted from the client POST and are not the result of this same server-side calculation** — i.e., the persisted total and the later-displayed/PDF'd tax breakdown are not guaranteed to be derived from the same computation path, since one comes from the client and the other is recomputed server-side at render time.

## Before or after discount

A `calculate_tax` enum (`after_discount` / `before_discount`, default `after_discount`) exists on `credit_notes`, `invoices`, `purchase_orders` headers — **this choice is a genuine, respected per-document setting**, not hardcoded. Both branches are implemented across the duplicated calculation blocks (each of the 5+ copies independently implements both branches).

## Inclusive or exclusive

Not separately modeled — the app's tax model is exclusive-only (tax is added on top of `amount`); no "tax-inclusive pricing" toggle or amount-back-calculation was found anywhere in the tax-calculation code paths reviewed.

## Rounding

No explicit, centralized rounding policy. Individual calculation blocks apply ad hoc `round($x, 2)` at various points (confirmed in `InvoiceController::store()`/`update()` for header totals); the render-time tax-amount calculations were not confirmed to apply a single consistent rounding rule across all 5+ duplicated implementations (each is a separate hand-written copy, so any rounding inconsistency between them would not be caught by anything today — no test coverage exists, per `code-map.md`).

## Whether deleted taxes remain readable

**Yes**, confirmed via `withTrashed()` on every tax lookup path (`Product::tax()`, `*::taxbyid()` across `Product`, `OrderItems`, `InvoiceItems`, `CreditNoteItem`, and the Purchase-side equivalents). This part of the design is sound.

## Whether tax calculations are duplicated in controllers or views

**Yes, extensively — confirmed 5+ independent copies** of essentially the same formula:
1. `InvoiceController::domPdfObjectForDownload()`
2. `InvoiceController::domPdfObjectForConsoleDownload()`
3. `InvoiceController::show()`
4. `HomeController::invoice()` (public hash view, factored into a private helper but still an independent reimplementation)
5. `HomeController` proposal-rendering blocks (×2)
6. `CreditNoteController` (PDF + show, ×2 more)
7. Purchase-side equivalents in `PurchaseBillController`/`VendorCreditController` (not exhaustively counted, but confirmed present)

Each copy also independently re-implements the `taxListIncluded`/`taxListDeducted` split based on `Tax.to_keep_under_total_payment`.

## Whether GST concepts already exist

**Partially, and only at the "generic tax ID" level:**
- `hsn_sac_code` — present as a per-line string column on `Product`, every sales line-item table, every Purchase line-item table (confirmed via live schema + models). This part of GST readiness **is** present.
- `gst_number` — a generic string field on `ClientDetails` and `InvoiceSetting` (company-level), used as a loose "tax ID number" display field, **not** a validated GSTIN (no format/checksum validation found anywhere).
- `show_gst`/`hsn_sac_code_show` — display toggles on `InvoiceSetting`, controlling whether these fields render on documents; purely cosmetic, no calculation logic behind them.
- `tax_number`/`tax_name` — generic fields on `CompanyAddress`, same "loose tax ID" pattern as `gst_number`.

## What does NOT exist (confirmed via exhaustive grep, not assumed)

- **Zero matches anywhere in the codebase** for `cgst`, `sgst`, `igst`, `gstin` (as a distinct field/validated concept), or `place_of_supply`.
- **No structured state/jurisdiction reference** (`states`/`regions`/`provinces` table does not exist — confirmed via live `SHOW TABLES`). `ClientDetails.state` is free text; `CompanyAddress` has no state field at all (not even free text).
- **No CGST/SGST-vs-IGST split modeling of any kind** — the only way to approximate this today would be to create separate flat `Tax` rows (e.g. "CGST 9%"/"SGST 9%") and rely on the generic multi-tax JSON array, with no structural understanding that these two rows are two halves of one intra-state supply, nor any inter-state/intra-state determination logic.
- **`Modules/EInvoice` is unrelated** — confirmed to be a Romania/UBL e-Factura implementation (hardcoded to the `Romania` XML generator for every company), reusing `ClientDetails.gst_number` generically as a tax-ID XML field, with no IRN/QR/GSTN concepts. Does not provide any reusable GST logic.

## Recommendation (not implemented in this phase, per the mandatory working rules)

The duplicated tax-calculation logic is a strong candidate for a future **centralized tax-calculation service** (`TaxCalculationService`, analogous to what a GST module would need anyway) — but per the working rules, **code should only be extracted during Phase 0 if behavior can be proven identical with tests first**, and no such tests exist today for any of the 5+ duplicated implementations. Building that regression coverage is itself non-trivial (it requires characterizing the exact current behavior of each copy, including any subtle divergences between them that may already exist and are currently invisible for lack of tests). This is scoped as **Phase 1+ work**, not attempted here.

The tax-snapshot gap (rate not persisted on the line item) is the most consequential finding for any future GST work specifically: a GST engine's `gst_transaction_lines`-style immutable snapshot design (as scoped in the separate Indian GST module plan) is the correct fix for this class of problem — it should **not** be retrofitted onto the existing generic `Tax`/`taxes`-JSON model, which should be left untouched (per the additive-only governing rule) and continue serving non-GST companies exactly as it does today.
