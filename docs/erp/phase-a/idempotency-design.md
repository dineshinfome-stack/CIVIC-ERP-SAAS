# Phase A Task 5 — Idempotency and Duplicate-Submission Protection: Design

**Status: current, final.** This document (including both remediation passes described below) reflects the implemented state as of the end of Phase A. See `docs/erp/phase-a/final-report.md` for the phase-wide summary. One related but distinct concern, added after this document was last revised: durable tracking (§9's outbox) is not the same guarantee as automatic recovery from a dispatch that never happened - see `docs/erp/phase-a/outbox-recovery.md` for the final correction that closes that gap; nothing in this document's own token/tombstone design changed as a result.

Branch: `feature/erp-phase-a-posting-safety`. Builds directly on Task 4's atomicity work (`posting-audit.md`, `task4-report.md`) — every workflow protected here already has a single, row-locked, retryable `DB::transaction()` boundary; this task adds *duplicate-submission* protection on top of that, not a replacement for it.

**This is the twice-remediated design.** The first review replaced the original time-bucketed derived key with an explicit, client-supplied request token, and removed two incorrect `credit_notes`/`purchase_bills` unique constraints (§10). A second review found the token mechanism itself still had three gaps, all closed below: (1) `resolveToken()` silently minted a fallback token when none was supplied, giving an un-wired caller zero duplicate protection without ever surfacing that fact — it now fails closed (§1, §12). (2) A completed idempotency key could be pruned entirely after its retention window, which would let the same token be reused to create a *second* financial document on a very late replay — completed rows are now permanent tombstones; only their cached response body is ever pruned (§12). (3) `PaymentController::store()`'s staged-receipt cleanup could keep or delete the wrong file under several rollback paths, because the ownership flag was set when the callback *started* rather than when the transaction actually *committed* — it is now set exclusively inside the `DB::afterCommit()` closure (§9).

## 1. Two mechanisms, chosen per operation shape

**Mechanism A — locked source row + company-scoped unique DB constraint** (extends Task 4's pattern, unchanged by this remediation): for true 1:1 or occurrence-keyed source-document conversions, where the source itself is the natural, stable identity:
- Order completion → invoice (`invoices.order_id`), estimate acceptance → invoice (`invoices.estimate_id`, `accept_estimates.estimate_id`) — Task 4.
- Recurring invoice occurrence: `UNIQUE(company_id, invoice_recurring_id, issue_date)` on `invoices`.

Each locks the source/profile row first, then `find`-or-`create`s against the constraint under that lock, resolving to the existing row (not an error) when the create loses the race.

**Mechanism B — explicit request idempotency token via `IdempotencyService`**: for "free-standing creation" endpoints with no source document to lock, and (after this remediation) for conversions where the target legitimately supports more than one result per source (credit notes, purchase bills):

- `App\Models\IdempotencyKey` / `idempotency_keys` table: `company_id, scope, idempotency_key, payload_fingerprint, status (processing|completed), subject_type, subject_id, response (json), response_expires_at`, `UNIQUE(company_id, scope, idempotency_key)`.
- `App\Services\IdempotencyService::handle($companyId, $scope, $key, $payload, $callback)` wraps `IdempotencyKey::create(['status' => 'processing', ...])` + `$callback()` + mark-completed inside **one** `DB::transaction($closure, RECOMMENDED_RETRY_ATTEMPTS)`.
- **`resolveToken($request, $formField = 'idempotency_token')`** — the key itself. Checks, in order: the `Idempotency-Key` HTTP header (API/public integration paths), then the `idempotency_token` hidden form field (the Blade/AJAX UI). **Fails closed** (second remediation pass, §12): if neither is present, or the supplied value fails length/character validation, it throws `IdempotencyTokenRequiredException` — caught by every call site, converted to a validation-style `Reply::error()`, **before any financial record is created**. It never falls back to a server-minted token; a caller that hasn't been wired for one must be fixed at the call site, not silently exempted from duplicate protection.
- `fingerprint($payload)`: order-independent (recursive `ksort` then `json_encode` then `sha256`) — used **only** for conflict detection (same token, different content), never as the identity/key itself.

### The token is minted once per rendered form, not once per submission

Every protected create form mints a fresh UUID server-side when the page/modal is rendered (`$this->idempotencyToken = (string) Str::uuid();` in the controller's `create()`/equivalent action) and carries it through as a hidden `idempotency_token` field, picked up automatically by the existing `.serialize()`-based AJAX submission (no other JS changes needed). A browser retry of the *same* submission (double-click, network retry, resubmitting a still-open form) carries the *same* token. Reopening/reloading the create form — "the user intentionally begins a new transaction" — mints a *new* token. This is what makes the guarantee correct: identity is tied to *the rendered request*, never to *what the user typed into it*.

### Why the same underlying primitive still works

Both mechanisms rely on the identical low-level primitive already proven in `DocumentNumberService` and `PurchaseOrderObserver` earlier in this engagement: **try insert, catch the specific duplicate-key `QueryException` (SQLSTATE 23000 / driver 1062), re-select, resolve.** A genuinely concurrent second request with the same key/constraint value **blocks** on InnoDB's own duplicate-key serialization until the first transaction commits or rolls back — never a lost update, never two documents, never a torn read.

## 2. Exact retry vs. conflicting retry vs. mid-flight vs. rollback vs. a genuinely new transaction

For `IdempotencyService::handle()`, by construction:

| Situation | Behavior |
|---|---|
| Missing or malformed token | `resolveToken()` throws `IdempotencyTokenRequiredException` before `handle()` is ever called — no financial record is created. See §12. |
| Exact retry (same token, same payload fingerprint) | Returns the **original cached `response`**, or — if the response body has since been pruned (§12) — a minimal response reconstructed from the row's permanent `subject_type`/`subject_id`. Either way, `$callback` is never re-run — never creates a second document. |
| Conflicting retry (same token, different payload fingerprint) | Throws `IdempotencyConflictException` — caught by every call site and converted to `Reply::error('Duplicate submission detected.')`. Reachable in practice now (unlike the original design, where a fingerprint mismatch under the same key was only a hash-collision event): a client-side bug or a tampered/replayed request reusing a token with altered form data lands here. |
| Original request still processing | The second request's `INSERT` blocks on InnoDB's own row-lock/duplicate-key serialization until the first commits or rolls back — never a lost update. |
| After original success | Same as "exact retry" above (the row is `status = 'completed'`). |
| After rollback/failure | `$callback` threw, so the **whole wrapping transaction** — including the `idempotency_keys` tracking row itself — rolled back together. Nothing is left behind; the same token can be retried cleanly and will run fresh. |
| A genuinely new transaction (a fresh token, because the create page was re-rendered) | Never blocked by an earlier one, no matter how similar the content — proven directly by `test_two_intentionally_separate_identical_submissions_succeed_with_different_tokens` (`IdempotencyServiceTest`) and the equivalent real-multi-process concurrency test for invoice creation. |

For Mechanism A (locked source row + DB constraint), the equivalent table is unchanged from the original design — see the original text preserved in `posting-audit.md`'s Task 4 section.

## 3. Keys and payload-fingerprint rules, per protected operation

| # | Operation | Mechanism | Key basis | Fingerprint fields (Mechanism B only) |
|---|---|---|---|---|
| 1 | Order completion → invoice → auto payment | Task 4 lock + constraint | `orders.id` (locked), `invoices.order_id` unique | n/a |
| 2 | Estimate acceptance → invoice | Task 4 lock + constraint | `estimates.id` (locked), `invoices.estimate_id` unique | n/a |
| 3 | Public estimate acceptance → invoice | Same as #2 | Same as #2 | n/a |
| 4 | Normal invoice creation | B | `resolveToken()`, scope `invoice.store` | `client_id, project_id, estimate_id, currency_id, issue_date, due_date, sub_total, total, item_name, quantity, cost_per_item, amount` |
| 5 | Manual recurring-invoice generation | A | `RecurringInvoice` row lock + `UNIQUE(company_id, invoice_recurring_id, issue_date)` | n/a |
| 6 | Scheduled recurring-invoice generation | A (same constraint as #5) | Same as #5 | n/a |
| 7 | Vendor-credit application to bills | B (on top of Task 4's lock) | `resolveToken()`, scope `vendor_credit.apply` | `vendor_credit_id, invoices[]` (id + submitted amount per line) |
| 8 | Vendor-payment allocation | B | `resolveToken()`, scope `vendor_payment.store` | `vendor_id, payment_date, bank_account_id, payment_made, excess, amounts[]` |
| 9 | Purchase-order → purchase-bill conversion | B (no schema constraint — see §10) | `resolveToken()`, scope `purchase_bill.store` | `vendor_id, purchase_order_id, issue_date, sub_total, total` |
| 10 | Credit-note creation | B (no schema constraint — see §10) | `resolveToken()`, scope `credit_note.store` | `invoice_id, sub_total, total, adjustment_amount` |
| 11a | Manual payment entry (`PaymentController::store`) | B | `resolveToken()`, scope `payment.store` | `invoice_id, project_id, amount, currency_id, exchange_rate, gateway, transaction_id, offline_method_id, bank_account_id, paid_on, remarks` |
| 11b | Gateway callbacks (`MakePaymentTrait::makePayment`) | Pre-existing DB constraints + corrected lookup + material-field conflict check (§7) | `payments.(transaction_id, company_id)` / `(event_id, company_id)` unique (predates this engagement) | n/a — gateway's own transaction/event id is the key |

## 4. Items 1–3: "resolve to existing," not "reject" (unchanged by this remediation)

`OrderController::completeOrderAtomically()`, `PublicUrlController::estimateAccept()`, and `EstimateController::accept()` all return the same **success** response on an exact duplicate resubmission, never an error — per this task's "an exact duplicate retry should return or resolve to the existing result where practical" rule.

## 5. Recurring invoices (unchanged by this remediation)

Manual "generate now," scheduled generation, two scheduler workers, and a retried scheduler job all converge on the same `UNIQUE(company_id, invoice_recurring_id, issue_date)` constraint, under a `RecurringInvoice` row lock. A **legitimate later occurrence** (a different `issue_date`) is never blocked. See `Kernel.php`'s `recurring-invoice-create` schedule entry for the (secondary, non-primary) `withoutOverlapping()` guard.

## 6. Payments: five kinds

- **Automatic order-completion payment** — Task 4's `payments.(company_id, idempotency_key)` constraint; untouched.
- **Manual payment entry** (`PaymentController::store()`) — Mechanism B, token-keyed (item 11a).
- **Gateway callbacks** — all funnel through `App\Traits\MakePaymentTrait::makePayment()`; see §7.
- **Vendor payments** / **Credit applications** — Mechanism B (items 8/7), on top of Task 4's existing locking.

`payments.transaction_id`'s uniqueness is **not** re-scoped by this task: it already carries a company-scoped composite unique constraint (`payments_transaction_id_company_id_unique`, added in `2022_09_01_000000_add_company_id_in_all_table.php`, predating this whole engagement) — confirmed by reading that migration and `SHOW INDEX`, not assumed.

## 7. Gateway replay conflict detection (new this remediation)

`MakePaymentTrait::makePayment()` is the shared find-or-update entry point behind every gateway callback (Stripe, PayPal, Square, Razorpay, Paystack, Mollie, Flutterwave, Authorize.Net, Payfast) and the automatic recurring-invoice Payfast payment. Before this remediation, a `transaction_id`/`event_id` match against an existing payment was treated as an unconditional "update in place" — trusting every incoming field, including a status regression from `complete` back to `failed`/`pending`.

**Now**, before writing anything, `detectGatewayPaymentConflicts()` compares the existing row's material/immutable fields against the incoming callback:

- company (defense-in-depth on top of the scoped lookup itself)
- gateway/provider
- invoice/order association (`invoice_id`, which `order_id` is derived from)
- currency
- amount (0.01 tolerance for float rounding)
- status transition validity (see the table below)

This app's `Payment` model has no "direction"/payment-type column, so that specific field from the remediation's list is not applicable here (documented, not silently skipped).

**Exact replay** (nothing material differs, and the status transition is allowed, including a self-transition) updates the same row and returns it — unchanged behavior.

**Conflicting replay** (something material differs, or the status transition is disallowed):
- Never modifies the existing payment.
- Never creates a new payment.
- Logs a security-relevant warning (`Log::warning('SECURITY: gateway payment replay conflict detected...', [...])`) with the payment id, gateway, transaction/event id, and the specific list of conflicts — before throwing.
- Throws `App\Exceptions\GatewayPaymentConflictException`, caught **globally** by `App\Exceptions\Handler` (not by each of the ~9 gateway controllers individually — they all share this one code path) and converted into a generic, safe failure response: `response()->json(['status' => 'fail', 'message' => 'Unable to process this payment notification.'], 409)`. Deliberately generic — a conflicting replay may be a tampering attempt, not just a bug, so internal field names/values are never echoed back.

### Allowed status transition map

```
'pending'  => ['pending', 'complete', 'failed'],
'failed'   => ['failed', 'complete'],
'complete' => ['complete'],
```

`complete` is terminal: once a payment is confirmed complete, no later callback may move it back to `pending` or `failed` — always a conflict. `failed → complete` is explicitly allowed: a delayed/late authoritative confirmation arriving after an earlier timeout/failure is a normal async-gateway occurrence (forward progress, not regression), proven by `test_a_late_success_confirmation_after_an_earlier_failure_is_allowed`.

The same conflict check is applied on the concurrent-race path too: if a duplicate-key violation on insert reveals a concurrent request won the race, its final committed state is checked with the identical `guardAgainstGatewayPaymentConflict()` call before being returned — never a blind "someone else already handled it, must be fine."

## 8. Removed: incorrect uniqueness on `credit_notes` and `purchase_bills` (new this remediation)

The original Task 5 design added company-scoped unique constraints on `credit_notes.(company_id, invoice_id)` and `purchase_bills.(company_id, purchase_order_id)`, reasoning from each FormRequest's own pre-existing (unlocked, non-company-scoped) "one per source" validation rule. That reasoning was wrong in both cases:

- **An invoice legitimately supports multiple partial credit notes** (e.g. two separate return/adjustment events against the same invoice). The old constraint would have made a second, legitimate partial credit note permanently impossible.
- **The roadmap requires partial and multiple billing against one purchase order** (a vendor invoicing a PO in installments). The old constraint would have encoded the *current* one-bill-per-PO UI limitation as a *permanent* database invariant, blocking that future work without another destructive schema change.

Both constraints were **removed** (`2026_08_11_130001` and `2026_08_11_120001`, revised in place — see each migration's own docblock) and replaced with plain, non-unique, company-scoped indexes (`credit_notes_company_id_invoice_id_index`, `purchase_bills_company_id_purchase_order_id_index`) for query performance only.

**Credit notes**: `StoreCreditNotes`'s `'invoice_id' => Rule::unique('credit_notes')` validation rule was removed outright (multiple partial credit notes are legitimate *today*, not just on a roadmap). In its place, `CreditNoteController::store()` now: (a) uses the explicit idempotency token (Mechanism B) for duplicate-submission protection, and (b) locks the invoice row and enforces a **new business rule** — the sum of all existing credit notes' totals for the invoice, plus the one being created, must never exceed the invoice's own total (`InvalidPostingAmountException` if it would, computed under the lock, never from client-submitted totals). Historical credit-note totals are never altered by a later rejected submission.

**Purchase bills**: `StoreBill`'s `'purchase_order_id' => 'required|unique:purchase_bills'` validation rule was deliberately **left in place** — the current UI flow is still one-bill-per-PO, and partial-billing UI work is a separate, not-yet-scoped effort. What changed is that `PurchaseBillController::store()`'s idempotency token (already present in the original design, just re-keyed from `derivedKey()` to `resolveToken()`) is now the *primary* duplicate-submission guard rather than a secondary layer in front of a DB constraint that would have made future partial billing impossible. A dedicated test (`test_existing_current_flow_validation_still_rejects_a_second_bill_for_the_same_po`) proves the current-flow validation is unaffected; a separate test proves the schema itself now permits multiple bills per PO at the persistence layer.

## 9. Payment receipt uploads: moved outside the retryable transaction (new this remediation)

`PaymentController::store()`'s optional receipt attachment previously called `Files::uploadLocalOrS3()` — a real file/S3 write — directly inside the idempotency-wrapped, retryable `DB::transaction()`. Fixed using the exact durable pattern already proven in Task 4 for purchase-order item images and invoice QuickBooks/Calendar sync:

1. **Before** the transaction: if a file was uploaded, it is staged to a stable local path (`storage/app/payment-receipt-staging/`) — capturing original name/mime/size before `move()`, since a queued job runs in a separate, later process and the original HTTP upload's temp file would already be gone by then.
2. **Inside** the transaction (after the `Payment` row saves): a new `ExternalOperation` row (`operation = payment_receipt_upload`, `status = pending`, `subject_type = payment`) is created, referencing the staged file.
3. **After commit**: `App\Jobs\UploadPaymentReceiptJob` is dispatched (`->onConnection('database')->afterCommit()`) — durably persisted in the `jobs` table before the job ever runs, so a process crash right after commit cannot lose the operation.
4. The job performs the actual upload, sets `payments.bill`, marks the operation `succeeded`, and cleans up the staged file. On exhausted retries (`$tries = 3`), it marks the operation `failed`, records the error, logs it, and still cleans up the staged file — the **payment itself remains a valid, complete financial record regardless of whether the attachment ever uploads successfully**.

**Staged-file cleanup ownership (second remediation pass)**: the FIRST version of this fix tracked a `$callbackRan` flag, set `true` at the *start* of the `IdempotencyService` callback. That was wrong for several rollback paths: if the callback started, created the `ExternalOperation` row, and *then* something later in the same transaction threw (or the whole transaction was retried after a caught deadlock), `$callbackRan` stayed `true` even though nothing had actually committed — the staged file would be wrongly preserved despite no `ExternalOperation` row existing in the database.

Corrected: the flag (`$stagedFileOwnedByCommittedOperation`) is now set **exclusively inside the `DB::afterCommit()` closure**, immediately before dispatching the job — the one place guaranteed to run if and only if the transaction that created the `ExternalOperation` row actually committed (never on rollback, and only once even under an internal retry, per the same `DB::afterCommit()` contract already proven in Task 4). It is also explicitly reset to `false` at the *start* of every callback attempt, so an earlier, rolled-back retry attempt's progress can never be mistaken for the attempt that ultimately matters. `PaymentController::store()`'s `finally` block deletes the request's own staged file whenever this flag is still `false` when the method returns — covering every exit path in one place:

- **`resolveToken()` rejects the request** (missing/malformed token) — staging already happened; the callback never ran; cleaned up.
- **Validation fails after staging** — same as above, whatever the cause.
- **The callback begins but its transaction rolls back** — whether because `Payment::save()` itself throws (e.g. an invalid `bank_account_id`), or `ExternalOperation::create()` throws (e.g. a genuine unique-constraint collision) — the whole transaction, payment included, rolls back together; the flag was never set; cleaned up.
- **An exact retry resolves to an existing payment** — the callback never runs at all; this request's own freshly-staged file is an orphan (the *original* request's own job already owns that payment's one-and-only upload); cleaned up.
- **Dispatch cannot be scheduled** (the job's own `dispatch()` call throws, e.g. a broken queue connection) — by this point the transaction has already committed and the flag is already `true` (set *before* the `dispatch()` call, not after) — correctly **preserved**, since the `ExternalOperation` row genuinely exists and still needs that file for a future retry, regardless of whether this specific dispatch attempt failed.

**No attachment row before upload success**: `payments.bill` stays `null` until the job actually succeeds — never set optimistically, never a phantom reference to a file that was never really uploaded.

Tested exhaustively in `PaymentReceiptUploadTest`: durable dispatch, successful upload, duplicate-job no-op, failed-upload-payment-still-valid, exact-retry-no-leak, missing-token-after-staging, payment-creation-throws, external-operation-creation-throws (forces a real unique-constraint collision by pre-seeding a row at the predicted next `payments.id`), and dispatch-failure-preserves-the-file.

## 10. Summary of what changed in the first remediation pass

| Area | Before | After |
|---|---|---|
| Idempotency key (items 4, 7, 8, 9, 10, 11a) | `derivedKey()`: `sha256(payload) + 5-minute time bucket` | `resolveToken()`: explicit client-supplied token (header or hidden form field), minted once per rendered create form |
| `credit_notes.(company_id, invoice_id)` | `UNIQUE` | Removed — plain index; multiple partial credit notes now allowed, capped by a new invoice-balance business rule |
| `purchase_bills.(company_id, purchase_order_id)` | `UNIQUE` | Removed — plain index; multiple bills per PO now possible at the persistence layer (current UI validation unchanged) |
| Gateway callback replay (`MakePaymentTrait`) | Unconditional update-in-place on a transaction_id/event_id match | Material-field + status-transition conflict check; conflicting replay rejected, logged, never applied |
| Payment receipt upload | Synchronous `Files::uploadLocalOrS3()` inside the retryable transaction | Staged before the transaction; durable `ExternalOperation` + queued job after commit |
| `idempotency_keys` retention | No expiry | `expires_at` (48h from completion), rows deleted by pruning |

## 11. Lifecycle

- **Token expiry/retention policy**: a completed row's cached `response` body carries `response_expires_at = completion + IdempotencyService::RETENTION_HOURS` (48 hours). This governs only the response body — see §12 for why the row itself is permanent.
- **Cleanup strategy**: `php artisan idempotency:prune` (scheduled daily at 03:10 in `Kernel.php`) clears expired `response` bodies and separately recovers abandoned `processing` rows (see next point) — it never deletes a completed row. `IdempotencyKeyLifecycleTest` proves both branches, that fresh/valid rows of either kind are left alone, and (end-to-end, via a real `handle()` call before and after a real prune run with time advanced past the retention window) that a post-prune replay still resolves to the original result.
- **How abandoned pending keys are recovered**: by construction, a `processing` row is created and marked `completed` inside **one** `DB::transaction()` — so under normal operation it is never actually visible to another request after a commit (either the transaction reaches `completed` and commits together, or it fails and the whole transaction, tracking row included, rolls back). A row genuinely stuck at `processing` therefore indicates an abnormal event rare enough to warrant a generous threshold (`PruneIdempotencyKeys::ABANDONED_PROCESSING_HOURS = 1`), but real enough that leaving it forever would permanently block that token from ever being retried (a fresh attempt with the same token hits the unique constraint, finds a non-`completed` row, and fails loudly via `IdempotencyService::handle()`'s defensive `RuntimeException` branch). Deleting an abandoned `processing` row is safe precisely because it never represented a completed financial document — recovering it for a future retry does not weaken the "a used token can never create a second document" guarantee, which applies only to `completed` rows.
- **Response serialization**: `IdempotencyKey.response` is a plain JSON column, cast to `array`. Every `$callback` across every call site returns a small, flat array of identifiers and status fields only (`subject_type`, `subject_id`, occasionally a `redirect_url`) — never a serialized model or raw request payload. `subject_type`/`subject_id` are mandatory (`IdempotencyService::handle()`'s docblock states this) precisely because they are what survives once `response` itself is pruned.
- **Sensitive data exclusion**: enforced by convention at every call site (documented in each `handle()` call's docblock/comment), not by a runtime filter — there is nothing sensitive (card numbers, tokens, full payloads) in any of the response shapes actually used in this codebase. Pruning the response body after 48 hours (§12) is an additional, defense-in-depth reduction of what's retained long-term, independent of that convention.
- **Resuming after a client-side timeout**: if the client disconnects mid-request, the server-side PHP process may or may not continue depending on `ignore_user_abort` (this app does not set it, so PHP's default abort-on-disconnect behavior applies) — but either way, an incomplete transaction never leaves a partial `idempotency_keys` row: an aborted script closes its DB connection, which triggers an implicit rollback of any still-open transaction. A client that retries afterward with the *same* token always finds either a clean `completed` row (exact-retry resolution) or nothing at all (safe to retry fresh) — never a stuck row from its own aborted attempt.
- **Concurrent pending requests**: a genuinely concurrent second request with the same token blocks on InnoDB's own duplicate-key row-level serialization for the `idempotency_keys` unique constraint until the first commits or rolls back (§2) — never a lost update, never a race window where both could proceed.

## 12. Second remediation pass: fail closed, and a permanent financial tombstone

A second review found the token mechanism itself still had gaps, both closed here:

### Fail closed on a missing/malformed token

`resolveToken()` previously minted a fallback UUID when no client-supplied token was present. That silently gave any caller that hadn't been wired for a token **zero** duplicate-submission protection, with no error, no log, nothing to signal the gap. Every Mechanism-B financial endpoint in this codebase (items 4, 7, 8, 9, 10, 11a) is already wired with a real token, so this fallback was never actually exercised by any of them in practice — but its mere existence meant a *future* un-wired call site would fail silently rather than loudly.

Now: `resolveToken()` throws `App\Exceptions\IdempotencyTokenRequiredException` if neither the `Idempotency-Key` header nor the `idempotency_token` field is present (`reason = 'missing'`), or if the supplied value fails validation (`reason = 'malformed'`) — length between 8 and 191 characters (matching the `idempotency_key` column width, so a token can never be silently truncated) and restricted to `[A-Za-z0-9._-]` (covers UUIDs and any reasonable client-generated token; rejects whitespace, path-traversal sequences, SQL/HTML-injection-shaped strings, and anything else that shouldn't round-trip through a header or a DB column unescaped). All 6 Mechanism-B controllers catch this exception and return a validation-style `Reply::error()` — **no financial record is created either way**, since the exception is thrown before `IdempotencyService::handle()`'s transaction ever opens.

Every operation that relies on a stable domain/source key instead (Mechanism A: order/estimate conversion, recurring-invoice occurrence) never calls `resolveToken()` at all and is entirely unaffected — fail-closed behavior is scoped to Mechanism-B call sites only, per this remediation's "preserve compatibility only where a stable domain/source key already guarantees idempotency" requirement. No legacy integration in this codebase currently calls a Mechanism-B endpoint without a token, so no stable-domain-key exemption was needed for any of them.

Company scope continues to come from `company()->id` (the authenticated session), never from client input, at every call site — unchanged by this pass. Operation scope continues to come from the literal `$scope` string argument each controller passes to `handle()` (e.g. `'invoice.store'`) — also never client-supplied.

### Permanent financial tombstone

Pruning previously **deleted** a completed row once its (then-named) `expires_at` passed. That was wrong for a financial idempotency key specifically: deleting the row releases the `UNIQUE(company_id, scope, idempotency_key)` constraint, meaning a replay of the same token after the retention window could create a **second** financial document under a token that had already been used — exactly the failure mode idempotency protection exists to prevent.

Now: a completed row's identity — `company_id, scope, idempotency_key, payload_fingerprint, subject_type, subject_id` — is **never deleted**. Only its `response` column (a non-essential, reconstructable cached payload — renamed-and-narrowed from `expires_at` to `response_expires_at` to make this scope explicit) is cleared once expired. `IdempotencyService::handle()`'s duplicate-key branch already handles a cleared response gracefully: if `$existing->response` is `null`, it reconstructs a minimal `['subject_type' => ..., 'subject_id' => ..., 'status' => 'success']` from the row's own permanent columns instead. Call sites that use a field the minimal response doesn't carry (e.g. `VendorCreditController`'s `redirect_url`) fall back to deriving it from `subject_id` (`route('vendor-credits.show', $response['subject_id'])`).

This means:
- **A replay after 48 hours still resolves to (or identifies) the original financial result** — proven by `IdempotencyKeyLifecycleTest::test_a_replay_after_prune_still_resolves_to_the_original_result_and_never_creates_a_duplicate`, which advances time past the retention window, runs the real `idempotency:prune` command, and replays the same token through the real `IdempotencyService::handle()`.
- **The same token can never create a second document in the same company/scope** — the unique constraint row is permanent, full stop.
- **Failed/rolled-back keys are still recovered safely** — unaffected by this change: a failed attempt's transaction (tracking row included) rolls back entirely, so there is never a "failed" tombstone to begin with, only ever a `completed` one or nothing.
- **Retention is defined separately for three different things** in the same table (`PruneIdempotencyKeys`' own docblock states this explicitly): completed tombstones (permanent), cached response payloads (48h), abandoned processing rows (1h, deletable — see §11).
- **No sensitive response content is retained unnecessarily** — the response body (already non-sensitive by convention, §11) is cleared entirely after 48h; only bare identifiers survive.
