# Phase A Task 4 — Posting-Atomicity Corrections: Final Report (Revised)

Branch: `feature/erp-phase-a-posting-safety`. No commit, push, merge, or PR was made — all changes are working-tree only, per the engagement's standing rules. `civicdemo` was never targeted by a destructive command; all destructive testing ran against `civicdemo_test` only, each time after explicitly confirming the target database name.

This is a **revised** report. The first version of Task 4 was reviewed and three defects were found in the implementation itself (not in the original `posting-audit.md`, which stands unchanged): unique constraints that weren't tenant-scoped, an overly broad constraint on `purchase_stock_adjustments` that would have broken a legitimate feature, and after-commit side effects that weren't durable against a process crash. All three are corrected below. See `docs/erp/phase-a/posting-audit.md`'s "Addendum — Task 4 remediation review findings" for the full investigation behind each correction.

---

## 1. Changes made, per item

### Item 1 — Vendor-credit application (`VendorCreditController::applyBillCredit`)
Rewrote the method: one `DB::transaction()`; locks the `PurchaseVendorCredit` row first, then every affected `PurchaseBill` row in deterministic ascending-ID order; recomputes remaining credit and each bill's own due amount *after* locks are held; rejects over-application server-side via the new `InvalidPostingAmountException`; `VendorCreditPaymentMade` now dispatches only via `DB::afterCommit()`. Removed the old unlocked `makePayment()` helper (inlined). *Unchanged by the remediation review.*

### Item 2 — Order completion → invoice → payment
Extracted a new `OrderController::completeOrderAtomically()`: one outer transaction; locks the `Order` row before checking status/existing invoice; safe sequence allocation nested inside; atomic invoice/lines/payment writes; two new DB constraints back the lock with a real DB-enforced guarantee. `NewOrderEvent` now dispatches once, after commit, de-duplicated against `OrderObserver`'s own independent dispatch path. **Revised:** both constraints (`invoices.order_id`, `payments.idempotency_key`) are now company-scoped composites — see §4.

### Item 3 — Vendor payments (`PurchaseVendorPaymentController::store`)
One transaction wraps the payment header, locked-bill loop (deterministic ascending order), expense, per-bill allocations, and excess-credit creation. Validates allocation against both the payment's own received amount and each bill's outstanding due, recomputed after locking. `NewVendorPaymentEvent` moved to `DB::afterCommit()`. *Unchanged by the remediation review.*

### Item 4 — Purchase-order file processing
Item/tax creation stays in `PurchaseOrderObserver::created()`; `PurchaseItemImage` is only ever created after a real upload succeeds — never before. **Revised for durability:** the actual upload no longer runs inside a plain `DB::afterCommit()` closure (process-memory only, lost on a crash). The uploaded file is staged to a stable local path (`storage/app/purchase-order-staging/`) before dispatch; a new `ExternalOperation` row (status `pending`) is created in the same transaction as the order/item; a real `ShouldQueue` job, `Modules\Purchase\Jobs\UploadPurchaseOrderItemImageJob`, is dispatched with `->onConnection('database')->afterCommit()`. The job is idempotent (checks for an existing `PurchaseItemImage` row before re-uploading), cleans up its staged file on success, and records `succeeded`/`failed` with the last error on the `ExternalOperation` row via its `failed()` hook (reached only once Laravel's own `$tries=3` is exhausted). The external-link path stays fully synchronous (no file I/O to defer, unchanged).

### Item 5 — Notifications and events
Moved dispatch from synchronous `event()` calls to `DB::afterCommit()` in `CreditNoteObserver`, `PurchaseBillObserver`, and `PurchaseVendorCreditObserver` (the confirmed live risk instances from the audit) — not merely reordered within `created()`, which would still have been inside the retryable transaction. **Reviewed for durability, deliberately left as-is:** duplicate delivery is already prevented (proven by test) and durable notification delivery is not an existing guarantee anywhere else in this application (confirmed: only 3 of many `Notification` classes and zero `Listener` classes implement `ShouldQueue`) — upgrading only these would exceed the app's own established baseline, so plain `DB::afterCommit()` remains correct here.

### Item 6 — Purchase stock-adjustment race
**Substantially revised.** The original fix added `UNIQUE(company_id, product_id, type)` on `purchase_stock_adjustments`. Re-auditing every reader/writer of that table showed it is a genuine one-to-many, multi-row-per-product table — `PurchaseInventoryController::store()` legitimately creates a new row per manual adjustment document (keyed by `product_id`/`type`/`reason_id`/`inventory_id`), confirmed by its own find-or-create query and corroborated by `InventorySummaryDataTable`'s "keep the latest row per product" query (which would be pointless if only one row per product could ever exist) and the table's own `hasMany` relation on `Product`. The constraint would have made a second manual adjustment for the same product permanently impossible. **Reverted** (migration removed; unique index dropped on both databases, replaced with a plain supporting index so the pre-existing `company_id` foreign key keeps a usable index). `PurchaseOrderObserver::incrementStockAdjustment()` redesigned: lock the parent `PurchaseProduct` row first (always exists, so concurrent deliveries of the same product serialize on it), then find-or-create only the row with `inventory_id IS NULL` (the auto-tracked delivery balance — never a manual document's row, which always has a real `inventory_id`) under that lock. No schema constraint needed; manual adjustment history is never touched, merged, or consolidated. No Phase 1 stock ledger introduced.

### Item 7 — Public and estimate acceptance
`PublicUrlController::estimateAccept()` and `EstimateController::accept()` converted from `DB::beginTransaction()`/`DB::commit()` (no rollback path at all) to closure-form `DB::transaction()`. Both do a fast unlocked pre-check first (preserves existing early-rejection UX with no file I/O), then lock the `Estimate` row and re-check under that lock (the actual race-closing step); file I/O (signature capture) moved before the transaction; the estimate-to-invoice item-image copy stays on plain `DB::afterCommit()` (not included in the durability remediation — see §6). New `EstimateAlreadyAcceptedException` converts the locked duplicate-detection into the same user-facing error the original unlocked check produced. **Revised:** both new constraints (`accept_estimates.estimate_id`, `invoices.estimate_id`) are now company-scoped composites — see §4.

### Item 8 — Invoice external integrations
`InvoiceObserver`'s Google Calendar event sync and QuickBooks invoice push/update, previously uncaught-exception-capable calls inside the retryable invoice transaction, are dispatched after commit. **Revised for durability:** replaced the original plain `DB::afterCommit()` closures with two real `ShouldQueue` jobs, `App\Jobs\SyncInvoiceCalendarJob` and `App\Jobs\SyncInvoiceQuickBooksJob`, each backed by its own `ExternalOperation` tracking row and dispatched with `->onConnection('database')->afterCommit()`. Both are idempotent: the `ExternalOperation` row's own status short-circuits a duplicate/retried dispatch, and — belt-and-braces — `invoices.event_id`/`quickbooks_invoice_id` already being set routes to an update, never a second create. `InvoiceObserver::googleCalendarEvent()` was made `public` (was `protected`) so the job can call it directly; no behavior change.

---

## 2. Transaction and lock boundaries

| Item | Outer transaction | Locked row(s), in order | Retry attempts |
|---|---|---|---|
| 1 | `VendorCreditController::applyBillCredit()` | `PurchaseVendorCredit` (first), then affected `PurchaseBill`s (ascending ID) | `RECOMMENDED_RETRY_ATTEMPTS` (5) |
| 2 | `OrderController::completeOrderAtomically()` | `Order` | 5 |
| 3 | `PurchaseVendorPaymentController::store()` | Affected `PurchaseBill`s (ascending ID) | 5 |
| 4 | `PurchaseOrderController::store()` (unchanged) | n/a (file I/O deferred to a queued job, not run in-transaction) | 5 |
| 6 | Caller's existing transaction (order/PO save) | `PurchaseProduct` (parent, first), then the `inventory_id IS NULL` `PurchaseStockAdjustment` row | n/a (pure lock-based, no constraint) |
| 7 | `estimateAccept()` / `accept()` | `Estimate` | 5 (outer), 5 (nested invoice-number allocation) |
| 8 | `InvoiceController::store()`/`update()` (unchanged) | n/a (external calls deferred to queued jobs) | 5 |

Item 2's, 7's, and 8's invoice-number allocation remains a *nested* `DB::transaction()` inside the outer one — deliberately, per Task 0's proven nested-retry contract, so a numbering-only deadlock retries tightly around just the allocation, not the whole surrounding workflow.

## 3. After-commit side effects

| Effect | Mechanism | Trigger |
|---|---|---|
| `VendorCreditPaymentMade` | `DB::afterCommit()` closure | Item 1 |
| `NewOrderEvent` | `DB::afterCommit()` closure | Item 2 |
| `NewVendorPaymentEvent` | `DB::afterCommit()` closure | Item 3 |
| PO item-image upload + `PurchaseItemImage` creation | **Durable queued job** (`UploadPurchaseOrderItemImageJob`) via `ExternalOperation` | Item 4 |
| `NewCreditNoteEvent` / `NewPurchaseBillEvent` / `VendorCreditEvent` | `DB::afterCommit()` closure | Item 5 |
| Estimate-item-image copy to invoice item | `DB::afterCommit()` closure | Item 7 |
| Google Calendar event create/update | **Durable queued job** (`SyncInvoiceCalendarJob`) via `ExternalOperation` | Item 8 |
| QuickBooks invoice create/update | **Durable queued job** (`SyncInvoiceQuickBooksJob`) via `ExternalOperation` | Item 8 |

All of the above are proven, by test, to never fire on rollback and to fire/dispatch at most once despite a transaction retry. For the plain-closure entries, this follows from `DatabaseTransactionsManager` only executing `afterCommit` callbacks registered during the transaction attempt that actually reaches `level === 0` commit. For the queued-job entries, `Job::dispatch()->afterCommit()` uses the identical mechanism — a job dispatched during a rolled-back attempt is never pushed to the `jobs` table at all — additionally proven via `DB::table('jobs')->count()` assertions immediately after commit, before any worker has run.

## 4. New constraints

| Table | Constraint | Migration |
|---|---|---|
| `invoices` | `UNIQUE(company_id, order_id)` | `2026_08_10_140001` |
| `payments` | `UNIQUE(company_id, idempotency_key)` (new nullable column) | `2026_08_10_140002` |
| `invoices` | `UNIQUE(company_id, estimate_id)` | `2026_08_10_160001` |
| `accept_estimates` | `UNIQUE(company_id, estimate_id)` | `2026_08_10_160002` |
| `external_operations` | `UNIQUE(company_id, operation, subject_type, subject_id)` (new table) | `2026_08_10_170001` |

All four document-linking constraints are **company-scoped composites** (revised from the first version's plain single-column indexes — see the remediation addendum in `posting-audit.md` for why). Every migration profiled the real `civicdemo` database read-only before writing, and includes a `guardNoDuplicates()` check that halts before mutating schema if any pre-existing duplicate would violate the new constraint. Applied to both `civicdemo` and `civicdemo_test`; `civicdemo` was profiled with 0 existing violations in every case.

The `purchase_stock_adjustments` unique constraint from the first version of this report **no longer exists** — reverted per item 6's revision above; a plain `company_id` index remains in its place (needed to keep that column's pre-existing foreign key valid after the unique index it had been implicitly relying on was dropped).

New PHP: `App\Exceptions\InvalidPostingAmountException` (items 1, 3), `App\Exceptions\EstimateAlreadyAcceptedException` (item 7), `App\Models\ExternalOperation` (items 4/8's durable tracking model).

## 5. Tests and exact results

30 test files (Feature) cover every item with at least one atomicity/rollback test; items with a confirmed real race additionally have a genuine multi-process concurrency test (`Symfony\Component\Process`, separate OS processes, separate DB connections):

- Item 1: `VendorCreditApplicationTest` (5) + `VendorCreditApplicationConcurrencyTest` (1, real 2-process, run 5/5)
- Item 2: `OrderCompletionAtomicityTest` (4) + `OrderCompletionConcurrencyTest` (1, real 6-process, run 4/4)
- Item 3: `VendorPaymentAtomicityTest` (4)
- Item 4: `PurchaseOrderFileProcessingTest` (6, durability-revised: durable-dispatch proof, success, idempotent double-run, failure/no-rollback, external-link) + `PurchaseOrderFileProcessingRetryTest` (1)
- Item 5: `AfterCommitNotificationTest` (7) + `AfterCommitNotificationRetryTest` (1)
- Item 6: `PurchaseStockAdjustmentAtomicityTest` (4, incl. new manual-history-coexistence test) + `PurchaseStockAdjustmentConcurrencyTest` (1, real 8-process racing row **creation** not just increment, run 5/5)
- Item 7: `EstimateAcceptanceAtomicityTest` (7) + `EstimateAcceptanceConcurrencyTest` (1, real 6-process, run 5/5)
- Item 8: `InvoiceExternalIntegrationsTest` (5, durability-revised: rollback, durable-dispatch + commit, retry-queues-once, calendar-job idempotent double-run, quickbooks-job idempotent short-circuit)
- **New, remediation-only:** `TenantScopedUniqueConstraintsTest` (8: two-companies-independent + same-company-rejected, for each of the 4 constraints)

**Final combined run** (`vendor/bin/phpunit`, excluding two known-incompatible pre-existing legacy files — see §6): **103 passed, 0 failed, 284 assertions.** Includes the full carried-forward Phase 0/A suite alongside every Task 4 test (original + remediation). Re-run twice with identical results. `git diff --check`: clean (no whitespace/conflict-marker errors).

`ExampleTest` and `MobileAppDownloadSettingsTest` were run separately, after a fresh reseed: `MobileAppDownloadSettingsTest` — 5/5 pass. `ExampleTest` — 1 pre-existing, unrelated failure (hits a redirect instead of 200 on a fresh install with no completed setup wizard state), confirmed unrelated to any Task 4 change.

No test targets `civicdemo`: `phpunit.xml` forces `APP_ENV=testing`, which loads `.env.testing` → `civicdemo_test`; every `tests/Support/*.php` child-process script independently guards on the database name ending in `_test` before doing anything (confirmed: all 7 scripts carry this guard).

## 6. Remaining concerns for Task 5 (and beyond)

- **Item 7's estimate-item-image copy is still a plain `DB::afterCommit()` closure**, the same class of file operation the remediation made durable for items 4 and 8. It was not named in the remediation review's explicit scope (PO attachments, QuickBooks, Calendar) and was deliberately left alone rather than silently expanding scope — flagged here as a reasonable, small fast-follow using the exact same `ExternalOperation` + job pattern already built.
- **No admin-facing UI for retrying failed `ExternalOperation` rows.** They are durable and queryable (`SELECT * FROM external_operations WHERE status = 'failed'`, or via `App\Models\ExternalOperation`), satisfying "operationally queryable," but there is no UI screen to view/retry them, and no dedicated artisan command was built either (kept minimal per scope). A reasonable Task 5/6 follow-up if failed external syncs need to be operationally visible to non-developers.
- **Test-suite process-sharing hazard (found during Task 4, not previously documented):** `ExampleTest` and `MobileAppDownloadSettingsTest` use Laravel's `RefreshDatabase` trait with no seeding. The *first* such test encountered in a single `phpunit` process runs `migrate:fresh` (no `--seed`), wiping every other test's seed data for the rest of that process. This is exactly the kind of gap Task 6 ("guarded disposable test database") should close.
- **`migrate:fresh` requires `mysql.exe` on `PATH`** (for its stored-schema-dump loading step) — not on `PATH` by default in this environment. Worth documenting in Task 6's test-environment doc.
- **Item 8's tests cannot exercise a real external-API failure or a real QuickBooks create-then-update cycle.** Both integrations are disabled for the seeded test company, so the tests prove the transaction/afterCommit/durability/idempotency mechanics but not actual SDK behavior — there's no test double for either SDK in this codebase. Building one (or refactoring for dependency injection) would be a reasonable, separately-scoped follow-up.
- Two long-pre-existing, out-of-scope bugs (documented, not fixed): `PurchaseBillObserver::created()`'s unguarded `PurchaseOrder::find(...)->purchase_order_number` dereference, and `Modules\Webhooks\Observers\InvoiceObserver::sendQueue()`'s unguarded `$invoice->clientdetails->toArray()`.

## 7. Changed-file list

**Controllers**
- `Modules/Purchase/Http/Controllers/VendorCreditController.php` (item 1)
- `app/Http/Controllers/OrderController.php` (item 2)
- `Modules/Purchase/Http/Controllers/PurchaseVendorPaymentController.php` (item 3)
- `app/Http/Controllers/PublicUrlController.php` (item 7)
- `app/Http/Controllers/EstimateController.php` (item 7)

**Observers**
- `Modules/Purchase/Observers/PurchaseOrderObserver.php` (items 4, 6)
- `app/Observers/CreditNoteObserver.php` (item 5)
- `Modules/Purchase/Observers/PurchaseBillObserver.php` (item 5)
- `Modules/Purchase/Observers/PurchaseVendorCreditObserver.php` (item 5)
- `Modules/Purchase/Observers/PurchaseVendorPaymentObserver.php` (item 3)
- `app/Observers/InvoiceObserver.php` (item 8)

**New models**
- `app/Models/ExternalOperation.php` (durable outbox/tracking, items 4 & 8)

**New jobs**
- `Modules/Purchase/Jobs/UploadPurchaseOrderItemImageJob.php` (item 4)
- `app/Jobs/SyncInvoiceQuickBooksJob.php` (item 8)
- `app/Jobs/SyncInvoiceCalendarJob.php` (item 8)

**New exceptions**
- `app/Exceptions/InvalidPostingAmountException.php`
- `app/Exceptions/EstimateAlreadyAcceptedException.php`

**New migrations**
- `database/migrations/2026_08_10_140001_add_unique_order_id_constraint_to_invoices_table.php` (company-scoped)
- `database/migrations/2026_08_10_140002_add_idempotency_key_to_payments_table.php` (company-scoped)
- `database/migrations/2026_08_10_160001_add_unique_estimate_id_constraint_to_invoices_table.php` (company-scoped)
- `database/migrations/2026_08_10_160002_add_unique_estimate_id_constraint_to_accept_estimates_table.php` (company-scoped)
- `database/migrations/2026_08_10_170001_create_external_operations_table.php` (new)
- *Removed:* `2026_08_10_150001_add_unique_constraint_to_purchase_stock_adjustments_table.php` (reverted, see item 6)

**Tests (original + remediation)**
- `tests/Feature/VendorCreditApplicationTest.php`, `VendorCreditApplicationConcurrencyTest.php`
- `tests/Feature/OrderCompletionAtomicityTest.php` (revised), `OrderCompletionConcurrencyTest.php`
- `tests/Feature/VendorPaymentAtomicityTest.php`
- `tests/Feature/PurchaseOrderFileProcessingTest.php` (rewritten for durable dispatch), `PurchaseOrderFileProcessingRetryTest.php` (revised)
- `tests/Feature/AfterCommitNotificationTest.php`, `AfterCommitNotificationRetryTest.php`
- `tests/Feature/PurchaseStockAdjustmentAtomicityTest.php` (revised + new test), `PurchaseStockAdjustmentConcurrencyTest.php` (revised)
- `tests/Feature/EstimateAcceptanceAtomicityTest.php`, `EstimateAcceptanceConcurrencyTest.php`
- `tests/Feature/InvoiceExternalIntegrationsTest.php` (rewritten for durable dispatch)
- `tests/Feature/TenantScopedUniqueConstraintsTest.php` (new)
- `tests/Support/apply_vendor_credit_process.php`, `complete_order_process.php`, `deliver_purchase_order_process.php`, `accept_estimate_process.php`

**Docs**
- `docs/erp/phase-a/posting-audit.md` (remediation addendum appended)
- `docs/erp/phase-a/task4-report.md` (this report, revised)

*(The remaining files shown as modified/untracked in `git status` — `DocumentNumberService` and its supporting files, the numbering-integration test files, the three SuperAdmin model fixes, etc. — are Task 0/1/2/3 deliverables from earlier in this engagement, unchanged in this segment.)*

---

Per your instruction, **Task 5 has not been started.** Awaiting your review of these results before proceeding.
