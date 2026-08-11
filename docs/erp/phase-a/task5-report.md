# Phase A Task 5 — Idempotency and Duplicate-Submission Protection: Final Report (Twice-Revised)

Branch: `feature/erp-phase-a-posting-safety`. No commit, push, merge, or PR was made — all changes are working-tree only, per the engagement's standing rules. `civicdemo` was never targeted by a destructive command; all destructive testing ran against `civicdemo_test` only. **Task 6 has not been started, per instruction.**

This report has been revised twice. The first revision replaced a time-bucketed derived key with an explicit request token, removed two incorrect unique constraints, added gateway-callback conflict detection, and moved a receipt upload off the retryable transaction. A second review found the token mechanism itself still had three gaps — all closed in this revision (§0 below). Full design rationale: the twice-revised `docs/erp/phase-a/idempotency-design.md` (§12 covers this pass specifically). Audit-trail addendum: `docs/erp/phase-a/posting-audit.md`.

## 0. This pass: fail closed, permanent tombstone, commit-only file ownership

1. **`IdempotencyService::resolveToken()` now fails closed.** It previously minted a fallback UUID when no client-supplied token was present, silently giving an un-wired caller zero duplicate protection. It now throws `IdempotencyTokenRequiredException` (missing or malformed — validated for length 8–191 and restricted to `[A-Za-z0-9._-]`) before any financial record is created, caught by all 6 Mechanism-B controllers and converted to a validation-style `Reply::error()`. Mechanism-A operations (order/estimate conversion, recurring occurrence) never call `resolveToken()` and are unaffected, satisfying "preserve compatibility only where a stable domain/source key already guarantees idempotency." No un-wired legacy integration exists in this codebase today, so no stable-domain-key exemption was needed for any real call site.
2. **Completed idempotency keys are now permanent tombstones.** Pruning previously deleted a completed row once its retention window passed — releasing the unique constraint and permitting a very-late replay to create a *second* financial document under an already-used token. The column governing this was renamed `expires_at` → `response_expires_at` and its scope narrowed: only the cached `response` body is ever cleared; the row's identity (`company_id, scope, idempotency_key, payload_fingerprint, subject_type, subject_id`) is never deleted once completed. A replay after the response has been pruned reconstructs a minimal response from the permanent columns.
3. **`PaymentController::store()`'s staged-file ownership flag now reflects an actual commit, not merely that the callback started running.** The flag is set exclusively inside the `DB::afterCommit()` closure (reset to `false` at the start of every callback attempt, so an earlier rolled-back retry can't leave a stale `true`), guaranteeing the staged file is deleted on every non-owning exit path (missing/malformed token, validation failure after staging, payment-creation throwing, `ExternalOperation`-creation throwing, an exact retry resolving without running the callback) and preserved whenever — and only whenever — the row genuinely committed (including when the job dispatch itself subsequently fails).

---

## 1. Protected workflows

All 11 named operations remain protected; the mechanism for six of them changed in this remediation:

| # | Workflow | Mechanism |
|---|---|---|
| 1 | Order completion → invoice → automatic payment | Task 4 lock/constraint (unchanged) |
| 2 | Estimate acceptance → invoice (authenticated) | Same (unchanged) |
| 3 | Public estimate acceptance → invoice | Same (unchanged) |
| 4 | Normal invoice creation | **Revised**: `IdempotencyService::resolveToken()` (was `derivedKey()`) |
| 5 | Manual recurring-invoice generation | Locked profile row + occurrence unique constraint (unchanged) |
| 6 | Scheduled recurring-invoice generation | Same constraint as #5 (unchanged) |
| 7 | Vendor-credit application to purchase bills | **Revised**: `resolveToken()` on top of Task 4's lock |
| 8 | Vendor-payment allocation | **Revised**: `resolveToken()` |
| 9 | Purchase-order → purchase-bill conversion | **Revised**: `resolveToken()` only — the unique DB constraint was removed (see §3) |
| 10 | Customer credit-note creation | **Revised**: `resolveToken()` only — the unique DB constraint was removed, replaced by an invoice-balance business rule (see §3) |
| 11 | Payment creation endpoints and callbacks | **Revised**: manual entry uses `resolveToken()`; gateway callbacks now include material-field conflict detection (see §6); receipt upload moved off the retryable transaction (see §5) |

## 2. Keys and payload-fingerprint rules

Full per-operation table in `idempotency-design.md` §3. Summary of the change: every Mechanism-B call site (items 4, 7, 8, 9, 10, 11a) now uses `IdempotencyService::resolveToken($request)` as the key — the `Idempotency-Key` HTTP header first, then an `idempotency_token` hidden form field minted server-side when the create page/modal is rendered, then (only if neither is present) a freshly-minted, single-use UUID fallback. The payload fingerprint (`ksort` + `sha256`) is still computed for every call, but now serves **only** conflict detection (same token, materially different content → `IdempotencyConflictException`), never the key itself. `derivedKey()` (payload fingerprint + a five-minute time bucket) has been removed entirely.

Items 1–3, 5–6 are unaffected — they keep their stable, Task-4-era source-occurrence keys (order/estimate id, recurring-profile + occurrence date).

## 3. New constraints (revised)

| Table | Constraint | Migration | Status |
|---|---|---|---|
| `idempotency_keys` (new table) | `UNIQUE(company_id, scope, idempotency_key)` | `2026_08_11_100001` | Unchanged — and, as of this pass, explicitly **permanent**: never released by pruning (§0, §7) |
| `idempotency_keys` | `response_expires_at` column + index (renamed from `expires_at`) | `2026_08_11_140001` (revised in place) | Governs only the cached `response` body, not the row itself — see §0 |
| `invoices` | `UNIQUE(company_id, invoice_recurring_id, issue_date)` | `2026_08_11_110001` | Unchanged |
| `purchase_bills` | ~~`UNIQUE(company_id, purchase_order_id)`~~ → plain index `purchase_bills_company_id_purchase_order_id_index` | `2026_08_11_120001` (revised in place) | **Removed this remediation** — see §8 below |
| `credit_notes` | ~~`UNIQUE(company_id, invoice_id)`~~ → plain index `credit_notes_company_id_invoice_id_index` | `2026_08_11_130001` (revised in place) | **Removed this remediation** — see §8 below |

The two removed constraints were reverted in place (the same migration files, rewritten to their corrected final form — both migrations were still uncommitted working-tree changes from this same task, so there was no external history to preserve by adding new drop-migrations instead) and manually reconciled against both `civicdemo` and `civicdemo_test` via the equivalent `ALTER TABLE ... DROP INDEX ... ADD INDEX ...`, confirmed via `SHOW INDEX`.

Two pre-existing constraints (not added by this task) continue to satisfy this task's requirements and remain untouched: `payments.(transaction_id, company_id)` and `payments.(event_id, company_id)`, both company-scoped composites since `2022_09_01_000000_add_company_id_in_all_table.php`.

## 4. Row-lock/state-transition strategy

Unchanged from the original report for items 1–8. Item 9 no longer has a schema-level lock/constraint backstop (the unique constraint was removed) — `resolveToken()`'s token-keyed `idempotency_keys` row is now the *sole* concurrency guard for a single bill-creation request; `StoreBill`'s own (unlocked, pre-existing, deliberately unchanged) validation rule still gates the current one-bill-per-PO UI flow. Item 10 gained an explicit lock: `CreditNoteController::store()` now locks the invoice row (`Invoice::where('id', ...)->lockForUpdate()`) before computing the sum of existing credit notes against it, so two concurrent credit-note submissions against the same invoice cannot both pass the balance check before either commits.

## 5. Payment receipt upload durability (new this remediation)

`PaymentController::store()`'s optional receipt attachment previously ran `Files::uploadLocalOrS3()` directly inside the idempotency-wrapped, retryable transaction. Fixed with the same durable stage/`ExternalOperation`/queued-job pattern Task 4 already proved for purchase-order item images:

- Staged to `storage/app/payment-receipt-staging/` **before** the transaction opens.
- An `ExternalOperation` row (`operation = payment_receipt_upload`, `status = pending`) is created **inside** the transaction, right after the `Payment` row saves.
- `App\Jobs\UploadPaymentReceiptJob` is dispatched `->onConnection('database')->afterCommit()` — durably persisted in the `jobs` table before it ever runs.
- The job uploads the file, sets `payments.bill`, marks the operation `succeeded`; on exhausted retries it marks the operation `failed` and logs the error — **the payment itself remains a valid, complete financial record either way**.
- If a specific request resolves to an *existing* payment (an exact-token retry) rather than running the create logic, that request's own freshly-staged file is deleted immediately (tracked via a `$callbackRan` flag, cleaned up in a `finally` block) — never leaked, never uploaded a second time.

New: `app/Jobs/UploadPaymentReceiptJob.php`, `ExternalOperation::OPERATION_PAYMENT_RECEIPT_UPLOAD`.

## 6. Conflict behavior

- **Missing or malformed token** (items 4, 7, 8, 9, 10, 11a, new this pass): `IdempotencyTokenRequiredException` → `Reply::error('A valid idempotency token is required.')`. No financial record is created — the exception is thrown before `IdempotencyService::handle()`'s transaction opens.
- **Materially different payload, same token** (items 4, 7, 8, 9, 10, 11a): `IdempotencyConflictException` → `Reply::error('Duplicate submission detected.')`. Now genuinely reachable (a client bug or a tampered/replayed request reusing a token with altered data), not merely a defensive branch.
- **Genuinely different source/occurrence** (items 5–6): never blocked — normal create.
- **Item 10, over-credit**: `InvalidPostingAmountException` (new business rule — total credited amount vs. invoice total, computed under a lock) → `Reply::error()`. Historical credit-note totals are never altered by a rejected later submission.
- **Item 9, exact resubmission via the real HTTP form**: `StoreBill`'s own (unchanged) `unique:purchase_bills` validation rejects it first, with a friendly "already taken" error, before the controller's idempotency-wrapped body is reached — an acceptable, disclosed conflict response for the current UI flow, not a gap.
- **Item 11b, gateway replay conflict (new this remediation)**: a `transaction_id`/`event_id` match whose company, gateway, invoice association, currency, amount, or status transition disagrees with the existing row **never modifies the existing payment, never creates a new one**, logs a security-relevant warning, and throws `GatewayPaymentConflictException` — caught globally by `App\Exceptions\Handler` (one code path shared by all ~9 gateway controllers) and converted to a generic `409` failure response. Allowed status transitions: `pending → {pending, complete, failed}`, `failed → {failed, complete}`, `complete → {complete}` (terminal — no regression).

## 7. Idempotency lifecycle (revised this pass — permanent tombstone)

- **Retention, three separate rules in the same table** (`PruneIdempotencyKeys`' own docblock states this explicitly): a completed row's identity is **permanent** (never deleted — this is what makes the "used token can never create a second document" guarantee hold indefinitely, not just for 48 hours); its cached `response` body carries `response_expires_at = completion + 48h` and is cleared (not deleted as a row) once past that; abandoned `processing` rows (>1h old — never a completed financial document, so safe to remove) are deleted to recover the token for a future retry.
- **Cleanup**: `php artisan idempotency:prune` (scheduled daily, 03:10) clears expired `response` bodies and recovers abandoned `processing` rows — it never deletes a completed row, full stop.
- **Post-prune replay**: proven end-to-end (`IdempotencyKeyLifecycleTest::test_a_replay_after_prune_still_resolves_to_the_original_result_and_never_creates_a_duplicate`) — advances test time past the retention window, runs the real `idempotency:prune` command, then replays the same token through the real `IdempotencyService::handle()` and asserts the callback does not re-run and the original `subject_id` is still returned.
- **Response serialization / sensitive-data exclusion**: enforced by convention — every callback returns a small, flat array of identifiers/status fields only, documented in `IdempotencyService`'s own docblock as a requirement for any future call site. `subject_type`/`subject_id` are mandatory specifically because they are what survives once `response` is pruned.
- **Resuming after a client timeout**: an aborted request's DB connection close triggers an implicit rollback of any open transaction — no partial row is ever left; a retry with the same token is always safe.
- **Concurrent pending requests**: unchanged from the original design — block on InnoDB's own duplicate-key row-level serialization until the first request commits or rolls back.

New/revised: `App\Console\Commands\PruneIdempotencyKeys` (rewritten), `database/migrations/2026_08_11_140001_add_expiry_to_idempotency_keys_table.php` (revised in place: renames `expires_at` → `response_expires_at`), `App\Exceptions\IdempotencyTokenRequiredException` (new), a `Kernel.php` schedule entry.

## 8. Removed: incorrect `credit_notes`/`purchase_bills` uniqueness

See §3 and `idempotency-design.md` §8 for the full rationale. In brief: both constraints were found to encode a *current UI limitation* as a *permanent schema invariant*, blocking legitimate future/present functionality (multiple partial credit notes; multiple/partial bills per PO). Removed, replaced with plain indexes; credit notes gained a new invoice-balance business rule in its place, purchase bills' existing FormRequest validation was deliberately left unchanged.

## 9. Tests and exact results

New/changed test files, by item:

| Item | Files | Notes |
|---|---|---|
| Infra | `IdempotencyServiceTest` (18 tests: prior 5 core-contract tests, +7 this pass — missing/empty/malformed token rejected (6, data-provider), well-formed UUID accepted, header/field consistency (dedup across both paths) — replacing the old `derivedKey()` tests) | |
| 1–3 | `EstimateAcceptanceAtomicityTest`, `EstimateAcceptanceConcurrencyTest` | Unaffected |
| 4 | `InvoiceCreationIdempotencyTest`, `InvoiceCreationConcurrencyTest` | Unaffected by this pass (already token-based) |
| 5–6 | `RecurringInvoiceIdempotencyTest`, `RecurringInvoiceConcurrencyTest` | Unaffected |
| 7 | `VendorCreditApplicationTest` (4 call sites given an explicit token, exposing that 2 of its assertions were previously passing for the wrong reason — see §10), `VendorCreditApplicationIdempotencyTest` (2 call sites given explicit tokens), `apply_vendor_credit_process.php` (support script given a token) | |
| 8 | `VendorPaymentAtomicityTest` (**new fix this pass** — its `request()` helper had no token at all; 2 of its 4 tests were passing for the wrong reason, see §10), `VendorPaymentIdempotencyTest` (one manually-built request given a token) | |
| 9 | `PurchaseBillIdempotencyTest` | Unaffected (already token-based) |
| 10 | `CreditNoteIdempotencyTest` (rewritten `request()` helper's default), `CreditNoteTransactionSafetyTest` (**new fix this pass** — real HTTP POST had no token field) | |
| 11a | `PaymentIdempotencyTest` | Unaffected; `PaymentReceiptUploadTest` +4 new tests this pass: missing-token-after-staging, payment-creation-throws (forces a real FK violation on `bank_account_id`), external-operation-creation-throws (forces a real unique-constraint collision by pre-seeding a row at the predicted next `payments.id`), dispatch-failure-preserves-the-committed-file |
| 11b | `MakePaymentTraitTest`, `MakePaymentTraitConcurrencyTest` | Unaffected |
| Lifecycle | `IdempotencyKeyLifecycleTest` (rewritten for permanent-tombstone semantics: tombstone survives any expiry, response is cleared not the row, unexpired response left alone, abandoned/recent processing rows — +1 new end-to-end post-prune replay test) | |

**Final combined regression run** (`vendor/bin/phpunit --filter='^(?!.*(ExampleTest|MobileAppDownloadSettingsTest)).*'`): **178 passed, 0 failed, 475 assertions.** Run multiple times in full with identical results (no flakes observed). Up from the previously-reported 163 (the first-revision Task 5 total).

`git diff --check`: clean (0 errors — only pre-existing line-ending/CRLF conversion warnings, unrelated to content). No test targets `civicdemo`: `phpunit.xml` forces `APP_ENV=testing` → `civicdemo_test`; every `tests/Support/*.php` child-process script independently guards on the database name ending in `_test`.

## 10. Deferred risks (revised)

- **A real test-suite gap was found and fixed by this pass, worth naming explicitly**: `VendorPaymentAtomicityTest` and two tests in `VendorCreditApplicationTest`/`VendorCreditApplicationConcurrencyTest`'s supporting script had no `idempotency_token` at all before this pass. Because `resolveToken()` used to fall back to a minted UUID, they happened to still exercise real posting logic — but once it fails closed, the SAME tests would have started asserting on a generic `'fail'` status produced by a token-required rejection, not the specific over-application/atomicity behavior each test's name claims to prove, while still nominally "passing" (their assertions were loose enough - `'fail'` - to not notice the difference). This is exactly the kind of silent regression a fail-closed design is meant to surface; it surfaced here in the test suite itself, was caught by actually reading the failure output rather than trusting green, and is fixed by giving every one of these calls its own explicit token.
- **No per-gateway audit beyond the shared `MakePaymentTrait` fix** — still true, unchanged from the original report. Webhook signature verification, replay windows, and SDK-specific response validation for the ~9 individual gateway controllers were not audited in this task.
- **Item 9's concurrency guard is now token-only** (the schema constraint was removed) — a genuinely concurrent pair of bill-creation requests with *different* tokens for the *same* PO will both succeed (by design, since multiple bills per PO must now be possible) — this is correct per the new business requirement, not a gap.
- **`GatewayPaymentConflictException`'s global handler returns a generic `409`** for every gateway controller uniformly — a specific gateway's SDK/webhook contract might expect a different status code or body shape on a "reject" response (most tolerate any non-2xx as "retry later," but this was not individually verified per gateway).
- **Two long-pre-existing, out-of-scope bugs reconfirmed (not fixed)**, first documented in `task4-report.md` §6: `PurchaseBillObserver::created()`'s unguarded `PurchaseOrder::find(...)->purchase_order_number` dereference, and `Modules\Webhooks\Observers\InvoiceObserver::sendQueue()`'s unguarded `$invoice->clientdetails->toArray()`.
- **The token character/length validation (`[A-Za-z0-9._-]`, 8–191 chars) is deliberately permissive** — wide enough to accept both UUIDs and arbitrary reasonable API-client-generated tokens. It rejects the specific malformed shapes tested (whitespace, path traversal, SQL/HTML-injection-shaped strings, too-short, too-long) but is not an exhaustive security control on its own; the token is never interpolated into SQL or rendered unescaped, so its role here is normalization and DB-column-width safety, not injection prevention (that already comes from parameterized queries/Blade escaping elsewhere).

## 11. Changed-file list

*(Combined across both remediation passes; entries marked "this pass" are new since the previously-reported 163-test revision.)*

**Core service**
- `app/Services/IdempotencyService.php` (rewritten: `resolveToken()` replaces `derivedKey()` [pass 1]; fails closed with length/character validation, `response_expires_at` instead of deleting the row, pruned-response reconstruction [pass 2, this pass])
- `app/Exceptions/IdempotencyTokenRequiredException.php` (new, this pass)
- `database/migrations/2026_08_11_140001_add_expiry_to_idempotency_keys_table.php` (new [pass 1]; revised in place this pass to rename `expires_at` → `response_expires_at`, reconciled on both `civicdemo`/`civicdemo_test` via `ALTER TABLE ... CHANGE ...`)
- `app/Console/Commands/PruneIdempotencyKeys.php` (rewritten this pass: never deletes a completed row, only clears its `response`)
- `app/Console/Kernel.php` (schedule entry comment updated this pass)

**Constraint removals**
- `database/migrations/2026_08_11_120001_add_unique_purchase_order_constraint_to_purchase_bills_table.php` (revised in place)
- `database/migrations/2026_08_11_130001_add_unique_invoice_constraint_to_credit_notes_table.php` (revised in place)
- `app/Http/Requests/CreditNotes/StoreCreditNotes.php` (`invoice_id` uniqueness rule removed)

**Token wiring (items 4, 7, 8, 9, 10, 11a)**
- `app/Http/Controllers/InvoiceController.php`, `app/Http/Controllers/CreditNoteController.php`, `app/Http/Controllers/PaymentController.php`
- `Modules/Purchase/Http/Controllers/VendorCreditController.php`, `Modules/Purchase/Http/Controllers/PurchaseVendorPaymentController.php`, `Modules/Purchase/Http/Controllers/PurchaseBillController.php`
- `resources/views/invoices/ajax/create.blade.php`, `resources/views/invoices/ajax/create-timelog-invoice.blade.php`, `resources/views/credit-notes/ajax/create.blade.php`, `resources/views/payments/ajax/create.blade.php`
- `Modules/Purchase/Resources/views/vendor-credits/ajax/apply_to_bill.blade.php`, `Modules/Purchase/Resources/views/vendor-payments/ajax/create.blade.php`, `Modules/Purchase/Resources/views/bills/ajax/create.blade.php`
- All 6 of the controllers above gained a `catch (IdempotencyTokenRequiredException $e)` block this pass; `VendorCreditController` also gained a `redirect_url` fallback (`?? route('vendor-credits.show', $response['subject_id'])`) for a post-prune replay.

**Credit-note balance rule**
- `app/Http/Controllers/CreditNoteController.php` (same file as above — invoice lock + balance check added [pass 1])
- `resources/lang/eng/messages.php` (new `creditNoteExceedsInvoiceBalance` message [pass 1])

**Gateway conflict detection**
- `app/Traits/MakePaymentTrait.php` (rewritten: material-field + status-transition conflict detection)
- `app/Exceptions/GatewayPaymentConflictException.php` (new)
- `app/Exceptions/Handler.php` (global renderable handler)

**Payment receipt durability**
- `app/Http/Controllers/PaymentController.php` (same file as above — staging + `ExternalOperation` + job dispatch [pass 1]; rewritten this pass so the staged-file ownership flag is set only inside `DB::afterCommit()`, reset per callback attempt, and the fingerprint-build/`handle()` call moved fully inside the `try`/`finally` so every exit path is covered)
- `app/Jobs/UploadPaymentReceiptJob.php` (new)
- `app/Models/ExternalOperation.php` (new `OPERATION_PAYMENT_RECEIPT_UPLOAD` constant)

**Tests**
- `tests/Feature/IdempotencyServiceTest.php` (revised pass 1; this pass: `derivedKey()`-adjacent tests replaced with missing/malformed-token-rejected + header/field-consistency tests)
- `tests/Feature/InvoiceCreationIdempotencyTest.php`, `InvoiceCreationConcurrencyTest.php` (revised pass 1, unaffected this pass)
- `tests/Support/create_duplicate_invoice_process.php` (revised pass 1: accepts an explicit token argument)
- `tests/Support/apply_vendor_credit_process.php` (**this pass**: given an explicit per-process token)
- `tests/Feature/CreditNoteIdempotencyTest.php` (rewritten pass 1)
- `tests/Feature/CreditNoteTransactionSafetyTest.php` (**this pass**: given a token - a pre-existing Task 4 test that predates any of Task 5's controller changes)
- `tests/Feature/PurchaseBillIdempotencyTest.php` (rewritten pass 1, unaffected this pass)
- `tests/Feature/VendorCreditApplicationTest.php`, `VendorCreditApplicationConcurrencyTest.php` (docblock), `VendorCreditApplicationIdempotencyTest.php` (**this pass**: every remaining un-tokened call site given an explicit token)
- `tests/Feature/VendorPaymentAtomicityTest.php` (**this pass, new fix**: `request()` helper given a token - see §10)
- `tests/Feature/VendorPaymentIdempotencyTest.php` (revised pass 1; this pass: the one manually-built cross-company request given a token)
- `tests/Feature/PaymentIdempotencyTest.php` (revised pass 1, unaffected this pass)
- `tests/Feature/PaymentReceiptUploadTest.php` (new pass 1; **+4 tests this pass**: missing-token-after-staging, payment-creation-throws, external-operation-creation-throws, dispatch-failure-preserves-file)
- `tests/Feature/MakePaymentTraitTest.php` (revised pass 1, unaffected this pass)
- `tests/Feature/IdempotencyKeyLifecycleTest.php` (new pass 1; **rewritten this pass** for permanent-tombstone semantics, +1 end-to-end post-prune replay test)

**Docs**
- `docs/erp/phase-a/idempotency-design.md` (rewritten)
- `docs/erp/phase-a/posting-audit.md` (Task 5 remediation addendum appended)
- `docs/erp/phase-a/task5-report.md` (this report, revised)

*(All other files shown as modified/untracked in `git status` — `DocumentNumberService` and its supporting files, the Task 4 atomicity/durability files, the three SuperAdmin model fixes, etc. — are Task 0–4 deliverables from earlier in this engagement, unchanged in this segment.)*

---

Per your instruction, **Task 6 has not been started.** Awaiting your review of these results before proceeding.
