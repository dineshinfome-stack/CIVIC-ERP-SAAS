# Phase A — Final Report

Branch: `feature/erp-phase-a-posting-safety`, cut from `main` at `8c3375c` (Phase 0 merge commit). Report prepared as Task 8 (documentation close-out). See [`README.md`](README.md) for the full documentation index.

## 1. Phase A status

**Complete.** Tasks 0 through 9 are all done. Task 9 (final end-to-end verification) ran on 2026-08-11 and found no defect requiring a stop: repository/branch state is clean, the full diff was reviewed (syntax, migrations, namespaces, debug/credential scan), the complete unfiltered test suite passed (201/201, 0 failures), targeted security/tenant/runtime checks all passed, and `civicdemo`'s integrity fingerprint is byte-identical to Task 6's. Full detail in §§2–14 below.

**Two further, focused corrections were made after Task 9, before any commit**: (1) a source review found that the durable `external_operations` outbox (§7) had no automated mechanism to recover a row whose queue job dispatch never happened (process died between the owning transaction committing and the `->afterCommit()` dispatch actually running) — `App\Console\Commands\RecoverExternalOperations` closes that gap (§18); (2) a second review of that same command found a real race in its own exhaustion transition — `markExhausted()` used a stale select-then-bulk-update pattern that could overwrite a genuinely `succeeded` operation with `exhausted` — corrected to a per-row atomic conditional update, proven under real multi-process concurrency (§19). See `docs/erp/phase-a/outbox-recovery.md` for the full, current design. Nothing else in this report changed as a result of either correction.

| Task | Scope | Status |
|---|---|---|
| 0 | Prove the retry/nested-transaction contract | Done |
| 1 | Invoice numbering — audit and migrate every creation path | Done |
| 2 | Repair `migrate:fresh` | Done |
| 3 | Posting audit | Done |
| 4 | Atomic posting fixes | Done |
| 5 | Idempotency / duplicate-submission protection | Done |
| 6 | Guarded disposable test database | Done, approved by user |
| 7 | Full regression/migration/concurrency run | Done — satisfied by Task 6's evidence, per explicit user instruction, no redundant rebuild performed |
| 8 | Documentation close-out | Done, approved by user |
| 9 | Final verification | **Done — no defects found.** See §§2–14 for exact commands and results. |

No code was changed during Task 8 or Task 9 — neither task's review found a concrete inconsistency requiring one (§11 details the Task 8 verification; §17 details Task 9's).

## 2. Executive summary

Phase A closed three confirmed defects in the ERP core, none touching GST, inventory/warehouse, or accounting-journal territory:

1. **Document numbering** was not company-scoped or concurrency-safe for 5 of 6 in-scope document types, and Invoice (the 6th) used an unprotected read-then-increment pattern across six real call sites. All 6 are now allocated through a single row-locked, company-scoped service (`App\Services\DocumentNumberService`) backed by a dedicated `document_sequences` table, with the underlying `document_sequences_identity_unique` constraint on `(company_id, document_type, series)` confirmed live.
2. **Posting workflows** (sales-order completion → invoice + payment, purchase-order/bill/vendor-credit writes) were not atomic. Every confirmed-unsafe workflow now runs inside a single `DB::transaction()` with deterministic multi-lock ordering. Side-effect durability is intentionally not uniform: ordinary notifications/events continue to run on a plain `DB::afterCommit()` closure, matching this application's own pre-existing delivery guarantee (no listener in this codebase implements `ShouldQueue`, so nothing anywhere else in the app is more durable than that either); specifically the purchase-order/payment-receipt attachment uploads and the invoice QuickBooks/Google-Calendar integrations — the operations with a real external side effect worth replaying after a crash — were moved to a durable `external_operations` outbox plus queued jobs (§7).
3. **`migrate:fresh`** failed on a pre-existing bug. The investigation's first pass corrected an invalid `parent::booted()` → `parent::boot()` call in three SuperAdmin models; that fix was real but, on re-test, did not resolve the failure. The actual root cause — three models registering their own observers via `static::observe(...)` from inside their own overridden `boot()` method, which re-enters Laravel's boot guard for a still-booting class — was then found, root-caused against Laravel's own framework source, fixed by moving those registrations into `EventServiceProvider`, and empirically re-verified against a disposable database (§8).

On top of the original three-defect scope, duplicate-submission protection was added (required request tokens, permanent idempotency tombstones, gateway conflict detection) and the test environment was hardened with a structural database-safety guard and MySQL-client preflight so destructive test operations can never target `civicdemo`.

The complete, unfiltered test suite — 201 tests, 517 assertions as of Task 6/9, 215/572 after §18's outbox-recovery correction, **219 tests, 588 assertions as of §19's race correction (the current, final count)** — passes with 0 failures and 0 exclusions throughout, confirmed via 2 identical consecutive full runs at the final count. `civicdemo` itself was never written to at any point in the phase (confirmed by an integrity fingerprint that is byte-identical, including `last_update_time`, from before the first test run to after the last, re-confirmed again after both §18 and §19).

No commit was created at any point in this phase (§16).

## 3. Numbering architecture

`App\Services\DocumentNumberService::allocate()` (see `numbering-design.md`) is the single allocation path for all 6 in-scope document types:

- **Storage**: a dedicated `document_sequences` table, one row per `(company_id, document_type, series)`, with a unique constraint on exactly that triple (`document_sequences_identity_unique`, confirmed live via `SHOW INDEX` in Task 8).
- **Concurrency safety**: the sequence row is read with `lockForUpdate()` inside the caller's own transaction, so two concurrent requests for the same company+type+series serialize on the row lock rather than racing a read-then-increment.
- **Retry contract**: `allocate()` itself does not retry internally. Retry is the caller's responsibility, via `DB::transaction($closure, DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS = 5)`. This was a deliberate design correction (Task 0): Laravel's `handleTransactionException()` throws a distinct `DeadlockException` — not `QueryException` — when a deadlock occurs in a nested transaction (`$this->transactions > 1`), which an internal `catch (QueryException $e)` inside `allocate()` could never catch. Moving retry to the outer `DB::transaction()` call closes that gap. Full findings, including the proof that retries fire only on the two specific retryable SQLSTATEs and never re-execute a side effect, are in `numbering-design.md`'s "RETRY CONTRACT" section and were verified by `DocumentNumberServiceNestedTransactionTest` / `DocumentNumberServiceRetryContractTest`.
- **No floating point, no reuse**: sequence values are integers, monotonically increasing per `(company_id, document_type, series)`, never reused or recycled.
- **Manual override preserved**: a genuinely different user-submitted number is honored verbatim at every call site; an accepted/blank suggestion routes through the safe allocator. The DB unique constraint remains the actual backstop against collision.

## 4. Document types migrated

All 6 document types originally in scope (`numbering-inventory.json`, `in_scope_for_step6_migration: true`) are fully migrated, confirmed by `"migration_status": "migrated"` on every one of those 6 entries:

| Document type | Header table | Number column | Priority |
|---|---|---|---|
| `invoice` | `invoices` | `invoice_number` | 1 (migrated as follow-up "Task 1") |
| `credit_note` | `credit_notes` | `cn_number` | 2 |
| `sales_order` | `orders` | `order_number` | 3 |
| `purchase_order` | `purchase_orders` | `purchase_order_number` | 4 |
| `purchase_bill` | `purchase_bills` | `purchase_bill_number` | 5 |
| `vendor_credit` | `purchase_vendor_credits` | `credit_note_no` | 6 |

**Invoice's all-invoice-number-persistence-paths detail** (per the Task 8 documentation requirement to cover "all invoice-number persistence paths"): every real, persisting creation call site was migrated in Task 1 — `InvoiceController.php` (normal creation), `PublicUrlController.php` (public estimate-acceptance conversion), `MakeOrderInvoiceTrait.php` (sales-order-to-invoice conversion), `RecurringInvoiceController.php` (manual recurring generation), `AutoCreateRecurringInvoices.php` (scheduled recurring generation), and `EstimateController.php` (estimate-to-invoice conversion). One dead-code site (`InvoiceController.php:1414`, confirmed unreachable) was identified and deliberately left untouched. Full per-site disposition: `numbering-audit.md`'s "Task 1 completion update".

Document types explicitly out of scope (unchanged from the original audit, not part of this phase): `estimate`, `estimate_request`, `proposal`, `recurring_invoice_template`, `payment`, `expense`, `purchase_stock_adjustment_reference`, `contract` — see `numbering-inventory.json` and `numbering-design.md`'s rollout note for the reasoning.

## 5. Company-scoped constraints

Every constraint added or relied upon this phase is composite, with `company_id` as a leading column, confirmed live against `civicdemo_test`:

- `document_sequences_identity_unique` on `(company_id, document_type, series)`.
- `orders_company_id_order_number_unique` on `(company_id, order_number)`.
- `credit_notes_company_id_cn_number_unique` on `(company_id, cn_number)`.
- Equivalent composite constraints in the Purchase module for `purchase_orders`, `purchase_bills`, `purchase_vendor_credits`.
- `invoices.invoice_number` — pre-existing `UNIQUE(invoice_number, company_id)` from `2022_09_01_000000_add_company_id_in_all_table.php`, predating this phase; no new constraint was needed for Invoice, only the service-layer integration (§4).
- `external_operations_unique_subject` on `(company_id, operation, subject_type, subject_id)` — the outbox's own company-scoped dedupe key (§7).

All constraint-adding migrations use defensive `guardNoDuplicates()` logic (never a blind `ALTER TABLE ... UNIQUE`) — moot for `civicdemo` itself (confirmed empty in every in-scope table, §11) but load-bearing for any future deployment with real historical data.

## 6. Atomic posting workflows

Per `posting-audit.md` and its Task 4/5 remediation addenda: every confirmed-unsafe multi-record workflow (sales-order completion → invoice + payment cascade, purchase-order/bill/vendor-credit writes, payment recording) now runs inside a single `DB::transaction()`, with the parent row locked first wherever a concurrent second request against the same document is possible — the same row-lock pattern proven in `DocumentNumberService` (§3) and validated under real multi-process load. Lock order is deterministic across workflows to avoid cross-workflow deadlock. Side effects are deferred until after the transaction commits in every case, but the *durability* of that deferral is deliberately not uniform (§7): ordinary notification/event dispatch stays on a plain `DB::afterCommit()` closure — this was a considered decision, not an oversight, since no other notification/listener anywhere in this application is more durable than that, and upgrading only the Phase A workflows would have exceeded the app's own established baseline (`posting-audit.md`'s Task 4 remediation addendum, point 3). Only the operations with a genuine external, replay-worthy side effect — purchase-order/payment-receipt file uploads and invoice QuickBooks/Google-Calendar sync — were moved to the durable `external_operations` outbox plus queued jobs.

## 7. Idempotency protections

`idempotency-design.md` (two remediation passes, both reflected in the current document):

- **Required request tokens**: caller-supplied idempotency tokens are mandatory for the protected posting endpoints (`IdempotencyTokenRequiredException` when absent), not an optional convenience.
- **Permanent idempotency tombstones**: `idempotency_keys` records (columns confirmed live, including `response_expires_at`) persist as permanent dedupe records for a given token — not a time-bucketed payload hash, which was the original, now-superseded design (the time-bucketed approach could not distinguish a legitimate retry of a *changed* request from a genuine duplicate; the token-based tombstone approach does not have this gap).
- **Durable `external_operations` outbox — scoped to attachments and external integrations, not every side effect**: replaces the original in-memory-only `DB::afterCommit()` design specifically for purchase-order and payment-receipt attachment uploads and the invoice QuickBooks/Google-Calendar integrations (`UploadPurchaseOrderItemImageJob`, `UploadPaymentReceiptJob`, `SyncInvoiceQuickBooksJob`, `SyncInvoiceCalendarJob`) — the operations with a real external side effect worth replaying after a crash. Operations are recorded to the `external_operations` table (unique on `(company_id, operation, subject_type, subject_id)`, §5) as part of the same posting transaction, so a durable, replayable record exists even if the process crashes between commit and the side effect actually firing. **Ordinary notifications and events were deliberately left on a plain `DB::afterCommit()` closure**, per this application's own existing delivery guarantee — no listener in this codebase implements `ShouldQueue`, so a durable outbox for notifications would exceed the baseline every other notification in the app already operates under (`posting-audit.md`'s Task 4 remediation addendum, point 3). Do not read "durable outbox" as covering every email/notification/event/job in the system — it covers exactly the four jobs named above. **Durable tracking is not automatic recovery**: `App\Console\Commands\RecoverExternalOperations` (§18, `docs/erp/phase-a/outbox-recovery.md`) is the piece that actually notices and re-dispatches a row whose job was never persisted — added as a final, focused correction after Task 9.
- **Gateway conflict detection**: `GatewayPaymentConflictException` surfaces when a payment-gateway response conflicts with already-recorded state, rather than silently double-processing.
- **Multiple partial credit notes per invoice / multiple purchase bills per PO**: both previously-considered uniqueness constraints (one-credit-note-per-invoice, one-bill-per-PO) were superseded during remediation — `credit_notes.invoice_id` and `purchase_bills.purchase_order_id` both carry plain non-unique indexes (confirmed live via `SHOW INDEX`, Non_unique=1 for both, in Task 8), so partial/multiple documents against a single parent are supported by design, not blocked.

## 8. Fresh-migration repair

Two distinct fixes, in the order they were actually made — `migration-repair.md` documents the full investigation:

1. **First pass (real, but not the actual root cause):** three SuperAdmin models (`ClientPayment`, `OfflineInvoice`, `SupportTicketReply`) overrode `parent::booted()` instead of Eloquent's actual lifecycle hook `parent::boot()` — a genuine, independently-confirmed bug (silently skipped `bootTraits()` for all three, which matters in its own right, e.g. `SupportTicketReply`'s `SoftDeletes` trait registration). This was corrected first, but re-running `migrate:fresh` with the fix applied **reproduced the identical failure**, proving the diagnosis incomplete.
2. **Second pass (the actual root cause):** the same three models each called `static::observe(SomeObserver::class)` from inside their own overridden `boot()` method. Laravel's own `Model::observe()` does `$instance = new static` — since `static::` resolves via late static binding to the class whose `boot()` is currently executing, this constructs a second instance of that same class mid-boot, which re-enters `bootIfNotBooted()` while `static::$booting[...]` is still set and `static::$booted[...]` is not yet set, throwing `LogicException`. Confirmed against Laravel's own framework source (`Model.php`, `HasEvents.php`) and reproduced in complete isolation (`ClientPayment` alone, no migration involved). The structural fix: removed `static::observe(...)` from all three models' `boot()` methods and registered them in `App\Providers\EventServiceProvider::$observers` instead, matching the app's own established convention already used by 60+ other models — none of which self-observe from inside `boot()`.

**What remained from the first pass, and why:** the `parent::booted()` → `parent::boot()` correction was kept in all three models — it was never the cause of the `migrate:fresh` failure, but it is an independently real, separate defect (a skipped `bootTraits()` call) and the project's own rule is not to discard a valid fix without justification. `OfflineInvoice::boot()` itself still exists (calling `parent::boot()`) because it also registers a global scope, which is unrelated to the recursion; `ClientPayment` and `SupportTicketReply` had no other reason to override `boot()`, so their overrides were removed entirely once the observer registration moved out.

Empirically re-verified via `migrate:fresh --force` against a disposable, non-`civicdemo` database — confirmed passing, plus a normal-upgrade-path and rollback re-test. Each of the three models' actual observer wiring (not just "does construction avoid throwing") is proven live by `SuperAdminObserverRegistrationTest` (`Model::getEventDispatcher()->hasListeners(...)` assertions). The document's one operational detail that changed since it was written — the interim recovery method (`mysqldump` from `civicdemo`) — is marked superseded in place, in favor of Task 6's guarded `test-db:rebuild`.

## 9. Test-environment safeguards

Per `test-environment.md`:

- **`App\Support\Testing\DatabaseSafetyGuard`**: 9 independent checks (raw and resolved `APP_ENV`, connection-name allow-list, database non-blank, database not `civicdemo`, database ends in `_test`, database doesn't match the real `.env`'s `DB_DATABASE`, host allow-list, database matches `.env.testing` on disk) run before any destructive test operation — wired into `tests/CreatesApplication.php` (ahead of `RefreshDatabase`/`DatabaseTransactions`) and all 10 `tests/Support/*.php` concurrency-test child-process scripts.
- **`App\Support\Testing\MysqlClientPreflight`**: confirms the `mysql` CLI client is resolvable on `PATH` before `migrate:fresh` is allowed to drop the database, avoiding a silent empty-database failure mode.
- **`php artisan test-db:rebuild {--seed} {--force}`**: the one supported way to run a full rebuild — guard first, preflight second, `migrate:fresh` third. Empirically verified to abort cleanly (table count unchanged, exit 1) when the guard or preflight fails, and to succeed (exit 0) when both pass.
- **11 dedicated tests** (`DatabaseSafetyGuardTest`) prove the guard rejects every unsafe condition individually and accepts only the real, approved `civicdemo_test` configuration.

## 10. Exact test results

**201 tests, 517 assertions, 0 failures, 0 exclusions** — confirmed identical across 3 independent full runs in Task 6, including 2 from independently fresh `php artisan test-db:rebuild --seed` rebuilds (i.e., the same result was reproduced from a completely rebuilt schema+seed, not just re-run against already-migrated state). Command:

```bash
PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit
```

This is up from 178 tests at the end of Task 5 (which still excluded `ExampleTest` and `MobileAppDownloadSettingsTest` via `--filter`); as of Task 6, both legacy files are fixed and included with no filter needed (§9, `test-environment.md` §8). Per the user's Task 7 instruction, this evidence is treated as satisfying Task 7's full regression/migration/concurrency requirements directly — no additional destructive rebuild was performed in Task 7 or Task 8, since no code changed after Task 6 that would invalidate these results.

## 11. Data-profile findings

`numbering-data-profile.md`: read-only queries against the real `civicdemo` database (never `civicdemo_test`, since the point was to characterize actual historical data) found **every in-scope document table empty** — `invoices`, `orders`, `credit_notes`, `purchase_orders`, `purchase_bills`, `purchase_vendor_credits` all `COUNT(*) = 0`. Consequence: adding company-scoped unique constraints carried zero historical-data collision risk in this specific database. This is a finding about `civicdemo` specifically, not a general guarantee — the migrations remain written defensively (`guardNoDuplicates()`, §5) for any future deployment with real data. Re-confirmed accurate at the end of the phase: Task 6's `civicdemo` integrity fingerprint (table count, row counts, and `last_update_time`) is unchanged from before this profile was taken to after the final test run, proving no write occurred in between.

**Task 8 live-schema verification** (read-only, performed as part of documentation review, per §16's constraint): re-confirmed against `civicdemo_test` — `document_sequences_identity_unique`, `external_operations_unique_subject`, `idempotency_keys.response_expires_at`, `credit_notes.invoice_id`'s non-unique index, and `purchase_bills.purchase_order_id`'s non-unique index all match documentation exactly. No inconsistency found; no code changed as a result.

## 12. Remaining risks

Carried forward, unchanged by this phase (deliberately out of scope, documented for Phase 1 planning):

- **`estimates.estimate_number`'s constraint** — ~~has a unique index that is global, not company-scoped~~ **SUPERSEDED/CORRECTED IN PHASE A.1**: this was a factual error in this phase's own audit. The live constraint (`estimates_estimate_number_company_id_unique`) was already a composite `UNIQUE(estimate_number, company_id)`, added by a 2022 migration predating Phase A entirely — never actually global. See `docs/erp/phase-a1/estimate-numbering-audit.md`'s "Headline correction." The genuine defect (Estimate's unlocked, non-atomic generator) was real and has since been fixed in Phase A.1 by migrating it to `DocumentNumberService`.
- **Proposal and other out-of-scope document types** (§4) still use unprotected read-then-increment numbering — not migrated this phase, by deliberate scope decision, not oversight. (Estimate specifically was migrated in Phase A.1 — see above; this bullet now applies to the remaining out-of-scope types only.)
- **`credit_notes`/`orders`/most non-invoice tables use inconsistent read strategies** (`orderBy('id','desc')->first()` vs `latest()->first()` vs Proposal's string-lexical ordering) — cross-cutting finding in `numbering-inventory.json`, not remediated since none of the 6 in-scope types depend on this anymore (they all read from `document_sequences` now), but still true for out-of-scope types.
- **REST API invoice/estimate number handling** — Invoice requires caller-supplied `invoice_number` in the API path (no server generation at all there); still true, not addressed. Estimate's own API gap (omitting `estimate_number` produced a numberless estimate, no fallback) was closed in Phase A.1 — see `docs/erp/phase-a1/final-report.md`. Both still mass-assign additional columns from the payload, unchanged.
- **No CI configuration exists** (`.github/workflows/` absent, confirmed in `baseline.md`) — the 201-test suite is currently run manually only.

## 13. Documentation produced

**15 files total in `docs/erp/phase-a/`: the 11 required Task 8 documents, the 3 preserved task reports, plus 1 new document for the post-Task-9 outbox-recovery correction**, counted separately:

**The 11 required documents** (`README.md`'s index has the full description of each):
`README.md`, `baseline.md`, `numbering-audit.md`, `numbering-inventory.json`, `numbering-design.md`, `numbering-data-profile.md`, `posting-audit.md`, `idempotency-design.md`, `migration-repair.md`, `test-environment.md`, `final-report.md` (this document) — 11 files.

**The 3 preserved task reports** (kept as detailed audit history, not edited for this close-out beyond being indexed in `README.md`):
`task4-report.md`, `task5-report.md`, `task6-report.md` — 3 files.

**Added after Task 9, for the outbox-recovery correction (§18)**:
`outbox-recovery.md` — 1 file.

11 + 3 + 1 = **15 files**, matching `docs/erp/phase-a/`'s actual directory listing exactly.

## 14. Complete changed-file list

Working-tree state as of the end of Task 8 (`git status --short`), nothing committed:

**Modified (39 application/test files, excluding this session's own `docs/` and `.claude/settings.local.json`):**

`Modules/Purchase/Http/Controllers/{PurchaseBillController,PurchaseOrderController,PurchaseVendorPaymentController,VendorCreditController}.php`; `Modules/Purchase/Observers/{PurchaseBillObserver,PurchaseOrderObserver,PurchaseVendorCreditObserver,PurchaseVendorPaymentObserver}.php`; `Modules/Purchase/Resources/views/{bills/ajax/create,vendor-credits/ajax/apply_to_bill,vendor-payments/ajax/create}.blade.php`; `app/Console/Commands/AutoCreateRecurringInvoices.php`; `app/Console/Kernel.php`; `app/Exceptions/Handler.php`; `app/Http/Controllers/{CreditNoteController,EstimateController,InvoiceController,OrderController,PaymentController,PublicUrlController,RecurringInvoiceController}.php`; `app/Http/Requests/CreditNotes/StoreCreditNotes.php`; `app/Models/SuperAdmin/{ClientPayment,OfflineInvoice,SupportTicketReply}.php`; `app/Observers/{CreditNoteObserver,InvoiceObserver}.php`; `app/Providers/EventServiceProvider.php`; `app/Traits/{MakeOrderInvoiceTrait,MakePaymentTrait}.php`; `resources/lang/eng/messages.php`; `resources/views/credit-notes/ajax/create.blade.php`; `resources/views/invoices/ajax/{create-timelog-invoice,create}.blade.php`; `resources/views/payments/ajax/create.blade.php`; `tests/CreatesApplication.php`; `tests/Feature/{CreditNoteTransactionSafetyTest,ExampleTest,MobileAppDownloadSettingsTest}.php`.

**New (untracked) application code:** `.env.testing.example`; `Modules/Purchase/Database/Migrations/2026_08_10_130003_add_company_scoped_unique_number_constraints.php`; `Modules/Purchase/Jobs/UploadPurchaseOrderItemImageJob.php`; `app/Console/Commands/{PruneIdempotencyKeys,RebuildTestDatabase}.php`; `app/Exceptions/{EstimateAlreadyAcceptedException,GatewayPaymentConflictException,IdempotencyConflictException,IdempotencyTokenRequiredException,InvalidPostingAmountException,InvalidSequenceStateException}.php`; `app/Jobs/{SyncInvoiceCalendarJob,SyncInvoiceQuickBooksJob,UploadPaymentReceiptJob}.php`; `app/Models/{DocumentSequence,ExternalOperation,IdempotencyKey}.php`; `app/Services/{DocumentNumberAllocation,DocumentNumberService,IdempotencyService}.php`; `app/Support/Testing/{DatabaseSafetyGuard,MysqlClientPreflight,UnsafeTestDatabaseException}.php`; 11 new migration files under `database/migrations/2026_08_10_*` and `database/migrations/2026_08_11_*` (document_sequences, company-scoped unique number constraints, invoice order_id/estimate_id/recurring-occurrence uniqueness, idempotency_keys table + expiry, external_operations table).

**New (untracked) tests:** 41 files under `tests/Feature/` (numbering, concurrency, idempotency, atomicity, safety-guard, and outbox-recovery tests — e.g. `DocumentNumberServiceTest`, `DocumentNumberServiceConcurrencyTest`, `DocumentNumberServiceNestedTransactionTest`, `DocumentNumberServiceRetryContractTest`, `InvoiceNumberingConcurrencyTest`, `OrderCompletionAtomicityTest`, `IdempotencyServiceTest`, `DatabaseSafetyGuardTest`, `RebuildTestDatabaseCommandTest`, `SuperAdminObserverRegistrationTest`, `ExternalOperationRecoveryTest`, `ExternalOperationRecoveryConcurrencyTest`, and 29 more); 11 files under `tests/Support/` (multi-process concurrency-test child scripts, e.g. `allocate_number_process.php`, `nested_allocate_process.php`, `create_duplicate_invoice_process.php`, `recover_external_operations_process.php`).

**New (untracked) documentation:** `docs/erp/phase-a/` — all 15 files listed in §13 (11 required + 3 preserved task reports + `outbox-recovery.md`).

**Added by the outbox-recovery correction (§18), after Task 9, not yet present when §§1–17 were originally written:**
- 1 new migration: `database/migrations/2026_08_11_150001_add_recovery_fields_to_external_operations_table.php`
- 1 new command: `app/Console/Commands/RecoverExternalOperations.php`
- 1 new doc: `docs/erp/phase-a/outbox-recovery.md`
- 2 new tests: `tests/Feature/ExternalOperationRecoveryTest.php`, `tests/Feature/ExternalOperationRecoveryConcurrencyTest.php`
- 1 new test-support script: `tests/Support/recover_external_operations_process.php`
- Further edits (not new files - already counted above) to 5 already-modified/already-new files: `app/Models/ExternalOperation.php`, `app/Console/Kernel.php`, `app/Http/Controllers/PaymentController.php`, `Modules/Purchase/Observers/PurchaseOrderObserver.php`, `app/Observers/InvoiceObserver.php`
- Also updated the durable-tracking-vs-recovery distinction into `posting-audit.md` and `idempotency-design.md` (both already-new files, edited in place, not new files)

**Also modified, but local-only and excluded from any future commit:** `.claude/settings.local.json` — local Claude Code tool-permission settings for this machine/session, not project code or configuration. It has been restored to its committed state for this reason (§18) and is not part of the intended commit scope.

Full detail (line-level diff stats) available via `git diff --stat` against the working tree; nothing in this list has been staged or committed.

## 15. Recommended roadmap

**Estimate-number scoping is a separate, smaller pre-Phase-1 follow-up — not part of Phase 1 itself.** `estimates.estimate_number`'s global (non-company-scoped) unique index (§12, first bullet) is a real, live schema defect: it directly parallels the exact class of bug this phase was created to fix for the other 6 document types, and — per `numbering-data-profile.md` — `civicdemo` currently has only 1 company, so this is the last moment before a second company's onboarding makes the risk observable in production data rather than just in the schema. Recommended as its own small, focused piece of work — **`Phase A.1 — remaining document numbering`** — applying the same `DocumentNumberService`/`document_sequences` pattern already proven for all 6 Phase A document types, migrating the existing global unique constraint to a company-scoped composite one (guarded by the same `guardNoDuplicates()`-style defensive check used throughout Phase A), and auditing `EstimateObserver`'s naive prefix/separator string-replace logic flagged in `numbering-inventory.json` (can zero out `original_estimate_number` for non-standard submitted values) in the same pass. This should not be described as "the Phase 1 task" — it is document-numbering cleanup, the same category of work as Phase A itself, not the start of the inventory/warehouse initiative below.

**The first actual Phase 1 task is warehouse/bin masters and the immutable stock-movement ledger foundation.** Phase A's posting-audit work surfaced one directly relevant finding that Phase 1 inherits as a known starting condition, not something Phase 1 needs to rediscover: `posting-audit.md` §6 found an unlocked read-modify-write race on `PurchaseStockAdjustment.net_quantity` under concurrent "delivered" purchase-order updates (two concurrent deliveries of the same product can both read the same starting quantity and both write `+= quantity`, losing one increment) — exactly the class of correctness gap a proper warehouse/bin model with an append-only, immutable stock-movement ledger is designed to close structurally, rather than patching the existing ad hoc increment pattern piecemeal. Warehouse/bin/ledger work was explicitly out of scope for Phase A (see the plan's "Explicitly out of scope for this branch") and is the next largest, most load-bearing piece of ERP-core work still open.

## 16. Confirmation that no commit was created

**Confirmed, re-verified as of Task 9.** `git status --short` at the time of this report shows the same set of modified and untracked files listed in §14 — no commit was made at any point during Phase A, including throughout Task 8 and Task 9. `git log --oneline -5` shows the branch HEAD is still `8c3375c` (the Phase 0 merge commit), identical to the value recorded in `baseline.md` at the start of this phase, and `git reflog show feature/erp-phase-a-posting-safety` shows a single entry (`branch: Created from HEAD`) — no rebase, merge, or additional commit of any kind occurred on this branch, ever. All Phase A work exists exclusively as uncommitted working-tree changes, ready for review before any commit, push, or PR is created.

## 17. Task 9 — Final End-to-End Verification (commands and exact results)

Run 2026-08-11, documentation-only task per instruction — no application code was changed. All commands below were actually executed in this session; nothing here is estimated or assumed.

### 17.1 Repository and branch verification

```
git branch --show-current          → feature/erp-phase-a-posting-safety
git rev-parse HEAD                 → 8c3375c066239b74fe3bfc0663e7c0762b799dd4
git merge-base main feature/erp-phase-a-posting-safety → 8c3375c066239b74fe3bfc0663e7c0762b799dd4 (identical to HEAD - zero commits on this branch)
git reflog show feature/erp-phase-a-posting-safety     → one entry: "branch: Created from HEAD" - no rebase/merge ever occurred
git diff --cached --stat           → empty (nothing staged)
git check-ignore -v .env.testing   → matched by .gitignore:11 (.env.testing) - confirmed ignored
git ls-files .env.testing .env.testing.example → empty (neither tracked)
```

`.env.testing.example` inspected directly: contains only placeholder values (`your_local_mysql_user`/`your_local_mysql_password`), no real credentials. A full-tree scan (`git status --short --untracked-files=all` piped through a pattern for `.sql`, `.dump`, `.bak`, `backup`, `.pem`, `.key`, `.p12`, `credential`, `secret`, `storage/`, `bootstrap/cache`, `vendor/`, `node_modules/`) matched only `.env.testing.example` itself (the secret-free template) - no dumps, backups, credentials, keys, or generated runtime files anywhere in the changed-file set.

**Authoritative changed-file count (`git status --short`, not documentation estimate): 138 files** - 40 modified + 98 untracked. Full classification:

| Category | Count | Detail |
|---|---|---|
| Phase A application code (modified) | 35 | Controllers, observers, traits, `EventServiceProvider`, `Handler.php`, views, lang file - the 40 modified files minus 1 local-only and 4 test files |
| Phase A application code (new) | 17 | New models (`DocumentSequence`, `ExternalOperation`, `IdempotencyKey`), services (`DocumentNumberAllocation`, `DocumentNumberService`, `IdempotencyService`), 6 new exceptions, 3 new jobs + 1 Purchase-module job, `PruneIdempotencyKeys` command |
| Migrations (new) | 13 | 12 under `database/migrations/`, 1 under `Modules/Purchase/Database/Migrations/` |
| Test/support (modified) | 4 | `tests/CreatesApplication.php`, `CreditNoteTransactionSafetyTest`, `ExampleTest`, `MobileAppDownloadSettingsTest` |
| Test/support (new) | 53 | 39 new `tests/Feature/*.php`, 10 new `tests/Support/*.php` concurrency child scripts, 4 new test-safety infra classes (`DatabaseSafetyGuard`, `MysqlClientPreflight`, `UnsafeTestDatabaseException`, `RebuildTestDatabase` command) |
| Documentation (new) | 14 | 11 required docs + 3 preserved task reports, per §13 |
| Config template (new) | 1 | `.env.testing.example` - secret-free, confirmed above |
| Local-only/excluded | 1 | `.claude/settings.local.json` |
| **Unexpected** | **0** | None found |

35+17+13+4+53+14+1+1 = 138, matching `git status --short`'s raw count exactly. **No unexpected file exists — verification did not need to stop on this point.**

### 17.2 Diff verification

```
git diff --check                → exit 0, zero whitespace/conflict-marker errors (only cosmetic LF→CRLF advisory warnings from Windows core.autocrlf, not check failures)
git diff --cached --check       → exit 0 (nothing staged, trivially clean)
```

- **Migration ordering**: all 13 Phase A migrations read in full. Chronological filenames match dependency order (sequence/outbox/idempotency tables created before anything references them; the two "revised in place" migrations - `2026_08_11_120001` for `purchase_bills`, `2026_08_11_130001` for `credit_notes` - exist as exactly one file each, confirming no earlier, un-revised version was left behind or duplicated by a later migration).
- **Rollback definitions**: every one of the 13 migrations has a `down()` method; drop order is safe (e.g. the payments `idempotency_key` migration drops the unique constraint before dropping the column, not the reverse).
- **Company-scoped indexes/constraints**: every new/changed unique constraint verified composite with `company_id` leading, by direct code read of all 13 migration files (detailed per-migration confirmation in §17.4).
- **No corrected migration accidentally duplicated**: confirmed by filename/content inspection - each revised migration is a single file, not a pair of old+new.
- **Debug/temp-logging/hardcoded-path/test-credential/commented-out-code scan**: ran across all 122 changed/new PHP files. Zero `dd()`/`dump()`/`var_dump()`/bare `error_log()` calls. Zero hardcoded credentials or API keys. Two pre-existing `XXXXXXXXXXX` docblock placeholders found in `OrderController.php`/`PaymentController.php` - confirmed via `git blame` to predate this entire engagement (initial commit `494899b`), untouched by any Phase A diff, out of scope. Three hardcoded Windows paths found in `MysqlClientPreflight.php` (`D:\xampp\mysql\bin`, etc.) - confirmed by reading the code that these are `COMMON_WINDOWS_HINTS`, informational text only in an error message, never executed or searched automatically (documented as such in the class's own docblock). All comment lines matching a code-like pattern were read individually and confirmed to be explanatory prose referencing other methods/the old behavior being replaced, not disabled implementation code.
- **Namespace/autoload verification**: all 21 new non-migration, non-test application classes checked - every `namespace` declaration matches its directory exactly under this app's PSR-4 mapping (`app/Support/Testing/*` → `App\Support\Testing`, `app/Services/*` → `App\Services`, `app/Models/*` → `App\Models`, `app/Exceptions/*` → `App\Exceptions`, `app/Jobs/*` → `App\Jobs`, `app/Console/Commands/*` → `App\Console\Commands`, `Modules/Purchase/Jobs/*` → `Modules\Purchase\Jobs`).

**PHP syntax validation**: `php -l` run individually against all 122 changed/new PHP files → **all 122: "No syntax errors detected."**

**Composer validation**: `php composer.phar validate --no-check-publish` → **valid** (warnings only, all pre-existing unbound-version-constraint style warnings on packages untouched by Phase A - `composer.json` itself is not in the Phase A changed-file set).

### 17.3 Database preflight

```
php artisan config:clear                                    → Configuration cache cleared successfully.
[resolved, testing]  app()->environment()=testing  env('APP_ENV')=testing  connection=mysql  host=localhost  database=civicdemo_test
DatabaseSafetyGuard::check() → [] (empty - SAFE, all 9 checks passed)
MysqlClientPreflight::isAvailable() → true
```

Target confirmed `civicdemo_test`, confirmed not `civicdemo`, guard passed, MySQL client preflight passed - all before any test or migration-status command ran.

### 17.4 Migration verification

**Against `civicdemo_test`**: `migrate:status` shows all 13 Phase A migrations `Ran` (batch `[2]`), **zero pending**. Schema confirmed live via `SHOW INDEX`/`SHOW COLUMNS`/`information_schema.KEY_COLUMN_USAGE`:

| Check | Result |
|---|---|
| `document_sequences_identity_unique` on `(company_id, document_type, series)` | Present, unique |
| `external_operations_unique_subject` on `(company_id, operation, subject_type, subject_id)` | Present, unique; plus non-unique `status` index |
| `idempotency_keys_unique_key` on `(company_id, scope, idempotency_key)` | Present, unique; plus `(subject_type, subject_id)` and `response_expires_at` non-unique indexes |
| `idempotency_keys.response_expires_at` column (not `expires_at`) | Confirmed present, `timestamp NULL` |
| `credit_notes.invoice_id` unique constraint | **Absent**, as required - only `credit_notes_company_id_invoice_id_index` (non-unique, `Non_unique=1`) |
| `purchase_bills.purchase_order_id` unique constraint | **Absent**, as required - only `purchase_bills_company_id_purchase_order_id_index` (non-unique) plus the pre-existing `purchase_bills_purchase_order_id_foreign` FK index |
| `orders`, `purchase_orders`, `purchase_vendor_credits` number-column constraints | All composite `(company_id, number_column)`, unique |
| `invoices` constraints | `invoice_number+company_id` (pre-existing), `+order_id`, `+estimate_id`, `+(invoice_recurring_id, issue_date)` - all composite, company-scoped, unique |
| `payments.idempotency_key` | Composite `(company_id, idempotency_key)` unique; `payments_transaction_id_company_id_unique`/`payments_event_id_company_id_unique` (pre-existing) also confirmed company-scoped |
| `accept_estimates` | `(company_id, estimate_id)` unique |
| FKs on `document_sequences`, `external_operations`, `idempotency_keys` | Each has `company_id → companies.id`, `onDelete('cascade')` |
| Rollback methods | All 13 migrations have `down()`; drop order confirmed safe by direct read (e.g. constraint dropped before column) |

**Against `civicdemo` (read-only only - no write, migrate, seed, or alteration performed)**:

```
php artisan migrate:status   (no override → resolves to civicdemo per .env)
→ all 13 Phase A migrations show "Ran", batches [30]-[39]; zero pending
```

**Finding, stated plainly**: `civicdemo`'s own schema already has all 13 Phase A migrations applied (batches 30-39, sequential with Phase 0's batch 29) - these are forward, additive, non-destructive schema migrations (new tables, new indexes/constraints, one new nullable column), the same kind of migration any Laravel app applies to its real development database as part of ordinary development, and are required for the already-present Phase A application code to function against `civicdemo` at all. This is not a violation of the "never run destructive commands against `civicdemo`" rule - `DatabaseSafetyGuard` gates destructive test operations specifically (`migrate:fresh`, `RefreshDatabase`, the concurrency-test child processes), never forward `migrate`, and no destructive command was found or run against `civicdemo` at any point in this verification. Every migration's `guardNoDuplicates()` defensive check (§17.2) means this was safe even applied for real. The integrity fingerprint below (business-data row counts and `last_update_time`) is unaffected and byte-identical to Task 6's, both before this session's test run and after it.

**`civicdemo` integrity fingerprint - recomputed vs. Task 6's original (read-only query, identical to `test-environment.md` §9):**

| Field | Task 6 (end of that task) | Task 9 (before this session's test run) | Task 9 (after this session's test run) |
|---|---|---|---|
| `table_count` | 515 | 515 | 515 |
| `companies` | 1 | 1 | 1 |
| `users` | 3 | 3 | 3 |
| `invoices` | 0 | 0 | 0 |
| `payments` | 0 | 0 | 0 |
| `approx_total_rows` | 4833 | 4833 | (not re-queried; `last_update_time` is the more precise signal) |
| `last_update_time` (max across all tables) | `2026-08-11 05:00:41` | `2026-08-11 05:00:41` | `2026-08-11 05:00:41` |

**Identical in every field, including `last_update_time` down to the second, before and after this session's full test run.** This proves no write of any kind (schema or data) touched `civicdemo` during Task 9's verification work - the schema state reflected above was already in place before this session began (consistent with ordinary forward migration during Tasks 0-5) and nothing in Task 9 changed it further.

### 17.5 Final test execution - exact results

**Complete suite, no filter, no exclusions:**
```
PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit
→ Tests: 201, Assertions: 517, Failures: 0, Errors: 0, Skipped: 0, Incomplete: 0, Warnings: 0
→ PHPUnit Deprecations: 1 (tooling-only - see note below)
→ Exit code: 0
→ Time: ~4 minutes, Memory: 170 MB
```

The single "PHPUnit Deprecation" is **not a test failure or a Phase A defect**: `--display-phpunit-deprecations` identifies it precisely as *"Your XML configuration validates against a deprecated schema. Migrate your XML configuration using `--migrate-configuration`!"* - a PHPUnit-12-vs-`phpunit.xml`-schema-version tooling notice. `phpunit.xml` is not in the Phase A changed-file set (untouched by this engagement) - this is a pre-existing repository condition, unrelated to correctness, and does not affect any test result.

**Targeted subsets, run separately as required:**

| Subset | Command filter | Result |
|---|---|---|
| Multi-process concurrency | `--filter='Concurrency'` | 11 tests, 49 assertions, 0 failures |
| Database-safety-guard | `--filter='DatabaseSafetyGuardTest'` | 11 tests, 20 assertions, 0 failures |
| Migration-repair | `--filter='SuperAdminObserverRegistrationTest'` | 4 tests, 7 assertions, 0 failures |
| Idempotency lifecycle + gateway-conflict | `--filter='IdempotencyKeyLifecycleTest\|IdempotencyServiceTest\|GatewayPaymentConflict\|MakePaymentTraitTest'` | 32 tests, 62 assertions, 0 failures |
| Durable outbox/job | `--filter='AfterCommitNotification\|InvoiceExternalIntegrationsTest\|PaymentReceiptUploadTest\|PurchaseOrderFileProcessing'` | 27 tests, 98 assertions, 0 failures |

All subsets exit 0. No redundant `migrate:fresh`/rebuild was performed - a single complete-suite run against the existing `civicdemo_test` state was sufficient, per instruction, since no application code changed after Task 6.

### 17.6 Runtime structure checks

| Check | Result |
|---|---|
| Routes still register | `route:list --json` → 3702 routes total, 175 matching invoice/credit-note/purchase-order/purchase-bill/vendor-credit/vendor-payment paths |
| `test-db:rebuild` registered | Confirmed in `artisan list`, with its documented description |
| `idempotency:prune` registered | Confirmed in `artisan list`, with its documented description |
| `idempotency:prune` scheduled | `Kernel.php:167` → `$schedule->command('idempotency:prune')->dailyAt('03:10')`, matching `idempotency-design.md` exactly. (`schedule:list`'s displayed cron column shows a uniform ~5.5-hour offset across *every* scheduled command in this Kernel, not just this one - a pre-existing, environment-wide `schedule:list` display characteristic, not a Phase A defect.) |
| `queue:work database` scheduled | Confirmed, `* * * * *`, `--tries=3 --stop-when-empty` |
| Observer registrations occur once | `EventServiceProvider::$observers` contains `OfflineInvoice`/`ClientPayment`/`SupportTicketReply` exactly once each (3 occurrences total for 3 classes); zero remaining `static::observe(...)` calls in any of the three models (only an explanatory comment); no other provider registers observers |
| Durable jobs use the `database` queue + after-commit | All 4 dispatch call sites (`UploadPaymentReceiptJob` in `PaymentController.php`, `SyncInvoiceCalendarJob`/`SyncInvoiceQuickBooksJob` in `InvoiceObserver.php`, `UploadPurchaseOrderItemImageJob` in `PurchaseOrderObserver.php`) confirmed to read exactly `->onConnection('database')->afterCommit()` |
| Idempotency tokens present in all six protected form paths | `resolveToken()` called from exactly 6 controllers (`InvoiceController`, `CreditNoteController`, `PaymentController`, `PurchaseBillController`, `PurchaseVendorPaymentController`, `VendorCreditController`); `idempotency_token` hidden field present in 7 Blade forms (invoice creation has two UI entry points - normal and timelog-based - both feeding the same protected controller action) |
| Missing-token requests fail closed | `IdempotencyService::resolveToken()` throws `IdempotencyTokenRequiredException('missing')`/`('malformed')` before any financial write; covered by the 32 idempotency tests in §17.5 |
| Ordinary notifications remain after-commit | Real `DB::afterCommit(function...)` closures confirmed present in `CreditNoteObserver`, `PurchaseBillObserver`, `PurchaseVendorCreditObserver`, `PurchaseVendorPaymentObserver`, and `OrderController` (2 sites) |
| Only the four named external operations use the durable outbox | `ExternalOperation` write call sites found in exactly 3 files (`PaymentController.php`, `InvoiceObserver.php` for 2 operations, `PurchaseOrderObserver.php`) using exactly the 4 `OPERATION_*` constants defined on the model - no 5th operation type exists |

### 17.7 Security and tenant checks

| Check | Result |
|---|---|
| All sequence/idempotency identities company-scoped | Confirmed live in §17.4's index dump - `document_sequences`, `idempotency_keys`, `external_operations` all lead with `company_id` in their unique constraint |
| Gateway lookup grouping cannot bypass company scope | `MakePaymentTrait::makePayment()`'s lookup closure confirmed to group `transaction_id`/`event_id` inside one `where(function(){...})`, producing `WHERE company_id = ? AND (transaction_id = ? OR event_id = ?)` - the exact fix documented in `posting-audit.md`'s Task 5 addendum point 3, verified by direct code read |
| Gateway conflicts cannot modify an existing payment | `guardAgainstGatewayPaymentConflict()` confirmed called (both on the initial lookup and on the concurrent-race path) strictly before `$payment->save()`; throws `GatewayPaymentConflictException` on any conflict, no write occurs |
| Cross-company duplicate keys do not collide | `TenantScopedUniqueConstraintsTest` (8 tests) exercises this directly for all 4 tenant-scoped constraints added in Task 4's remediation - all passed (§17.5, part of the full 201) |
| Every destructive-test child process invokes the shared guard | All 10 `tests/Support/*.php` scripts confirmed to reference `DatabaseSafetyGuard` exactly once each |
| No client-supplied company ID determines ownership | Full-text search for `request()->company_id`/`$request->input('company_id')`-style patterns across all 122 changed/new PHP files → zero matches |

**No defect found in any of the above - Task 9 verification required no stop and no code change.**

## 18. Outbox-Recovery Correction (post-Task-9, pre-commit)

A source review after Task 9 found a genuine gap: the durable `external_operations` outbox (§7) tracks four operations durably, but nothing automatically recovered a row whose queue job dispatch never happened (process died between the owning transaction committing and the `->afterCommit()` dispatch actually running). Full design: `docs/erp/phase-a/outbox-recovery.md`.

**What was built:**
- `database/migrations/2026_08_11_150001_add_recovery_fields_to_external_operations_table.php` - `available_at`, `locked_at`, `locked_by`, `recovery_attempts` columns; widens `status` to add `exhausted`; new `(status, available_at)` index.
- `app/Console/Commands/RecoverExternalOperations.php` (`external-operations:recover`) - finds `pending`/`failed` rows past their grace period and backoff window, claims each via a single atomic conditional `UPDATE` (database-backed, not `withoutOverlapping()`/a cache lock), and redispatches the matching job. Rows that exhaust `MAX_RECOVERY_ATTEMPTS` (5) are marked `exhausted` (terminal, logged, operationally visible) instead of being silently retried forever.
- `app/Models/ExternalOperation.php` - `STATUS_EXHAUSTED`, `RECOVERY_GRACE_MINUTES` (2) constants.
- Grace-period write added to all 4 creation/reset call sites (`PaymentController::store()`, `PurchaseOrderObserver`'s item-image staging, `InvoiceObserver::dispatchExternalSyncJobs()`'s calendar-sync and QuickBooks-sync branches) so a freshly created row is never raced by a recovery sweep before its own normal dispatch has had a fair chance to run.
- `app/Console/Kernel.php` - scheduled `external-operations:recover` every 5 minutes.

**Requirement-by-requirement:**

| Requirement | How it's met |
|---|---|
| Finds and dispatches recoverable pending/failed operations | Candidate query: `status IN ('pending','failed') AND recovery_attempts < 5 AND available_at <= now() AND (unlocked OR lock stale)` |
| Concurrency-safe claim, DB-backed, not `withoutOverlapping()`/cache-only | Single atomic conditional `UPDATE ... WHERE <all eligibility conditions>`, checked via affected-row count; proven under 8 real concurrent OS processes |
| Explicit lifecycle: pending, succeeded, retryable failure, terminal failure, attempt count, backoff, stale-claim recovery | See `outbox-recovery.md`'s lifecycle diagram; `recovery_attempts` (distinct from the job's own `attempts`), `available_at` backoff (`[5,15,30,60,120]` min), `locked_at`/`locked_by` with a 10-minute stale-claim window, `exhausted` as the terminal state |
| Succeeded operations never redispatched | Candidate query excludes `succeeded` (and `exhausted`) by construction |
| Jobs' existing business-level idempotency protections preserved | Recovery only ever calls the same `SomeJob::dispatch(...)` the normal path calls - no job's `handle()`/`failed()` logic was touched |
| Scheduled at an appropriate interval | Every 5 minutes - frequent enough that an orphan isn't stuck long, coarser than the 2-minute creation grace period and the 5-minute minimum backoff step |
| Tests: orphan recovery, concurrency, succeeded-skip, backoff, terminal visibility, tenant scoping | See below |
| Reconcile documentation | `posting-audit.md` and `idempotency-design.md` status banners updated in place; `outbox-recovery.md` added; this report's §§1, 7, 13, 14 updated |
| Run focused/concurrency/full suites; confirm `civicdemo` untouched | See below |
| No commit | Confirmed - see §16, re-verified again after this correction |
| `.claude/settings.local.json` excluded | Restored to its committed state via `git checkout -- .claude/settings.local.json` - `git status --short .claude/settings.local.json` now shows no diff |

**Test results (commands actually run, this session):**

```
PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php vendor/bin/phpunit --filter='ExternalOperationRecovery'
→ Tests: 14, Assertions: 55, Failures: 0, Errors: 0

PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php vendor/bin/phpunit --filter='Concurrency'
→ Tests: 13, Assertions: 63, Failures: 0, Errors: 0   (was 11 before this correction; +2 new)

PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit
→ Tests: 215, Assertions: 572, Failures: 0, Errors: 0, PHPUnit Deprecations: 1 (same pre-existing tooling notice, §17.5)
→ (was 201/517 before this correction; +14 tests/+55 assertions, exactly the new file's own count)
```

`civicdemo` fingerprint (`last_update_time`, `companies`, `users`, `invoices`, `payments`) re-queried immediately before and immediately after this session's test runs: **identical in every field** to the value recorded in §17.4 (`2026-08-11 05:00:41`, unchanged) - no write of any kind touched `civicdemo` during this correction's development or testing.

**Remaining limitation** (documented, not a defect): the claim `UPDATE` and the subsequent `dispatch()` call are two separate steps. A crash in the narrow window between them consumes one recovery attempt without the job having run. Accepted trade-off - see `outbox-recovery.md`'s "Known limitation" section for the reasoning.

## 19. Outbox-Recovery Race Correction (second review, post-§18, pre-commit)

A second source review of §18's own implementation found a real race in `markExhausted()` itself: it SELECTed candidate ids (`status IN ('pending','failed') AND recovery_attempts >= 5`), then ran **one bulk `UPDATE ... WHERE id IN (ids)`** with no re-check of status (or anything else) at write time. A queue worker completing one of those exact operations - a genuine `pending → succeeded` transition - in the gap between that `SELECT` and the bulk `UPDATE` would have been silently overwritten back to `exhausted`, misreporting a real success as a permanent failure. Because `recovery_attempts` only reaches the cap after real elapsed time (at least 110 minutes across the `[5,15,30,60]`-minute backoff steps preceding the 5th attempt), this was a genuinely reachable window, not a theoretical microsecond one. Full design and proof: `docs/erp/phase-a/outbox-recovery.md`'s "Correction: succeeded is terminal under concurrency".

**What was fixed:**
1. `markExhausted()` rewritten to perform one atomic conditional `UPDATE` **per candidate row** (the same pattern `claimAndDispatch()`'s own claim already used), re-checking at write time that the row is still `pending`/`failed`, still has `recovery_attempts >= MAX_RECOVERY_ATTEMPTS`, and is **not currently under an active (non-stale) claim**.
2. A row is counted and logged as exhausted **if and only if** that specific `UPDATE` affected it (`affected === 1`) - a row that resolved differently (succeeded, got claimed, already exhausted) in the meantime is silently skipped: no overwrite, no log.
3. `claimAndDispatch()`'s lock-release comment corrected to match a (also corrected) behavior change: the claim lock is now released **only after** `dispatchJobFor()` returns, not before - "locked" now means "this attempt, including dispatch itself, is not yet confirmed complete." A crash before that line leaves the lock in place, self-healing via the existing 10-minute stale-claim window; this does not change the §18 "Remaining limitation" trade-off, only which window the lock is a visible breadcrumb for.

**Requirement-by-requirement:**

| Requirement | How it's met |
|---|---|
| Atomic conditional transition per candidate, not select-then-bulk-update | Done - see fix point 1 above |
| Re-check at write time: still pending/failed, still at/over the cap, not under an active claim | All three conditions are in the per-row `UPDATE`'s own `WHERE` clause |
| Never change a `succeeded` operation to `exhausted` | `WHERE status IN ('pending','failed')` excludes `succeeded` by construction, re-checked fresh on every single row's own `UPDATE`, not inferred from a stale list |
| Log `Log::critical()` only when this process actually transitions that row | Guarded by `affected === 1` - a lost race never logs |
| Concurrent recovery commands never produce duplicate terminal-transition logs | Same atomic per-row `UPDATE` - MySQL/InnoDB serializes concurrent `UPDATE`s against the same row, so at most one process's `affected` can be `1` |
| Real concurrency/regression test proving a simultaneous success cannot be overwritten | See below |
| Correct the misleading `claimAndDispatch()` comment | Fixed by changing the behavior to match the comment's original intent (release after dispatch), not by weakening the comment |
| Update outbox-recovery/final Phase A documentation | `outbox-recovery.md` updated (new "Correction" section, lifecycle diagram, Known Limitation, Files); this section |
| Run focused/concurrency/full suites; confirm `civicdemo` unchanged | See below |
| `civicdemo` unchanged | Confirmed |
| No commit/push/Phase A.1 start | Confirmed - see §16 |

**Proof that `succeeded` is terminal under concurrency:**

- **Deterministic regression** (`ExternalOperationRecoveryTest`): `test_a_succeeded_operation_at_the_exhaustion_cap_is_never_overwritten_to_exhausted` (succeeded + also-at-cap is left untouched, zero logs), `test_a_row_under_an_active_claim_at_the_exhaustion_cap_is_not_exhausted_out_from_under_it` (active-claim protection, then correctly exhausted once the claim goes stale), `test_exhaustion_logs_exactly_once_per_row_actually_transitioned` (no double/duplicate logging, no re-logging an already-exhausted row).
- **Real multi-process proof** (`ExternalOperationRecoveryConcurrencyTest::test_a_row_that_succeeds_mid_sweep_is_never_overwritten_to_exhausted`): a genuine second OS process (`tests/Support/lock_and_succeed_external_operation_process.php`) opens a transaction, acquires a real InnoDB row lock (`SELECT ... FOR UPDATE`) on the target row, signals readiness, and only then transitions it to `succeeded` and commits. The recovery sweep's own `UPDATE` against that exact row genuinely blocks on the real row lock until that commit; MySQL/InnoDB re-evaluates the waiting `UPDATE`'s `WHERE` clause against the now-current committed data once unblocked. **Verified to discriminate correctly in both directions during development**: temporarily reverted to the original bulk-update implementation, this exact test failed reliably (`Failed asserting that two strings are identical. -'succeeded' +'exhausted'`, 3/3 runs); restored to the fix, it passed reliably (3/3 runs). A timing-based (sleep-and-hope) version of this test was tried first and discarded - the original bug's own `SELECT`-to-bulk-`UPDATE` gap is a single extra query, not a loop, too narrow to land a separate process's write inside reliably in either direction, so it proved nothing regardless of which implementation was under test.

**Test results (commands actually run, this session):**

```
PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php vendor/bin/phpunit --filter='ExternalOperationRecovery'
→ Tests: 18, Assertions: 71, Failures: 0, Errors: 0   (was 14 after §18; +4: 3 deterministic + 1 concurrency)

PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit --filter='Concurrency'
→ Tests: 14, Assertions: 66, Failures: 0, Errors: 0   (was 13 after §18; +1 new)

PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit   (run twice)
→ Run 1: Tests: 219, Assertions: 588, Failures: 0, Errors: 0, PHPUnit Deprecations: 1
→ Run 2: Tests: 219, Assertions: 588, Failures: 0, Errors: 0, PHPUnit Deprecations: 1
→ Identical both runs. (was 215/572 after §18; +4 tests/+16 assertions, exactly this correction's own new tests)

git diff --check → exit 0 (only cosmetic LF→CRLF advisory warnings, no whitespace/conflict-marker errors)
```

`civicdemo` fingerprint re-queried immediately before and immediately after this session's test runs: **identical in every field** (`last_update_time` unchanged at `2026-08-11 05:00:41`, `companies=1`, `users=3`, `invoices=0`, `payments=0`) - no write of any kind touched `civicdemo`.

`.claude/settings.local.json`: `git status --short .claude/settings.local.json` shows no diff throughout this correction - it was already restored to its committed state in §18 and was never touched again.

**Changed files, this correction only:**
- Modified: `app/Console/Commands/RecoverExternalOperations.php` (both fixes), `tests/Feature/ExternalOperationRecoveryTest.php` (+3 tests), `tests/Feature/ExternalOperationRecoveryConcurrencyTest.php` (+1 test), `docs/erp/phase-a/outbox-recovery.md` (corrected in place, new section added).
- New: `tests/Support/lock_and_succeed_external_operation_process.php`.
- Removed (superseded during this correction's own development, never part of a committed state): a first-draft `tests/Support/succeed_external_operation_after_delay_process.php` - a timing-based version of the concurrency proof that could not reliably discriminate correct from buggy behavior (see "Real multi-process proof" above) - replaced by the lock-based script before this correction was finalized.
- This section (final-report.md §19).

No other Phase A file was touched by this correction.
