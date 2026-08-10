# Phase 0 — Final Report

Branch: `feature/erp-phase-0-foundation`, base commit `80f8fbe`. Updated after closing Phase 0's critical exit blocker (finding C1, `purchase_vendor_items` tenant isolation) and a subsequent pre-commit code review pass.

## 1. Executive summary

**Status: Ready, with a known test-infrastructure defect.**

Phase 0's one CRITICAL finding — `purchase_vendor_items` having no tenant-isolation mechanism at all, including two confirmed, reachable, exploitable cross-tenant IDORs — is fully resolved: schema fixed (additive, reversible, backfilled, validated), model/observer fixed, all 5 identified call sites corrected or hardened, and covered by 10 regression tests, all passing against an isolated database. A subsequent code review raised four specific verification points (route CSRF exposure, migration-halt ordering, rollback ordering, observer overwrite risk); all four were checked, one required a real additional fix (the `GET`-route CSRF gap), one required a real observer-behavior fix (don't clobber an explicitly-set `company_id`), and two were confirmed already correct. See §3 and §8 for detail. This was the explicit exit blocker for Phase 0 and it is now closed.

The **known test-infrastructure defect**: `php artisan migrate:fresh` cannot currently complete against this codebase on **any** database, due to a pre-existing bug in an old SuperAdmin/Paystack migration, unrelated to anything in Phase 0's scope. This blocks running the *existing* PHPUnit suite in full (via `RefreshDatabase`) until repaired. It does not block inventory architecture or Phase 1 design work, but should be fixed before CI or new-developer onboarding depends on fresh database creation — see §10.

What else remains open is lower severity and was already correctly scoped as follow-up work: numbering has almost no DB-level uniqueness protection outside `invoices` (documented, not fixed — its own "Phase A" effort, recommended as the next task), a few multi-record writes elsewhere in the app are still non-atomic (documented, not fixed), and console/queue-job company-scoping wasn't exhaustively audited beyond the one confirmed-correct call site. None of these block Phase 1 from starting.

## 2. Existing ERP capability matrix

| Module | Status | Notes |
|---|---|---|
| Inventory (basic) | Partial | `purchase_stock_adjustments` exists with quantity/value tracking, but two uncoordinated write paths mutate it with no shared invariant (see `transaction-safety-audit.md`). No warehouses, no real ledger. |
| Serial tracking | Missing | Not present anywhere in the schema. |
| Batch tracking | Missing | Not present anywhere in the schema. |
| Sales (Order/Invoice) | Existing and reusable, needs refactoring | Functionally complete and in active use; numbering/transaction-safety issues documented in `transaction-safety-audit.md` should be fixed before heavy new load is placed on it. |
| Delivery Challan | Missing | No such document exists. |
| Return DC | Missing | No such document exists. |
| Invoice | Existing and reusable | The most hardened document type in the app (real DB unique constraint on numbering, unlike everything else). |
| Purchase (PO/Bill/Vendor) | Existing and reusable | Functionally complete; Bill has no owned line items (re-derives from PO live), numbering is unprotected. Vendor Credit's tenant-isolation gap is now fixed (was the largest defect in this module). |
| Goods Receipt | Missing | Delivery-triggered stock bump inside `PurchaseOrderObserver` is a partial, ad hoc substitute, not a real document. |
| Debit Note | Missing (sales side) | No sales-side debit note document exists (confirmed also in the separate Indian GST module plan). Purchase-side `PurchaseVendorCredit` is a real, working analogue for the *purchase* direction. |
| Credit Note | Existing and reusable, needs refactoring | Functional; had a confirmed pre-fix partial-write risk (now fixed) and still has no DB unique index on `cn_number`. |
| GST | Missing (generic tax only) | `hsn_sac_code` present everywhere; no CGST/SGST/IGST split, no GSTIN validation, no place-of-supply, no structured state reference. See §7. |

## 3. Critical findings

### CRITICAL — RESOLVED: `purchase_vendor_items` had no tenant-isolation mechanism
- **Confirmed root cause**: the table had no `company_id` column at all, `PurchaseVendorItem` didn't use `HasCompany`, and the model's item-creation code (`PurchaseVendorCreditObserver::created()`) never set any company association in the first place — there was nothing to scope by, not just a missing filter.
- **Exhaustive call-site audit** (this pass) found **5 call sites**, of which **2 were genuine, reachable, exploitable cross-tenant IDORs**, not merely theoretical gaps:
  1. `PurchaseVendorCreditObserver::updated()` — `PurchaseVendorItem::find($invoice_item_id)` where `$invoice_item_id` came directly from `request()->item_ids`. An attacker could submit another company's real item id and have it **silently reassigned** (its `credit_id` and every field overwritten) into their own vendor credit — a takeover, not just a read.
  2. `VendorCreditController::deleteCreditItemImage()` — reachable at `/account/vendor-credits/delete-image?invoice_item_id=<any id>` via a plain `GET` request (no ownership check *and* no CSRF protection, since GET isn't covered by Laravel's `VerifyCsrfToken` middleware — a state-changing delete triggerable by a bare link/`<img>` tag). Any authenticated user of any company could delete another company's uploaded file and DB row by guessing/enumerating an id.
  3. `duplicateImageStore()`'s `image_id` lookup — would copy another company's uploaded file's bytes into the current company's item.
  4–5. `show()`/`domPdfObjectForDownload()`/the stale-item cleanup query — already safe by inheritance (parent already company-scoped), hardened anyway for defense-in-depth.
- **Business impact**: real, not theoretical — #1 and #2 required nothing more than a normal authenticated account with Purchase-module access and the ability to guess/enumerate a small integer id.
- **Fixed this pass?** **Yes, fully**, including a follow-up code-review pass before commit. Schema (two additive/reversible migrations: nullable `company_id` + index, then backfill → validate → `NOT NULL` + FK), model (`HasCompany`, guarded mass assignment), new observer (`PurchaseVendorItemObserver`, stamps `company_id` only when not already explicitly set, with a defensive parent-mismatch check), all 5 call sites corrected/hardened, and `deleteCreditItemImage()`'s route changed from `GET` to `POST` (gaining CSRF protection from the existing `web` middleware group; confirmed via repo-wide grep that no first-party frontend code calls this route, so nothing was broken). See "Code review follow-up" in `tenant-isolation-audit.md` for the full verification of all four review points raised.
- **Test coverage**: `tests/Feature/PurchaseVendorItemTenantIsolationTest.php` (8 tests: cross-company read, update-hijack prevention, delete-IDOR prevention in both directions, route rejects `GET`, listing exclusion, correct stamping on create, explicit `company_id` not overwritten) + `tests/Feature/PurchaseVendorItemsBackfillMigrationTest.php` (2 tests: backfill correctness, ambiguous-row halt). All passing.
- Full detail, including the exact query before/after for every call site: `tenant-isolation-audit.md`.

### HIGH — `Invoice::lastInvoiceNumber()` called unscoped from a public, unauthenticated route
- **Evidence**: `PublicUrlController.php:285`, `CompanyScope` is a no-op without an authenticated user.
- **Business impact**: computed "next invoice number" for the estimate-acceptance flow used the platform-wide max across every company, not the estimate's own company.
- **Fixed?** **Yes** (prior Phase 0 pass). **Test coverage**: `tests/Feature/InvoiceNumberingTenantScopingTest.php` (passing).

### HIGH — Numbering has almost no DB-level uniqueness protection
- **Evidence**: only `invoices.invoice_number` has a real `UNIQUE(invoice_number, company_id)` index (confirmed live). `orders.order_number`, `credit_notes.cn_number`, `purchase_orders.purchase_order_number`, `purchase_bills.purchase_bill_number`, `purchase_vendor_credits.credit_note_no` all have zero DB-level protection, and every "next number" computation is an unlocked read-then-increment.
- **Business impact**: silent duplicate document numbers under concurrent creation are structurally possible for every document type except invoices.
- **Fixed?** No — explicitly out of Phase 0 scope (its own dedicated "Phase A" effort, consistent with prior planning work for the Indian GST module).

### MEDIUM — Credit-note-style partial-write risk existed in two places; one fixed
- `CreditNoteController::store()` — **fixed** (moved commit after item creation).
- `OrderController::createCreditNote()` — **not fixed**, entangled with a longer, also-non-transactional cascade that needs a holistic fix. See `transaction-safety-audit.md`.

### MEDIUM — Tax rate is not snapshotted; editing a `Tax` row retroactively changes historical document totals
- Confirmed app-wide. Not fixed (would require a schema change to the shared, actively-used `Tax`/line-item model — correctly out of scope for Phase 0's additive-only rules). See `tax-audit.md`.

### NEW — `php artisan migrate:fresh` cannot complete against this codebase, on any database
- **Evidence**: fails identically (a) run directly against a throwaway database, and (b) via `MobileAppDownloadSettingsTest`'s `RefreshDatabase`, both at `2023_01_11_080325_create_super_admin_paystack_subscription_tables_table`, with `Model::bootIfNotBooted() may not be called on model [App\Models\SuperAdmin\OfflineInvoice] while it is being booted`.
- **Business impact**: nothing in production (this only affects fresh-install/test-rebuild tooling), but it means the existing PHPUnit suite cannot be run in full via `RefreshDatabase` until fixed, and any fresh install of this app would hit the same wall.
- **Fixed this pass?** No — unrelated to tenant isolation/ERP work, out of scope. Documented in `baseline.md` with full reproduction detail.

Full findings, including LOW/INFORMATIONAL items, are in `tenant-isolation-audit.md` and `transaction-safety-audit.md`.

## 4. Product-master decision

**Current architecture**: one table (`products`), one canonical identity (`products.id`), addressed by two Eloquent classes — `App\Models\Product` (core Sales) and `Modules\Purchase\Entities\PurchaseProduct` (Purchase module) — each adding its own module-relevant relations over the same rows.

**Confirmed conflicts**: none. The brief's suspected "two separate product masters requiring a data migration" does not describe this codebase — confirmed via `protected $table = 'products'` on both classes, a Purchase migration that *adds columns to* (not creates a new) `products` table, and live FK verification that `purchase_items.product_id`/`purchase_stock_adjustments.product_id` reference `products.id`.

**Canonical target**: already the current state — no migration required. **Required data migration**: none. **Compatibility/rollback approach**: not applicable.

Full detail in `product-consolidation-plan.md`.

## 5. Tenant-isolation status

**Verified working**: `HasCompany`/`CompanyScope` correctly applied to every top-level ERP entity (Product, Order, Invoice, CreditNotes, Tax, Payment, CompanyAddress, every top-level Purchase entity — **including `PurchaseVendorItem` as of this pass**). `invoices.invoice_number`'s composite unique index is a real, working cross-tenant-and-same-tenant duplicate guard. All observed `withoutGlobalScopes()` bypasses correctly re-apply manual `company_id` filtering.

**Resolved this pass**: the CRITICAL `purchase_vendor_items` gap (§3) and the HIGH `PublicUrlController.php` public-route leak.

**Still-unresolved, lower-severity gaps**:
- MEDIUM: unaudited console/queue-job company-scoping beyond the one confirmed-correct call site (`AutoCreateRecurringInvoices.php:136`).
- MEDIUM: `invoices.hash` (public-link token) has no DB unique index — astronomically unlikely collision, not structurally prevented.
- Aside: a pre-existing, unrelated bug was noticed in `PurchaseVendorCreditObserver::duplicateImageStore()` (instantiates the wrong model class) while auditing call site #3 — not a security issue, not fixed, flagged for a future bug-fix pass.

Full detail in `tenant-isolation-audit.md`.

## 6. Transaction-safety status

**Atomic today**: Inventory Adjustment create/status-change (`PurchaseInventoryController`) — no explicit rollback-on-exception safety net, but transactional. Credit Note creation (`CreditNoteController::store()`) — fixed, now atomic.

**Still exposed to partial writes**: Order create/update, the Order-completion→Invoice→Payment cascade, `OrderController::createCreditNote()`, Invoice create/update, Invoice+Payment recording, Purchase Order create/update, Purchase Bill create, Vendor Credit create and its apply-to-bill flow. None of these were fixed — each needs its own deliberate transaction-boundary design, consistent with the "narrow, clearly safe corrections only" rule.

Full detail in `transaction-safety-audit.md`.

## 7. Tax and GST readiness

**Current generic tax capability**: a flat, single-rate `Tax` model, applied via a JSON array of Tax IDs on line items (Purchase Orders use a normalized `purchase_item_taxes` pivot; Vendor Credit items still use the loose JSON-string pattern, unchanged by this pass's tenant-isolation fix). `hsn_sac_code` exists everywhere. A generic `gst_number` field exists, used as a loose display string, not a validated GSTIN.

**True Indian GST capability**: none — zero matches for `cgst`/`sgst`/`igst`/`gstin`(validated)/`place_of_supply`. `Modules/EInvoice` is a Romania/UBL e-Factura implementation, unrelated to India GST.

**Most consequential tax-integrity finding**: tax rate is never snapshotted on a document line — editing a `Tax` row retroactively changes historical totals app-wide. A future GST engine's immutable-snapshot design is the correct fix; the generic `Tax` model should stay untouched.

Full detail in `tax-audit.md`.

## 8. Changes made

### Prior Phase 0 pass
| File | Change |
|---|---|
| `app/Http/Controllers/CreditNoteController.php` | Moved `DB::commit()` to after the `CreditNoteItem::create()` loop |
| `app/Http/Controllers/PublicUrlController.php` | `Invoice::lastInvoiceNumber()` → `Invoice::lastInvoiceNumber($company->id)` |
| `tests/Feature/CreditNoteTransactionSafetyTest.php`, `InvoiceNumberingTenantScopingTest.php`, `CompanyScopeTenantIsolationTest.php` (new) | Regression coverage for the above |
| `docs/erp/phase-0/*` (new) | Phase 0 documentation |

### This pass — closing finding C1
| File | Change |
|---|---|
| `Modules/Purchase/Database/Migrations/2026_08_10_120001_add_nullable_company_id_to_purchase_vendor_items_table.php` (new) | Adds nullable `company_id` + `(company_id, credit_id)` index |
| `Modules/Purchase/Database/Migrations/2026_08_10_120002_backfill_and_enforce_company_id_on_purchase_vendor_items_table.php` (new) | Backfills from `credit_id → purchase_vendor_credits.company_id`; halts before altering nullability/FK if any row remains ambiguous; otherwise enforces `NOT NULL` + FK |
| `Modules/Purchase/Entities/PurchaseVendorItem.php` | Adds `HasCompany`, guards `company_id` from mass assignment, adds `vendorCredit()` relation |
| `Modules/Purchase/Observers/PurchaseVendorItemObserver.php` (new) | Stamps `company_id` on creation **only when not already explicitly set**; defensive check against parent vendor credit's own `company_id` |
| `Modules/Purchase/Providers/EventServiceProvider.php` | Registers the new observer (confirmed single registration point — no duplicate listeners) |
| `Modules/Purchase/Observers/PurchaseVendorCreditObserver.php` | Scopes the item-reassignment `find()` by `credit_id` (closes IDOR #1); scopes the `duplicateImageStore()` image lookup by owning item's `company_id` (closes #3); adds `company_id` to the stale-item-cleanup delete (hardening) |
| `Modules/Purchase/Http/Controllers/VendorCreditController.php` | Scopes `deleteCreditItemImage()`'s lookup by owning item's `company_id` (closes IDOR #2); adds explicit `company_id` filters to `show()`/`domPdfObjectForDownload()`'s item queries (hardening) |
| `Modules/Purchase/Routes/web.php` | `vendor-credits/delete-image`: `Route::get()` → `Route::post()` (closes the CSRF/state-changing-GET gap on the same endpoint as IDOR #2) |
| `tests/Feature/PurchaseVendorItemTenantIsolationTest.php`, `PurchaseVendorItemsBackfillMigrationTest.php` (new) | Regression coverage — see §3 |
| `.env.testing` (new, git-ignored) | Isolated test-database configuration |
| `.gitignore` | Adds `.env.testing`/`.env.testing.local`/`.env.*.local` |
| `docs/erp/phase-0/tenant-isolation-audit.md`, `schema-audit.md`, `schema-inventory.json`, `baseline.md`, `final-report.md`, `README.md` | Updated to reflect the fix and the subsequent code-review pass |

No existing files were deleted or renamed. No production data was modified — the real `civicdemo` database's only changes are the two new, additive, reversible migrations (verified round-trip: `up → down → up`), applied deliberately as part of this fix, not incidentally. Everything else (regression test writes, migration-logic tests) ran against the isolated `civicdemo_test` database. The full diff was reviewed file-by-file after the code-review fixes; every change traces directly to either the C1 fix or one of the four review points — no unrelated changes.

## 9. Verification

**Isolated test database**: `civicdemo_test`, a dedicated MySQL database on the same local server, populated via a full `mysqldump` schema+data clone of `civicdemo` (not `migrate:fresh` — see the new finding in §3/`baseline.md`). Configured via `.env.testing` (git-ignored), loaded automatically by `phpunit.xml`'s existing `APP_ENV=testing`. Verified working before use: `php artisan migrate:status --env=testing` showed zero pending migrations.

Commands actually executed, with real results:

```
# Migration development and verification (against the REAL civicdemo database - additive,
# reversible, and this is the intended, deliberate change this fix makes to it):
php artisan migrate --force
    → first attempt FAILED ("There is no active transaction" - MySQL auto-commits DDL,
      breaking a manual DB::transaction() wrapper around Schema:: calls); fixed
      ($withinTransaction = false, removed the wrapper), reconciled the migrations table
      to match the already-applied DDL, then verified via:
php artisan migrate:rollback --step=2 --force   → both migrations DONE (rolled back cleanly)
php artisan migrate --force                     → both migrations DONE (clean re-run,
                                                     confirming the fixed file works end-to-end)
SHOW CREATE TABLE purchase_vendor_items          → confirmed: company_id NOT NULL, composite
                                                     index, FK to companies(id) CASCADE

# Test-database setup:
mysqldump civicdemo | mysql civicdemo_test        → schema+data clone, 512 tables
php artisan migrate:status --env=testing           → 0 pending

# Regression tests (against the isolated civicdemo_test database):
php vendor/bin/phpunit tests/Feature/PurchaseVendorItemTenantIsolationTest.php
                                                     → 6 tests, 9 assertions, PASSED
php vendor/bin/phpunit tests/Feature/PurchaseVendorItemsBackfillMigrationTest.php
                                                     → 2 tests, 10 assertions, PASSED
php vendor/bin/phpunit tests/Feature/PurchaseVendorItemTenantIsolationTest.php
    tests/Feature/PurchaseVendorItemsBackfillMigrationTest.php
    tests/Feature/CreditNoteTransactionSafetyTest.php
    tests/Feature/InvoiceNumberingTenantScopingTest.php
    tests/Feature/CompanyScopeTenantIsolationTest.php
                                                     → 11 tests, 31 assertions, ALL PASSED (run together)

# Full-suite attempt (documenting what happened, not claiming success):
php -d memory_limit=1024M vendor/bin/phpunit        → FAILED - MobileAppDownloadSettingsTest's
                                                         RefreshDatabase triggered migrate:fresh
                                                         against civicdemo_test, which hit the
                                                         pre-existing OfflineInvoice-booting bug
                                                         and left civicdemo_test with 0 tables.
                                                         civicdemo (real DB) independently confirmed
                                                         untouched. civicdemo_test re-cloned via
                                                         mysqldump to restore it.

# Code-review follow-up fixes (route CSRF gap, observer overwrite risk) - re-verification:
php vendor/bin/phpunit tests/Feature/PurchaseVendorItemTenantIsolationTest.php
                                                     → 8 tests, 12 assertions, PASSED (2 new tests:
                                                         route-rejects-GET, observer-respects-explicit-company_id)
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/PurchaseVendorItemTenantIsolationTest.php
    tests/Feature/PurchaseVendorItemsBackfillMigrationTest.php
    tests/Feature/CreditNoteTransactionSafetyTest.php
    tests/Feature/InvoiceNumberingTenantScopingTest.php
    tests/Feature/CompanyScopeTenantIsolationTest.php
                                                     → 13 tests, 34 assertions, ALL PASSED (run together)
SELECT COUNT(*) FROM civicdemo.invoices/companies/purchase_vendor_items,
SELECT COUNT(*) FROM civicdemo_test.companies WHERE name LIKE 'Phase0%'
                                                     → both databases confirmed clean after the
                                                         review-fix test runs (0 leftover fixture rows)
```

**Explicitly NOT run, and why**:
- **The complete existing PHPUnit suite** — genuinely blocked by the pre-existing `migrate:fresh`/`OfflineInvoice` bug (§3), confirmed by direct attempt, not assumed. This phase's own 13 authored tests were run together instead, covering everything this phase's fixes touch.
- **PHPStan** — `phpstan`/`larastan` is not in `composer.json`'s `require-dev` despite a config file existing; running it needs a dependency change not authorized without being asked.
- **Composer validate / npm-based frontend checks** — not load-bearing for this phase's deliverables; `composer`/`node`/`npm` PATH issues noted in `baseline.md`.
- Both `vendor/bin/phpunit` runs (13-test and full-suite-attempt) needed a raised `memory_limit` (default 128M exhausted mid-run, unrelated to this fix — booting this app's ~25-module route table repeatedly across many sequential tests is memory-heavy) — not a defect in the code under test, noted here for reproducibility.

## 10. Phase 1 entry criteria

| Criterion | Status |
|---|---|
| One canonical product identity is approved | **Met** — already true today, no migration needed (§4) |
| All inventory references can be mapped to that identity | **Met** — confirmed via FK verification (§4) |
| Tenant isolation is verified for ERP records | **Met** — the one CRITICAL gap (`purchase_vendor_items`) is now closed; remaining items (console/job audit, `invoices.hash` index) are MEDIUM/LOW and don't block Phase 1 |
| Critical partial-write risks are corrected or isolated | **Met for CRITICAL-severity items** — the CRITICAL tenant-isolation risk is closed; remaining transaction-safety gaps are MEDIUM and documented with a clear remediation path (§6) |
| Existing sales/invoice/credit-note/purchase workflows have regression coverage | **Partially met** — 5 test files (13 tests) now exist, covering this phase's fixes and the `CompanyScope`/`HasCompany` mechanisms Phase 1 will build on; the broader workflow surface (`workflows.md`) still has no regression coverage, and building all of it was never this phase's bounded scope |
| Opening-stock and adjustment data have a defined ledger migration path | **Met (design only)** — `phase-1-schema-proposal.md`; not implemented |
| A rollback-capable database backup plan exists | **Not verified** — out of this audit's scope; confirm before any Phase 1 migration touches a real environment |

**Recommended sequence** (per sign-off review):

1. Review the complete diff (done — see §8 and the diff-review note there; every change traces to C1 or one of the four review points).
2. Fix the state-changing `GET` route — **done**, see §3/§8.
3. Re-run the 13 Phase 0 tests — **done**, all passing (§9).
4. Create a clean Phase 0 commit.
5. Push the branch and open a review PR.
6. **Phase A — Document Numbering and Posting Safety**: the invoice/order/credit-note/purchase-order/purchase-bill/vendor-credit numbering race conditions (HIGH finding, §3) are the highest-severity item still open, and are a pre-existing, well-scoped, self-contained effort (locked/atomic sequence generation) that doesn't need further discovery — just execution.
7. **Phase 1 — Warehouses and the immutable stock ledger**: `phase-1-schema-proposal.md` is the design starting point.

**Separately, not bundled into the Phase 0 commit**: the `migrate:fresh`/`OfflineInvoice` migration bug (§1/§3) should be repaired before CI or new-developer onboarding depends on fresh database creation — but it's unrelated to tenant isolation/ERP work and should go through its own review, not ride along with this commit.
