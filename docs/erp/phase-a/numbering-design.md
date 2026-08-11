# Phase A — Sequence Architecture Design

**Status: current, reflects the final implementation.** All 6 in-scope document types (`invoice`, `credit_note`, `sales_order`, `purchase_order`, `purchase_bill`, `vendor_credit`) are fully migrated to `App\Services\DocumentNumberService` — see the "Rollout note" section below. One historical section further down (the original pre-Task-1 Invoice scoping decision) is explicitly marked SUPERSEDED where it appears, retained only for the reasoning trail, not as a description of current state. Company-scoped confirmed live: `document_sequences_identity_unique` on `(company_id, document_type, series)`. See `docs/erp/phase-a/final-report.md` for the phase-wide summary and `docs/erp/phase-a/numbering-audit.md` for the full call-site inventory.

**Estimate (a 7th document type, always out of scope for Phase A itself)** was subsequently migrated to this exact same `DocumentNumberService` architecture (`TYPE_ESTIMATE`) in **Phase A.1** — see `docs/erp/phase-a1/`. Note for anyone relying on this document's earlier characterization of Estimate: Phase A.1's own audit found and corrected a factual error in Phase A's original numbering-audit.md — `estimates.estimate_number` already had a company-scoped composite unique constraint (`estimates_estimate_number_company_id_unique`) predating Phase A entirely; it was never actually the global constraint Phase A's audit described. See `docs/erp/phase-a1/estimate-numbering-audit.md`'s "Headline correction" for the full detail.

## Sequence identity: `company_id` + `document_type` + `series`

**`fiscal_period`/branch/GST-registration dimensions are deliberately excluded from v1**, per this step's own instruction to confirm current business requirements before including them. Confirmed absent: `app/Helper/NumberFormat.php` has no financial-year logic at all (re-confirmed this pass — no method takes or uses a fiscal-year argument); no document table has a fiscal-year or branch column feeding into numbering; no multi-registration-per-company concept exists anywhere in this codebase (confirmed in Phase 0's product/GST research). Adding an unused dimension now would be exactly the "unused complexity" this step warns against — it can be added later as a genuinely additive migration (a new nullable-then-backfilled column plus a widened unique key) if a real requirement appears, without redesigning the table.

**`series` is kept**, at near-zero cost: a single `NOT NULL DEFAULT 'default'` string column, exercised by the service with only the default value in v1 (no UI to choose a different series exists or is added this phase). This mirrors the `document_item_key`-style sentinel-column pattern already used successfully in this repo's Phase 0/GST planning work — it buys schema-readiness for a future "multiple number books per company" requirement without any runtime behavior change today, and without the ambiguity a nullable column in a unique index would create (a lesson already learned the hard way in Phase 0 — see `purchase_vendor_items`' `document_item_key` precedent).

## `document_sequences` table

```
id, company_id (unsigned int, NOT NULL, FK -> companies.id),
document_type (string, NOT NULL - one of: invoice, credit_note, sales_order,
    purchase_order, purchase_bill, vendor_credit),
series (string, NOT NULL, default 'default'),
next_number (unsigned int, NOT NULL, default 1 - the NEXT number to allocate,
    not the last-allocated one, so a brand-new row with next_number=1 correctly
    allocates "1" on first use with no off-by-one special-casing),
created_at, updated_at
UNIQUE(company_id, document_type, series)
```

**Deliberately does NOT store `prefix`/`separator`/`padding`**, despite these appearing in this step's own "potential columns" list. These already exist, are already actively configured per-company, and are already read by the existing UI/PDF/display code in `invoice_settings` (invoice/credit_note/order/estimate) and `purchase_settings` (purchase_order/purchase_bill/vendor_credit) — duplicating them into `document_sequences` would create two sources of truth for the same formatting config with no way to keep them in sync, which is a worse defect than the one being fixed. `DocumentNumberService`'s formatting step reads prefix/separator/padding from the existing settings tables at format time; `document_sequences` stores only the numeric allocation state, which is the part that was actually missing.

## `App\Services\DocumentNumberService`

```php
final class DocumentNumberService
{
    // Maps a document type to where its legacy historical maximum can be found,
    // so a sequence row created lazily (a company/type combo not pre-seeded by
    // the Step 5 migration - e.g. a brand-new company) never starts below the
    // highest number that already exists for real. A genuinely new company with
    // no history correctly starts at 1 (no row found -> MAX is null -> next_number=1).
    private const LEGACY_SOURCES = [
        'invoice'        => ['table' => 'invoices',               'column' => 'original_invoice_number'],
        'credit_note'     => ['table' => 'credit_notes',            'column' => 'original_credit_note_number'],
        'sales_order'     => ['table' => 'orders',                  'column' => 'original_order_number'],
        'purchase_order'  => ['table' => 'purchase_orders',         'column' => 'purchase_order_number'],
        'purchase_bill'   => ['table' => 'purchase_bills',          'column' => 'purchase_bill_number'],
        'vendor_credit'   => ['table' => 'purchase_vendor_credits', 'column' => 'credit_note_no'],
    ];

    public function allocate(int $companyId, string $documentType, string $series = 'default'): DocumentNumberAllocation
    {
        $this->assertKnownDocumentType($documentType);

        return DB::transaction(function () use ($companyId, $documentType, $series) {
            $sequence = $this->lockSequenceRow($companyId, $documentType, $series);

            $number = (int) $sequence->next_number;
            if ($number < 1) {
                // Defensive - a row should never be able to reach 0/negative given
                // the unsigned column type and the default, but this converts a
                // theoretical integer-underflow/corruption scenario into a loud
                // failure instead of issuing an invalid document number.
                throw new InvalidSequenceStateException($documentType, $companyId, $number);
            }

            $sequence->next_number = $number + 1;
            $sequence->save();

            return new DocumentNumberAllocation($number, $this->format($companyId, $documentType, $number));
        });
    }

    private function lockSequenceRow(int $companyId, string $documentType, string $series): DocumentSequence
    {
        $sequence = DocumentSequence::query()
            ->where(['company_id' => $companyId, 'document_type' => $documentType, 'series' => $series])
            ->lockForUpdate()
            ->first();

        if ($sequence) {
            return $sequence;
        }

        // Row doesn't exist yet. MySQL has no single-statement "upsert AND lock"
        // primitive Laravel exposes cleanly, so: attempt a unique-key insert: if
        // it succeeds, we own a fresh row (no lock needed - our own uncommitted
        // insert already holds it within this transaction). If a CONCURRENT
        // request beat us to it, MySQL's unique index converts that into a
        // duplicate-key error - not a generic failure, a specific, expected one -
        // and the correct response is exactly one re-select+lock, never a retry
        // loop: by the time InnoDB reports a duplicate-key conflict on our INSERT,
        // the competing row is guaranteed already committed and visible (InnoDB
        // blocks our INSERT on their uncommitted row until they commit/rollback),
        // so the immediate re-select is guaranteed to find it.
        try {
            return DocumentSequence::create([
                'company_id' => $companyId,
                'document_type' => $documentType,
                'series' => $series,
                'next_number' => $this->resolveInitialNextNumber($companyId, $documentType),
            ]);
        } catch (QueryException $e) {
            if (!$this->isDuplicateKeyViolation($e)) {
                throw $e;
            }

            return DocumentSequence::query()
                ->where(['company_id' => $companyId, 'document_type' => $documentType, 'series' => $series])
                ->lockForUpdate()
                ->firstOrFail();
        }
    }

    private function resolveInitialNextNumber(int $companyId, string $documentType): int
    {
        $source = self::LEGACY_SOURCES[$documentType] ?? null;
        if ($source === null) {
            return 1;
        }

        // Includes soft-deleted rows deliberately (raw DB::table query, no
        // Eloquent SoftDeletes scope applied) - a soft-deleted document's number
        // must still count toward "the historical maximum," or a fresh sequence
        // could allocate a number that collides with a soft-deleted row still
        // physically present in the table.
        $max = DB::table($source['table'])
            ->where('company_id', $companyId)
            ->whereRaw("`{$source['column']}` REGEXP '^[0-9]+$'") // never trust a malformed value as numeric
            ->max(DB::raw("CAST(`{$source['column']}` AS UNSIGNED)"));

        return $max !== null ? ((int) $max) + 1 : 1;
    }

    private function format(int $companyId, string $documentType, int $number): string { /* reads prefix/separator/padding from invoice_settings or purchase_settings per $documentType, zero-pads $number - see "Formatting" below */ }
    private function assertKnownDocumentType(string $documentType): void { /* throws InvalidArgumentException listing valid types if not in LEGACY_SOURCES */ }
    private function isDuplicateKeyViolation(QueryException $e): bool { /* checks SQLSTATE 23000 + driver error code 1062 (MySQL/MariaDB duplicate entry) */ }
}
```

**Properties satisfied**:
- Transactional: the entire allocate-and-increment happens inside `DB::transaction()`, and callers are expected to call `allocate()` from *within* their own document-creation transaction (Laravel's transactions nest via savepoints, so this composes correctly — no separate "reserve then post" round trip).
- Row-level locking: `lockForUpdate()` on the read that matters; a second concurrent transaction blocks on that lock until the first commits, then sees the already-incremented `next_number` — no two callers can ever read the same value.
- Company-scoped: `company_id` is a mandatory, explicit constructor/method argument — never resolved implicitly from `company()`/session state, so it works identically from web requests, console commands, and queued jobs (exactly the gap that made `Invoice::lastInvoiceNumber()` unsafe from `PublicUrlController`/`AutoCreateRecurringInvoices` in Phase 0).
- No floating-point: every value is a PHP `int` / MySQL `unsigned int`; no division, no percentage math, anywhere in the allocation path.
- No integer underflow: `next_number` is an unsigned DB column (can't go negative at the storage layer) plus the explicit `< 1` guard above (catches application-level corruption before it produces a bad document number).
- Never reuses a posted number: `next_number` only ever increases (the `+1` write is the only mutation this service ever performs on the row); a cancelled/voided/soft-deleted document is never "returned" to the pool, matching the "never renumber, never reuse" mandatory rule.
- No silent reset: there is no method on this service that decreases `next_number`; the only way a sequence's value changes is a successful `allocate()` call.

### Formatting

`format()` returns the human-readable string (`INV#001`) separately from the raw integer (`1`) — `DocumentNumberAllocation` is a small immutable DTO carrying both, since call sites need the raw integer for the `original_*_number` column and the formatted string for the display column, exactly matching each document type's existing two-column shape (`invoice_number`/`original_invoice_number`, etc.). Padding/prefix/separator are read fresh from `invoice_settings`/`purchase_settings` at format time (not cached on the sequence row), so an admin changing the prefix mid-year affects only newly-formatted numbers, never rewrites history — consistent with "do not change visible numbering formats unless required" and "do not renumber historical documents."

### Deterministic formatting tests

Covered in Step 12: given a fixed `(number, prefix, separator, padding)` tuple, `format()` must always produce the same string, including the exact zero-padding behavior already used by `NumberFormat::invoice()` et al. (Phase A reuses the existing `NumberFormat` helper for the actual prefix+pad+separator string-building, rather than reimplementing it — `DocumentNumberService` is responsible for *allocating* the number safely, not for owning display formatting that already exists and works).

## Why not a generic unlimited retry loop

The only place concurrency can produce a *failure* (as opposed to correct blocking) in this design is the sequence-row-initialization race described above, and that failure mode is precisely characterized (a duplicate-key exception on one specific unique index) and resolved by exactly one deterministic follow-up action (re-select with a lock) — not a symptom that benefits from "try again a few times and hope." A generic retry wrapper around the whole `allocate()` call would risk silently retrying and masking a genuine, different failure (a real constraint violation on the *document* table itself, a deadlock unrelated to this specific race, etc.) — exactly the kind of unsafe automatic retry around a financial transaction this phase's rules prohibit.

## RETRY CONTRACT (Task 0 revision — supersedes the original bounded-retry design above for deadlocks specifically)

An earlier version of `DocumentNumberService::allocate()` wrapped its own `DB::transaction()` call in a bounded (5-attempt) retry loop catching `QueryException`, to survive the InnoDB deadlock (SQLSTATE 40001/1213) that a genuine multi-process concurrency test surfaced under heavy first-insert contention. That design was proven correct **only for the standalone case** (`allocate()` as the outermost transaction) — which is not how any real call site actually uses it.

**A second, purpose-built multi-process test** (`tests/Feature/DocumentNumberServiceNestedTransactionTest.php`), combined with reading Laravel's own framework source (`vendor/laravel/framework/.../Concerns/ManagesTransactions.php`), found that the internal retry loop was **silently inert exactly in the nested case** — the one every real call site uses (`OrderController::store()` already called `allocate()` nested inside its own `DB::transaction()`; every already-migrated Purchase controller and every Invoice call site being added in Task 1 does the same). Laravel's `handleTransactionException()` explicitly special-cases a deadlock caught while `$this->transactions > 1`: it cannot roll back to a savepoint (MySQL's own deadlock recovery already rolled back the *entire* physical transaction, not just the innermost savepoint), so it throws a distinct `Illuminate\Database\DeadlockException` — a bare `PDOException`, deliberately **not** a `QueryException` — specifically to force the failure "all the way out" to whoever owns the outermost transaction. `allocate()`'s `catch (QueryException $e)` could never catch that.

**Empirical confirmation** (not just framework-reading): with the internal retry temporarily removed, 2 of 5 runs of the real 8-process nested test hit a genuine `DeadlockException` under exactly this contention — and in both, the failing process's marker row was correctly absent (a full, clean rollback, zero silent partial commit) while the other 7 processes' numbers stayed distinct. With the fix below in place, 13/13 runs under identical contention succeeded 8/8, with the same deadlock now transparently recovered instead of failing.

**The fix — retry moved to whoever owns the outermost transaction:**
- `DocumentNumberService::allocate()` no longer retries anything. It performs one attempt, participating in whatever transaction is already open (or opening its own, harmlessly, if none is) — see the class docblock.
- A public `DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS = 5` constant exists for callers to pass as the second argument to *their own* `DB::transaction($closure, $attempts)` call — Laravel's native retry mechanism. Every already-migrated call site (`OrderController`, `CreditNoteController`, `PurchaseOrderController`, `PurchaseBillController`, `VendorCreditController`, `PurchaseVendorPaymentController`'s vendor-credit block) was updated to own its transaction this way; two of these (`CreditNoteController`, and the four Purchase controllers) previously had **no transaction wrapping at all** around their number allocation and document save — a second, related defect this same pass fixed, since without it a later save failure would permanently burn an already-committed sequence number.
- **Retry error codes** (what Laravel's native mechanism actually matches — `Illuminate\Database\ConcurrencyErrorDetector::causedByConcurrencyError()`): SQLSTATE 40001 by code, plus a fixed set of message substrings (`Deadlock found when trying to get lock`, `deadlock detected`, `Lock wait timeout exceeded; try restarting transaction`, and a few DB-specific variants). **Duplicate-key errors (23000/1062) are not in this list and are never retried by the native mechanism** — confirmed by a deterministic test (`DocumentNumberServiceRetryContractTest::test_duplicate_key_error_is_not_retried_by_the_caller_owned_mechanism`). That is why `lockSequenceRow()`'s own immediate re-select+lock (still inside the same, still-valid transaction/savepoint — a duplicate-key error does not invalidate the transaction the way a deadlock does) remains necessary and unchanged; it is not superseded by the caller's `$attempts`.
- **Backoff**: none. Laravel's native retry loop re-attempts immediately, with no sleep/backoff between attempts. Acceptable here because the contended critical section (lock, read, increment, save one row) is extremely short-lived, matching the existing "bounded, not generic" design intent; not a general-purpose retry policy.
- **Attempt logging**: none beyond Laravel's own connection events (`beganTransaction`/`committing`/`committed`/`rollingBack`, fired regardless of attempt count). No custom per-attempt counter or log line was added — not required for correctness, and inventing one was judged unnecessary scope for this phase. Anyone needing retry-attempt observability later can hook `DB::listen()` or a `TransactionBeginning`/`TransactionRolledBack` event listener without touching `DocumentNumberService` itself.
- **Final failure**: after the caller's `$attempts` are exhausted, Laravel performs a real rollback and re-throws the *original* exception unmodified (confirmed by reading `handleTransactionException()` — the final line is a bare `throw $e;`) — never swallowed, never replaced with a generic error.
- **Non-retryable exceptions execute exactly once**: proven deterministically (`DocumentNumberServiceRetryContractTest::test_non_retryable_exception_executes_exactly_once_and_fails_immediately`) using a synthetic non-database exception — Laravel's retry loop only continues when `causedByConcurrencyError()` matches; anything else (`InvalidArgumentException`, `InvalidSequenceStateException`, a validation failure, an unrelated `QueryException`) rolls back and re-throws on the first attempt.
- **No side effects in a retried transaction**: `allocate()`'s own transaction body only locks/reads/writes the `document_sequences` row — no email, notification, event, job dispatch, file write, or payment-gateway call. Every migrated controller places its own side effects (e.g. `OrderController::store()`'s `event(new NewOrderEvent(...))`) strictly *after* its `DB::transaction()` call returns, so a retried attempt can never cause one to fire twice — proven structurally (it isn't part of what gets re-executed) and confirmed by a dedicated test (`DocumentNumberServiceRetryContractTest::test_a_side_effect_placed_after_the_transaction_returns_cannot_fire_more_than_once_even_when_the_transaction_retried_internally`).

**Failed transactions do not consume sequence values** when `allocate()` is called from inside the same transaction as the document's own save (the now-enforced pattern above): a rollback undoes the `document_sequences` increment along with everything else in that same physical transaction/savepoint scope, proven directly by `DocumentNumberServiceNestedTransactionTest`'s marker-consistency assertions (a failed process's marker row and its would-be sequence increment are both absent, never one without the other).

## Rollout note (relates to Step 6 and Task 1) — final result

This design is generic across all 6 in-scope document types (`invoice`, `credit_note`, `sales_order`, `purchase_order`, `purchase_bill`, `vendor_credit`) — the same service, same table, same locking behavior for all of them. **All 6 are now fully integrated.** `invoice` was initially deferred (see the original scoping rationale preserved below) and completed as Task 1 of this phase's revised plan — see `docs/erp/phase-a/numbering-audit.md`'s "Task 1 completion update" for the full, corrected 10-call-site list (8 fixed, 1 left alone as an edit path matching existing precedent, 1 confirmed dead code) and the `InvoiceObserver` interaction discovered while implementing it. Every Invoice call site follows the same pattern already proven for the other five: `allocate()` called from inside a caller-owned `DB::transaction($closure, DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS)`, per the RETRY CONTRACT section above. Tests: `tests/Feature/InvoiceNumberingIntegrationTest.php` (manual-override preservation) and `tests/Feature/InvoiceNumberingConcurrencyTest.php` (real 8-process concurrency proof against the actual controller pattern, going through the live `InvoiceObserver`, not a bypassed path).

**Fully migrated, every real creation call site found and fixed** (verified via `new X(`/`X::create(` sweeps across `app/` and `Modules/`, not just the call sites already known from Phase 0/the numbering audit — this exhaustive re-check is what caught the one hidden call site below):

| Document type | Call sites found | Fixed |
|---|---|---|
| `sales_order` | 1 (`OrderController::store()`) — `ProductController::cart()`'s `Order::lastOrderNumber()+1` is a display-only preview on the client-portal cart page, never followed by an `Order` save | 1/1 |
| `credit_note` | 2 (`CreditNoteController::store()`, `OrderController::createCreditNote()`) | 2/2 |
| `purchase_order` | 1 (`PurchaseOrderController::store()`) | 1/1 |
| `purchase_bill` | 1 (`PurchaseBillController::store()`) | 1/1 |
| `vendor_credit` | **3** (`VendorCreditController::store()`, and a genuinely hidden third site: `PurchaseVendorPaymentController`'s excess-payment auto-credit-note creation, which had its own independent, more fragile generator — `$vendorCredit->latest()->first()->credit_note_no + 1`, raw PHP arithmetic on a varchar column that can legitimately contain a formatted string, not a bare integer) | 3/3 |

Each fix runs the safe, row-locked allocator inside the document's own creation flow (`sales_order`/`credit_note`'s two varchar-column types via string comparison against the formatted suggestion — preserving manual override, per the pattern documented on `OrderController::resolveOrderNumber()`; `purchase_order`/`purchase_bill`'s int-column types via numeric comparison; `vendor_credit`'s single server-driven auto-creation site needs no comparison at all, since there's no user input to reconcile). `Update()` methods that also allow editing an already-assigned number (found for `purchase_order`/`purchase_bill`, matching the same pattern Estimate uses) were deliberately left untouched — editing an existing number's value is a different, pre-existing capability from allocating a new one, and any future collision there is still caught by the new company-scoped unique constraint regardless.

> **SUPERSEDED — kept for historical context only.** The paragraph and numbered plan immediately below were written *before* Task 1 (see the "Rollout note" text above this section, and `numbering-audit.md`'s "Task 1 completion update"). Invoice numbering **is fully migrated** as of Task 1 — every call site listed below as "proposed" was actually fixed, using exactly this sequence as the implementation order. This section is retained only to show the original scoping reasoning that led to Invoice being split into its own follow-up task rather than attempted in the same pass as the other five document types; it does not describe the current state. For the current, final state, see the "Rollout note" text above and `numbering-audit.md`.

**`invoice` was not integrated in the original Step 6 pass — a deliberate scoping decision, not an oversight** (historical: this is why it became Task 1, completed later in this same phase). Confirmed **9+ real call sites** across 6 files (`InvoiceController.php` ×2, `OrderController.php` ×2 plus `MakeOrderInvoiceTrait.php`, `EstimateController.php`, `RecurringInvoiceController.php` ×2, `PublicUrlController.php`, `AutoCreateRecurringInvoices.php`) — genuinely larger and more cross-cutting than the other five combined, since Invoice is the *target* of several other document types' conversion flows (Order completion, Estimate acceptance, Recurring Invoice generation), not just its own create form. Attempting all 9+ call sites in the same pass as the other five risked exactly the "partially migrated shared service with hidden legacy call sites" outcome this step's own instructions warn against, if any were missed or rushed. Per this step's explicit "stop after documenting the audit and propose a reviewed implementation sequence" allowance:

**Proposed Invoice migration sequence** (historical — this became Task 1 and was completed; see `numbering-audit.md`'s "Task 1 completion update" for the actual, final 10-call-site list):
1. `InvoiceController::store()` (the primary create path) — same string-comparison pattern as `sales_order`/`credit_note`.
2. `InvoiceController::update()` and the duplicated logic at `:1414` — confirm whether these need the same treatment or are edit-only (matching the `purchase_order`/`purchase_bill` update() precedent of leaving edits alone).
3. `MakeOrderInvoiceTrait.php:50` and `OrderController.php:712,811` (the order-completion cascade's own, separate invoice-creation code — note this is also Step 8's atomicity target, so this call site is best fixed together with its transaction-boundary fix, not in isolation).
4. `EstimateController.php:747` (Estimate acceptance → Invoice).
5. `RecurringInvoiceController.php:91,226` and `AutoCreateRecurringInvoices.php:136` (the latter already correctly passes `company_id` today — migrating it to the new service should preserve that, not regress it to session-implicit resolution).
6. `PublicUrlController.php:285` (already fixed for tenant-isolation in Phase 0 — migrating to the new service closes the *concurrency* gap on top of the *tenant-isolation* gap Phase 0 already closed there).

Invoice's existing `UNIQUE(invoice_number, company_id)` constraint (added in Phase 0) already converted a same-company race into a loud DB error rather than silent duplication *before* Task 1 — this was, at the time, the justification for why leaving it unmigrated a little longer was an acceptable interim state, not a justification for leaving it unmigrated permanently. It is fully migrated now.
