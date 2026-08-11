# Phase A — Document Numbering Audit

**Status: current.** This document records the audit as originally performed (the defects found, call-site by call-site) plus the "Task 1 completion update" inline below confirming Invoice was subsequently fully migrated — nothing here is stale or superseded. All 6 in-scope document types are fully migrated; see `docs/erp/phase-a/numbering-design.md`'s "Rollout note" and `docs/erp/phase-a/final-report.md` for the phase-wide summary.

Full repository sweep for `count()+1`, `max()+1`, `latest()`/`orderByDesc()->first()`, `last*Number()` methods, number-format helpers, manual/custom numbers, public/API/import/recurring/command creation paths. Confirms and supersedes the numbering-relevant subset of Phase 0's `code-map.md`/`workflows.md` with method-by-method detail; nothing here contradicts Phase 0, it goes deeper specifically on numbering. Machine-readable version: [numbering-inventory.json](numbering-inventory.json).

## Universal pattern

Every document type in this app generates its "next number" via **an unlocked read of the current maximum, incremented in PHP, with no row lock and (mostly) no transaction** — never a database sequence, `AUTO_INCREMENT`-backed value, or `SELECT ... FOR UPDATE`. Two read strategies are used interchangeably with no apparent reason for the split:
- `orderBy('id', 'desc')->first()?->original_X_number ?? 0` (Invoice, Order\*, Estimate, Contract, CreditNote, Purchase*)
- `latest()->first()` (functionally identical to the above for these tables — `latest()` is Laravel's `orderBy(created_at, desc)` shorthand, **not** `orderBy(id, desc)`, so on a table where `created_at` and `id` insertion order could ever diverge — e.g. a bulk import backdating `created_at` — this reads a *different* "last" row than the `orderBy('id','desc')` variant used elsewhere; not currently exploited but a real semantic inconsistency)
- `orderByRaw('LENGTH(original_proposal_number) DESC')->orderBy(...)` (Proposal only — a string-lexical variant, uniquely fragile to padding-width changes)
- `max('column')` (Purchase Order/Bill/Vendor Credit only — Phase 0 scope, numeric columns so `max()` is at least type-correct, still unlocked)

**Most document types also follow "GET computes for display, POST trusts the client-submitted value verbatim"** — the number shown while filling out a create form is not what's actually saved; whatever the browser posts back is saved as-is, with no server-side re-validation that it's still the correct next number. Estimate and Estimate's edit form even expose the number as a freely-editable text input. The exceptions (server computes inside POST, never reads from request): Proposal, Estimate Request, the Recurring-Invoice "immediate invoice" path, and the `AutoCreateRecurringInvoices` console command.

## Per-document-type detail

### Invoice (Phase 0 scope, re-confirmed)
- Header table: `invoices`. Display: `invoice_number` (varchar, **UNIQUE(invoice_number, company_id)** — the one table with real DB protection). Raw sequence: `original_invoice_number` (varchar, no index).
- Generator: `Invoice::lastInvoiceNumber($companyId = null)` — `app/Models/Invoice.php:259-266`, `orderBy('id','desc')->first()`.
- Company-filtered: only when the caller passes `$companyId` explicitly — 2 of 9+ call sites do (`AutoCreateRecurringInvoices.php:136`, `PublicUrlController.php:285`, the latter fixed in Phase 0). All others rely solely on `CompanyScope`, which is a no-op without an authenticated user.
- Lifecycle: GET (`InvoiceController.php:132`) computes for display; POST (`:311`, `:897`) trusts `$request->invoice_number` verbatim. Exceptions computed entirely server-side: `EstimateController::accept()` (`:747`), `RecurringInvoiceController` immediate-invoice path (`:226`), `AutoCreateRecurringInvoices.php:136`, `MakeOrderInvoiceTrait.php:50`.
- Manual override: yes — same field the "auto" value populates.
- Assigned: at document creation (draft or final — this app has no separate "post"/"finalize" step distinct from create/update).
- Failed transactions: since there's no transaction wrapping number-read + insert, a failed insert (e.g. a later validation error inside the same request) does not "consume" a number in the sequence-counter sense (there is no counter) — but see Concurrency below.
- Concurrency: two simultaneous creates can both read the same `lastInvoiceNumber()`, both submit the same POST value; the `UNIQUE(invoice_number, company_id)` index makes the *second* insert fail with a DB error (visible 500, not silent duplication) — the only document type where a race produces a loud failure instead of silent data corruption.
- Cancelled/soft-deleted reuse: `invoices` has no `deleted_at` (hard delete only, per Phase 0); a deleted invoice's number is **not** excluded from being reissued, since `lastInvoiceNumber()` only looks at currently-existing rows — deleting the highest-numbered invoice and creating a new one would reissue the same number (allowed by the unique index only because the old row is truly gone).

**Task 1 completion update — the full, exhaustively re-confirmed call-site list** (an earlier pass of this document estimated "9+ call sites across 6 files"; re-auditing before implementation found the real number of distinct *code locations* is 8, plus one confirmed dead one, across 7 files/1 trait — fewer files than estimated because a shared trait covers 9 controllers at once, not because any site was missed):

1. `InvoiceController::store()` — was worse than assumed: no `lastInvoiceNumber()` fallback at all, `$request->invoice_number` trusted directly with zero computation. **Migrated.**
2. `InvoiceController::update()` — edit path, not creation; left untouched, matching the `PurchaseOrderController`/`PurchaseBillController` `update()` precedent (editing an already-assigned number is a different capability from allocating a new one, still backstopped by the unique constraint).
3. `InvoiceController::makeInvoice($orderId)` (the `:1414` site) — **confirmed dead code**: not present in `routes/web.php`, not called anywhere in `app/`. Left untouched and documented, not migrated — migrating unreachable code would be pure risk with no safety benefit. `OrderController::makeInvoice($orderId)` (see below) is the real, routed handler for the same-named action.
4. `OrderController::makeInvoice($orderId)` — routed at `orders/make-invoice/{orderId}` (Stripe order-payment flow). Had no `company_id` assignment or company-scoped lookup at all. **Migrated**, `company_id` now set explicitly.
5. `OrderController::makeOrderInvoice($order, $request)` — a controller method in its own right, **not** related to the trait below despite the identical name (no naming collision: `OrderController` does not `use` the trait). Called from both `OrderController::store()` and `changeStatus()`. **Migrated.**
6. `App\Traits\MakeOrderInvoiceTrait::makeOrderInvoice()` — confirmed shared by **9** payment-gateway controllers (`app/Http/Controllers/Payment/{Stripe,Square,RazorPay,Paystack,Paypal,Payfast,Mollie,Flutterwave,Authorize}*.php`), all webhook/callback-style endpoints. Had no `$companyId` argument at all (`Invoice::lastInvoiceNumber() + 1`) — in an unauthenticated webhook context `CompanyScope` is a no-op, so this was the same tenant-scoping defect class Phase 0 fixed in `PublicUrlController::estimateAccept()` (finding H1), just not caught for this call site at the time. **One fix here closes the gap for all 9 controllers**, with `$order->company_id` now passed explicitly.
7. `RecurringInvoiceController::store()` (immediate-invoice path). **Migrated.**
8. `AutoCreateRecurringInvoices::invoiceCreate()` (scheduled). Already correctly passed `$companyId` before this phase — the only such call site — but had no locking/transaction, so it could still race a manual immediate-invoice generation for the same recurring profile. **Migrated.**
9. `EstimateController::accept()` (`:747`, routed at `estimates/accept/{id}`) — the authenticated staff-facing equivalent of `PublicUrlController::estimateAccept()`; both convert an accepted estimate to an invoice, both had the same unprotected pattern nested inside an existing `DB::beginTransaction()`/`DB::commit()` with no rollback-on-exception path. **Migrated.**
10. `PublicUrlController::estimateAccept()` (`:285`) — public, unauthenticated, the single highest-risk call site (no auth barrier at all). Already had Phase 0's tenant-scoping fix; still fully unprotected against a concurrent double-submit before this phase. **Migrated**, with a dedicated real multi-process concurrency test.

**A previously-undocumented model-level interaction, found while designing the fix**: `App\Observers\InvoiceObserver::creating()` runs on *every* invoice creation regardless of call site — if `invoice_number` is numeric at that point it re-formats it via `Invoice::formatInvoiceNumber()` (which calls the same `NumberFormat::invoice()` the new service's `format()` also uses), and *always* derives `original_invoice_number` by stripping the prefix from whatever `invoice_number` ends up being. The fix accounts for this: the safe-allocation path sets `invoice_number` to the already-formatted string (non-numeric), so the observer's reformat branch is a no-op there; a purely-numeric manual override still gets reformatted by the observer exactly as it already did before this phase — unchanged behavior, not something this fix alters, per the "preserve existing manual/custom-number behavior" rule.

### Order (Phase 0 scope, re-confirmed)
- Header table: `orders`. Display: `order_number` (varchar). Raw sequence: `original_order_number` (varchar). **No unique index of any kind** (confirmed live in Phase 0 and re-confirmed in Step 4 below).
- Generator: `Order::lastOrderNumber()` — `app/Models/Order.php:120-123`, `latest()->first()` (i.e. `orderBy(created_at, desc)`, not `id`).
- Company-filtered: no — no call site passes a company id.
- Lifecycle: GET (`OrderController.php:106`) computes; POST (`:251`) trusts `$request->order_number`. Also computed server-side at `ProductController.php:430` (client-portal order creation).
- Manual override: yes (same editable field).
- Concurrency: fully unprotected — no DB constraint of any kind stops two simultaneous orders (same company or cross-company) from sharing a number.

### Customer Credit Note (Phase 0 scope, re-confirmed)
- Header table: `credit_notes`. Display: `cn_number` (varchar, **NOT NULL, but no unique index**). Raw sequence: `original_credit_note_number` (varchar).
- Generator: `CreditNotes::lastEstimateNumber()` — `app/Models/CreditNotes.php:221-224` (method name is a copy-paste leftover from `Estimate`, functionally operates on credit notes: `latest()->first()`). A **second, different** generator exists for the same field: `OrderController::createCreditNote()` uses `CreditNotes::count() + 1` (`OrderController.php:896`) — two different algorithms compute "the next cn_number" depending on which flow creates the credit note.
- Company-filtered: no.
- Lifecycle: GET computes (`CreditNoteController.php:73`, `:813`); POST trusts `$request->cn_number` (`:178`) / `OrderController::createCreditNote()` assigns its own `count()+1` result directly server-side.
- Manual override: yes, via the standard create form.
- Soft-delete: `credit_notes.deleted_at` exists (the only header table here with soft-delete) — a soft-deleted row is excluded from `latest()->first()` results by default (Eloquent's `SoftDeletes` auto-excludes trashed rows from normal queries), so its number **is** eligible for reuse, silently, the next time a credit note is created — a soft-delete-driven number-reuse case that doesn't exist for the hard-delete-only document types.

### Purchase Order / Purchase Bill / Vendor Credit (Phase 0 scope, re-confirmed)
- `purchase_orders.purchase_order_number` (**int**, unlike every other document's varchar), generator `PurchaseOrder::lastOrderNumber()` = `PurchaseOrder::max('purchase_order_number')` (`Modules/Purchase/Entities/PurchaseOrder.php:23-26`). No unique index.
- `purchase_bills.purchase_bill_number` (**int**), generator `PurchaseBill::lastPurchaseBillNumber()` = `max('purchase_bill_number')` (`Modules/Purchase/Entities/PurchaseBill.php:61-64`). No unique index.
- `purchase_vendor_credits.credit_note_no` (**varchar, nullable**), generator `PurchaseVendorCredit::lastVendorCreditNumber()` = `max('credit_note_no')` (`Modules/Purchase/Entities/PurchaseVendorCredit.php:28-31`). No unique index. The **displayed** number is a *different* value entirely (`id`-based, `getVendorCreditNumberAttribute()`) — confirmed Phase 0 finding, unchanged.
- All three: GET computes, POST trusts (`PurchaseOrderController.php:70`/`:164`, `PurchaseBillController.php:67`, `VendorCreditController.php:72`/`:287`). No company-id filtering anywhere (global scope only).

### Estimate — **new detail this pass**

> **SUPERSEDED/CORRECTED IN PHASE A.1** (`docs/erp/phase-a1/estimate-numbering-audit.md` "Headline correction"): the "Company-filtered: no" line below, and the description of the unique index as unscoped, are **factually wrong** — re-verified against the live schema and migration history during Phase A.1's own audit. Migration `2022_09_01_000000_add_company_id_in_all_table.php`, which **predates Phase A entirely**, had already replaced the original global `UNIQUE(estimate_number)` with a composite `UNIQUE(estimate_number, company_id)` (`estimates_estimate_number_company_id_unique`). `Estimate`'s `HasCompany` trait also applies an automatic `CompanyScope` global scope to every query, including the generator's own read. This section is kept as originally written, for the historical reasoning trail (it reflects a genuine miss during this audit pass, not a later regression), but should not be treated as accurate for the constraint/scoping claims specifically. The generator's *concurrency-safety* finding below (unlocked GET-then-trust) remained correct and was the actual defect Phase A.1 fixed.

- Header table: `estimates`. Display: `estimate_number` (varchar, **UNIQUE** — but nullable, so multiple `NULL` rows are permitted by MySQL's unique-index semantics, meaning this constraint doesn't actually guarantee "every estimate has a number," only "no two *non-null* numbers collide"). Raw sequence: `original_estimate_number` (varchar, no index).
- Generator: `Estimate::lastEstimateNumber()` — `app/Models/Estimate.php:154-157`, `orderBy('id','desc')->first()`.
- Company-filtered: no *(superseded — see correction note above: implicitly yes, via `CompanyScope`)*.
- Lifecycle: GET computes (`EstimateController.php:73`); POST trusts `$request->estimate_number` (`:185`) — and **the number field is fully editable on both create and edit forms**, more exposed to accidental/deliberate manual override than any other document type.
- `EstimateObserver::creating()` (lines 42-70) only reformats the number if `is_numeric($estimate->estimate_number)`; a non-numeric submitted value (e.g. an already-prefixed string, or garbage) is stored verbatim, and `original_estimate_number` is derived by a **naive string-replace** of the configured prefix+separator — if the submitted value doesn't contain that exact prefix+separator substring, the replace is a no-op and the *entire string* becomes `original_estimate_number`, which later gets `(int)`-cast by `lastEstimateNumber()` to `0` — silently resetting the effective sequence counter to zero for future estimates.
- REST API (`Modules/RestAPI`): `estimate_number` is **optional** in the API create request; if omitted, the observer's `is_numeric(null)` check fails, so no number is formatted and the estimate is saved with `estimate_number = null` — a real, reachable way to create numberless estimates today, via the API only.

### Estimate Request — **new detail this pass**
- Header table: `estimate_requests`. Display: `estimate_request_number` (varchar, **no unique index**). Raw sequence: `original_request_number` (varchar, no index).
- Generator: `EstimateRequest::lastRequestNumber()` — `app/Models/EstimateRequest.php:45-48`, `orderBy('id','desc')->first()`.
- Lifecycle: **computed entirely server-side inside POST** (`EstimateRequestController.php:73-90`) — no client trust, no observer involvement. The one document type in this audit where the number is neither client-editable nor GET-precomputed-then-trusted.

### Recurring Invoice — **new detail this pass**
- `invoice_recurring` (the schedule/template table) has **no number column at all** — it is not itself a numbered document. Numbering only happens on the **generated `Invoice` rows**, via the already-documented `Invoice::lastInvoiceNumber()`, from three independent call sites: the create-form GET estimate, the "immediate invoice" POST path (server-computed, not client-trusted), and the scheduled `AutoCreateRecurringInvoices` command (the one call site with correct explicit `$recurring->company_id` filtering). The command's per-recurrence loop (`for ($i = 0; $i < $numIterations; $i++)`) calls the invoice-creation path repeatedly with no lock between iterations, so a single command run generating multiple invoices for the same company is exposed to the same unlocked-read race as any other flow, just self-inflicted within one process rather than from concurrent HTTP requests.

### Proposal — **new detail this pass**
- Header table: `proposals`. Display: `proposal_number` (varchar, **no unique index**, added by a 2024 migration — not part of the original schema). Raw sequence: `original_proposal_number` (varchar, no index).
- Generator: `Proposal::lastProposalNumber()` — `app/Models/Proposal.php:118-125` — uniquely fragile: `orderByRaw('LENGTH(original_proposal_number) DESC')->orderBy('original_proposal_number','desc')->first()`, a **string-lexical** comparison relying on consistent zero-padding width; if the configured digit-padding (`proposal_digit` setting) ever changes, this can select the wrong "last" row.
- Company-filtered: no.
- Lifecycle: computed **entirely server-side inside POST** (`ProposalController.php:147-153`) — no client-editable number field exists on the create form, unlike Estimate.
- No dedicated `NumberFormat::proposal()` helper exists — the prefix+separator+zero-pad logic is duplicated inline in the controller, a further divergence from every other document type's pattern.
- Feeds ERP financials indirectly: converting a Proposal to an Invoice only flips `proposals.invoice_convert = 1`; the resulting Invoice's own number follows the standard (client-trusted) Invoice path, not anything Proposal-specific.

### Contract — **new find, not in the original 6-6 scope list, flagged for completeness**
- `Contract::lastContractNumber()` (`app/Models/Contract.php:175`), same `orderBy('id','desc')->first()` pattern, used in `ContractController.php:127` with the same GET-computes/POST-trusts semantics as Estimate. Not a financial/ERP posting document in the sense this phase is scoped to (no tax, no payment, no inventory effect) — **not migrated to the new sequence service in this phase**, noted here only so it isn't rediscovered as a surprise later.

### Payment / Expense — confirmed no numbering concern
- `payments`: no number column of any kind — identified only by auto-increment `id`. Uniqueness exists only on gateway-integration fields (`transaction_id`, `plan_id`, `event_id`), unrelated to document numbering.
- `expenses`: no voucher/expense-number field exists anywhere in the schema (confirmed across every migration that touches the table). Identified only by `id`.
- **Neither is in scope for Step 6's sequence-service integration** — there is nothing to migrate.

### Purchase stock adjustment reference number — confirmed manual-only
- `purchase_stock_adjustment.reference_number` is a free-text field the user types in; there is no generator, no prefix/digit setting, no sequence logic at all. Out of scope for Step 6.

## REST API numbering behavior (`Modules/RestAPI`)

- **Invoice**: `Modules/RestAPI/Http/Requests/Invoice/CreateRequest.php` makes `invoice_number` a **required** field — the API caller must supply the number outright; there is no server-side auto-generation in the API path at all. The generic `ApiController::store()` (vendor package) does a raw `fill(request()->all())` + `save()`, so `InvoiceObserver::creating()` still runs its usual formatting, but the *value* is 100% API-caller-controlled.
- **Estimate**: `Modules/RestAPI/Http/Requests/Estimate/CreateRequest.php` makes `estimate_number` **optional** — omitting it produces a numberless estimate (confirmed reachable, see Estimate section above).
- No REST API surface exists for Order, Proposal, Payment, or Purchase-module documents among the in-scope types.
- Both API entities re-guard `$fillable`/`$guarded = ['id']`, i.e. **every other column is mass-assignable from the raw API payload**, including `original_invoice_number`/`original_estimate_number` directly — an API caller could in principle submit a crafted `original_invoice_number` that doesn't match `invoice_number`, silently corrupting the basis for the next `lastInvoiceNumber()` computation. Not independently exploited/tested in this audit; flagged as a data-integrity risk adjacent to (but distinct from) the concurrency problem this phase targets.

## Existing uniqueness / cross-company collision summary

| Document | DB unique index today | Company-scoped? |
|---|---|---|
| Invoice | `UNIQUE(invoice_number, company_id)` | Yes — the only one |
| Estimate | `UNIQUE(estimate_number)` (nullable, global) | **No — global**, not company-scoped: two different companies cannot legally share an estimate number today, a real, currently-live cross-tenant collision risk on top of the concurrency problem |
| Order | none | n/a |
| Credit Note | none | n/a |
| Purchase Order | none | n/a |
| Purchase Bill | none | n/a |
| Vendor Credit | none | n/a |
| Estimate Request | none | n/a |
| Proposal | none | n/a |

Live counts/duplicates are profiled with real data in `numbering-data-profile.md` (Step 4) — this table is schema-level only.

## Whether numbering is assigned before or during "posting"

This app has no formal draft→finalized "posting" step distinct from create/update for any of these document types (unlike, say, an accounting ledger's post/unpost concept) — a number is assigned at `INSERT` time for every type, whether the resulting record is a draft, sent, or accepted/paid status. This matters for Phase A's design (Step 3): the sequence allocator must run inside the same transaction as the `INSERT`, not as a separate "reserve then post" step, since there is no separate posting step to hook into.
