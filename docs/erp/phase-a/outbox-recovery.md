# Phase A — Outbox-Recovery Correction

Branch: `feature/erp-phase-a-posting-safety`. A focused, final correction made before Phase A's commit, triggered by a source review finding a genuine gap in the `external_operations` outbox described in `posting-audit.md`'s Task 4 remediation addendum and `final-report.md` §7/§17.6. Read those first for the outbox's own design (this document assumes it); this document covers only the recovery layer added on top of it.

**Status: current, twice-remediated.** The design below (lifecycle, concurrency-safe claim, backoff, exhaustion) reflects the implemented state after a second review found and fixed a real race in the exhaustion transition itself — see "Correction: succeeded is terminal under concurrency" below. Read that section alongside "Terminal failure" and "Concurrency safety" - they describe the same, current, corrected mechanism from different angles, not two different designs.

## The gap this closes

**Durable tracking and automatic recovery are two different guarantees, and Phase A only ever built the first one.** Every one of the outbox's four operation types (`purchase_order_item_image_upload`, `payment_receipt_upload`, `invoice_quickbooks_sync`, `invoice_calendar_sync`) writes an `external_operations` row inside the same transaction as the financial/business document it belongs to, then dispatches the matching job with `->onConnection('database')->afterCommit()` immediately after that transaction commits. That gives durable **tracking**: the row survives a crash, and it's queryable. It does not, by itself, give automatic **recovery**: the row's own durability and the job's actual dispatch are two separate writes, and if the PHP process dies in the gap between the transaction committing and the `afterCommit` callback actually pushing a row onto the `jobs` table, the `external_operations` row is left at `status='pending'` with zero queue attempts, and nothing was ever built to notice it. The scheduled `queue:work database --tries=3 --stop-when-empty` (`Kernel.php`) can only process rows that already exist in `jobs` — it has no way to discover a `jobs` row that was never created in the first place. That row would have sat there, orphaned, forever.

This correction adds exactly the missing piece: `App\Console\Commands\RecoverExternalOperations`, scheduled every 5 minutes, which finds `external_operations` rows that look abandoned and safely re-dispatches the correct job for each one.

## Lifecycle

```
pending / failed, recovery_attempts < 5, available_at in the past, unlocked (or lock stale)
   │
   │  claimAndDispatch(): one atomic conditional UPDATE (see "Concurrency safety" below)
   ▼
[claimed: locked_at/locked_by set, recovery_attempts += 1, available_at pushed out by backoff]
   │
   ▼
job dispatched — fresh $tries=3 at the queue level, exactly the normal dispatch path
   │
   │  lock released only now that dispatch() has returned (NOT before - see
   │  claimAndDispatch()'s own docblock; a crash before this line leaves the
   │  lock in place, self-healing via the stale-claim window below)
   ▼
[unlocked]
   │
   ├─→ succeeded (the job's own handle())            → never touched by recovery again
   ├─→ pending/failed again (job's own failed() hook,  → eligible for another recovery pass
   │    or the process running the job also died)         once the new available_at arrives
   └─→ (crash again, no queue row persisted)          → same as the original gap - still
                                                          `pending`, still recoverable

pending/failed with recovery_attempts >= 5 AND not currently under an active
(non-stale) claim (both re-checked at write time, per-row, every run, before
any claim/dispatch - see "Correction: succeeded is terminal under
concurrency" below)
   ▼
exhausted — terminal, logged (Log::critical) exactly once, never claimed or
            dispatched again; still fully queryable
            (WHERE status = 'exhausted') for manual intervention
```

`succeeded` and `exhausted` are the only two states recovery never revisits — by construction of the candidate query (`status IN ('pending','failed')` only), not by a runtime check that could be bypassed.

## Concurrency safety: a database-backed claim, not `withoutOverlapping()` or a cache lock

Every claim is a **single atomic conditional `UPDATE`**:

```sql
UPDATE external_operations
SET locked_at = ?, locked_by = ?, recovery_attempts = recovery_attempts + 1,
    available_at = CASE recovery_attempts WHEN 0 THEN ... WHEN 1 THEN ... ... END,
    updated_at = ?
WHERE id = ?
  AND status IN ('pending','failed')
  AND recovery_attempts < 5
  AND (available_at IS NULL OR available_at <= ?)
  AND (locked_at IS NULL OR locked_at <= ?)
```

Only the process whose `UPDATE` actually matched the row — checked via the driver-reported affected-row count, not a prior `SELECT` — proceeds to dispatch it. Two recovery processes racing for the same row: MySQL/InnoDB serializes concurrent `UPDATE`s against the same row at the storage-engine level, so at most one can win; the loser's `WHERE` clause simply no longer matches (`locked_at` is now recent) by the time its `UPDATE` runs, so it affects 0 rows and moves on — never an error, never a second dispatch. This holds across separate PHP processes and separate machines, which is exactly why it was chosen over the two explicitly-disallowed alternatives:

- **`withoutOverlapping()`** is a single-server, cache-backed scheduler guard — it stops two *scheduled ticks* from running the command concurrently on the *same* machine, but says nothing about two *separate* invocations (a manual run plus a scheduled one, or two app servers each running their own scheduler) racing for the same row. It is still applied in `Kernel.php` as a resource-usage courtesy (so a slow run doesn't pile up), but it is explicitly **not** what makes claiming safe.
- **A cache lock** would only be as durable and cross-process-safe as whatever cache store is configured — not guaranteed to be a real distributed lock provider in every environment this app runs in.

Proven under real concurrency (not simulated) by `tests/Feature/ExternalOperationRecoveryConcurrencyTest.php`, which spawns 8 genuinely separate OS processes (`tests/Support/recover_external_operations_process.php`, each with its own DB connection) racing for the same row.

**Stale-claim recovery**: a lock older than `RecoverExternalOperations::STALE_CLAIM_MINUTES` (10) is treated as abandoned — the recovery process that took it presumably crashed too — and becomes claimable again. A crash during recovery itself therefore cannot permanently strand a row either.

## Grace period: why a brand-new row isn't immediately recoverable

Every creation point (`PaymentController::store()`, `PurchaseOrderObserver`'s item-image staging, `InvoiceObserver::dispatchExternalSyncJobs()` for both calendar and QuickBooks sync, including the QuickBooks reset-to-pending-on-update branch) sets `available_at = now()->addMinutes(ExternalOperation::RECOVERY_GRACE_MINUTES)` (2 minutes) at the moment the row is created or reset. Under normal (non-crash) operation, the `afterCommit` dispatch happens milliseconds after the row commits — without this grace period, a recovery sweep landing in that same narrow window could "steal" a dispatch that was already legitimately about to happen, producing a harmless-but-confusing duplicate job execution. Two minutes is a generous margin against that, confirmed by `ExternalOperationRecoveryTest::test_an_operation_not_yet_past_its_grace_period_is_left_alone`.

## Backoff

After each recovery dispatch, `available_at` is pushed out by `RecoverExternalOperations::BACKOFF_MINUTES[recovery_attempts]` — `[5, 15, 30, 60, 120]` minutes, one entry per attempt. This window is deliberately always longer than the dispatched job's own internal retry window (`$tries=3`, `backoff=[10,60,300]` seconds, ~6 minutes worst case), so recovery never redispatches while the job's own queue-level retries are still legitimately in progress.

## Terminal failure: `exhausted`

`status` gained a fourth value (migration `2026_08_11_150001`): `exhausted`. Once `recovery_attempts` reaches `MAX_RECOVERY_ATTEMPTS` (5) without the row ever reaching `succeeded`, the *next* command run marks it `exhausted` — before considering any claim — and logs `Log::critical(...)` once, with the operation id. This is a distinct, permanent, operator-queryable state (`WHERE status = 'exhausted'`) deliberately separate from `failed` (which the job's own `failed()` hook still sets after its own three tries are exhausted, and which recovery *will* still retry, up to the cap) — "terminal failures remain operationally visible" means exactly this: a simple status query finds every operation that needs a human, with no need to cross-reference `recovery_attempts` against a constant.

This transition is itself a **per-row atomic conditional `UPDATE`**, exactly like the claim (see the correction immediately below) — not a bulk update trusting an earlier `SELECT`.

## Correction: succeeded is terminal under concurrency

A second review, after the design above was first implemented, found `markExhausted()` itself had the same class of defect the claim mechanism was built to avoid. The original implementation:

```php
$ids = DB::table('external_operations')->whereIn('status', [...])->where('recovery_attempts', '>=', 5)->pluck('id');
DB::table('external_operations')->whereIn('id', $ids)->update(['status' => 'exhausted', ...]); // no re-check
```

SELECTed candidate ids, then ran **one bulk `UPDATE ... WHERE id IN (ids)`** with no re-check of status (or of anything else) at write time. If a queue worker completed one of those exact operations — genuinely, legitimately transitioning it `pending → succeeded` — in the gap between that `SELECT` and the bulk `UPDATE`, the bulk update would blindly overwrite the fresh `succeeded` status with `exhausted`, misreporting a successful operation as a permanent failure. `recovery_attempts` reaching the cap takes real elapsed time (multiple backoff cycles spanning at least `5+15+30+60` = 110 minutes before the 5th attempt), so this was not a theoretical microsecond race — a dispatched job legitimately completing somewhere in that window, right as a scheduled sweep also happened to run, was entirely plausible.

**Fixed the same way `claimAndDispatch()` already claims**: `markExhausted()` now performs one atomic conditional `UPDATE` **per candidate row**, re-checking at write time that the row is still `pending`/`failed`, still has `recovery_attempts >= MAX_RECOVERY_ATTEMPTS`, and is **not currently protected by an active (non-stale) claim** — a row another process is mid-way through claiming/dispatching right now still represents a live, possibly-about-to-succeed attempt and must not be exhausted out from under it. A row is only counted and logged as exhausted if *this* call's `UPDATE` actually affected it (`affected === 1`); a row that resolved to `succeeded`, got claimed, or was already exhausted by a concurrent process in the meantime simply no longer matches the `WHERE` clause, affects 0 rows, and is silently skipped — no overwrite, no log, no double transition. Two concurrent recovery processes racing to exhaust the *same* row: only one `UPDATE` can match (MySQL/InnoDB serializes concurrent `UPDATE`s against the same row), so at most one `Log::critical()` is ever emitted for it, from at most one process — closing the "concurrent recovery commands must not produce duplicate terminal-transition logs" requirement by the same mechanism, not a separate one.

**Proof, both deterministic and real-concurrency:**
- `ExternalOperationRecoveryTest::test_a_succeeded_operation_at_the_exhaustion_cap_is_never_overwritten_to_exhausted` — a row already `succeeded` (which also happens to satisfy every other exhaustion condition) is left untouched, no log emitted.
- `ExternalOperationRecoveryTest::test_a_row_under_an_active_claim_at_the_exhaustion_cap_is_not_exhausted_out_from_under_it` — the "not currently claimed" condition specifically.
- `ExternalOperationRecoveryTest::test_exhaustion_logs_exactly_once_per_row_actually_transitioned` — no double-logging, no re-logging an already-exhausted row.
- `ExternalOperationRecoveryConcurrencyTest::test_a_row_that_succeeds_mid_sweep_is_never_overwritten_to_exhausted` — the real proof. A genuine second OS process holds an actual InnoDB row lock (`SELECT ... FOR UPDATE`) on the target row, signals readiness, and only then transitions it to `succeeded` and commits; the recovery sweep's own `UPDATE` against that exact row blocks on the real row lock until that commit, and MySQL/InnoDB re-evaluates the waiting `UPDATE`'s `WHERE` clause against the now-current committed data once unblocked — which is precisely the property a per-row conditional update needs and a stale bulk update lacks. A timing-based (sleep-and-hope) version of this test was tried first and rejected: the SELECT-to-bulk-UPDATE gap in the *original* buggy code was too narrow (a single extra query, not a loop) to land a separate process's write inside reliably in either direction, proving nothing. The lock-based version was confirmed, during development, to fail reliably against the original bulk-update code and pass reliably against the fix.

**Lock-release timing correction, same review**: `claimAndDispatch()`'s comment previously said the claim lock was "released immediately after a successful dispatch call," but the code actually released it *before* calling `dispatchJobFor()`. Corrected by moving the release to *after* `dispatchJobFor()` returns, so "locked" now means "this attempt, including the dispatch step itself, has not yet been confirmed complete" — a crash at any point up to and including mid-dispatch leaves the lock in place rather than clearing it early, self-healing via the same stale-claim window (10 minutes) either way. `recovery_attempts`/`available_at` are committed by the claim `UPDATE` regardless of where a crash happens afterward, so this does not change the "Known limitation" below, only which specific window the lock itself is a visible breadcrumb for.

## What recovery never does

- **Never redispatches a `succeeded` or `exhausted` row.** Enforced by the candidate query's own `status IN ('pending','failed')` filter, not a secondary check.
- **Never re-implements or overrides a job's own business-level idempotency protections.** It only ever calls the exact same `SomeJob::dispatch(...)` the normal path calls. Every one of the four jobs already treats a duplicate/retried invocation as a safe no-op (`status === STATUS_SUCCEEDED` short-circuit at the top of `handle()`, plus a belt-and-braces existing-row check for the two upload jobs) — recovery relies on that unchanged behavior rather than adding a second, parallel guard that could drift from it.
- **Never determines ownership from anything but the row's own `company_id`.** Recovery runs outside any request/authenticated-company context (a scheduled console command), so every query is deliberately unscoped (`DB::table('external_operations')`, not a company-scoped Eloquent query) — the same, already-established pattern the four jobs themselves use (`Payment::withoutGlobalScopes()->find(...)`, etc.). Tenant separation comes from each row already carrying its own correct `company_id`/`subject_id` at creation time, never re-derived or assumed by recovery. Proven for a mixed, multi-company batch by `ExternalOperationRecoveryTest::test_operations_from_two_different_companies_are_each_recovered_independently_and_correctly` (down to asserting the *exact* constructor argument each dispatched job carried) and `::test_a_mixed_batch_across_companies_claims_each_row_independently`.
- **Never touches `company_id`, `subject_type`, or `subject_id`.** Only `status`, `locked_at`, `locked_by`, `recovery_attempts`, and `available_at` are ever written by this command.

## Known limitation

The claim (one atomic `UPDATE`) and the subsequent `dispatch()` call are two separate steps, not one transaction — they can't be combined, since the claim intentionally commits immediately (that's what makes it a real, visible-to-other-processes claim) while `dispatch()` is a separate, non-transactional queue write. If the recovery process crashes in the narrow window between the claim committing and `dispatch()` actually running (or during `dispatch()` itself), that attempt is consumed (`recovery_attempts` incremented, backoff applied) without the job ever having had a chance to run. This is a known, accepted, and documented trade-off: the alternative failure mode — an operation that can never be marked `exhausted` because recovery never advances it — is worse. In practice this window is a single, effectively instantaneous PHP method call; the same category of risk already exists, unaddressed, in the *normal* dispatch path's own gap (the one this entire correction was built to backstop), just narrower. The lock-release timing correction above does not change this trade-off - it only ensures the lock itself stays a visible, self-healing breadcrumb (via the stale-claim window) for the same window, rather than being cleared before the risk has actually passed.

## Files

- `database/migrations/2026_08_11_150001_add_recovery_fields_to_external_operations_table.php` — `available_at`, `locked_at`, `locked_by`, `recovery_attempts` columns; widens `status` to include `exhausted`; adds `external_operations_recovery_scan_index` on `(status, available_at)`.
- `app/Models/ExternalOperation.php` — `STATUS_EXHAUSTED`, `RECOVERY_GRACE_MINUTES` constants; `available_at`/`locked_at` datetime casts.
- `app/Console/Commands/RecoverExternalOperations.php` — the command itself (`external-operations:recover`); `markExhausted()` and the lock-release timing in `claimAndDispatch()` both corrected per the review above.
- `app/Console/Kernel.php` — scheduled `->everyFiveMinutes()->withoutOverlapping()` (the latter a resource-usage courtesy only, per "Concurrency safety" above).
- `app/Http/Controllers/PaymentController.php`, `Modules/Purchase/Observers/PurchaseOrderObserver.php`, `app/Observers/InvoiceObserver.php` — each creation/reset call site now sets the initial `available_at` grace period.
- `tests/Feature/ExternalOperationRecoveryTest.php` — orphan recovery, grace period, succeeded/exhausted skip, backoff widening, stale-claim reclaim, terminal-failure visibility, tenant scoping, and (added in the review above) succeeded-at-cap protection, active-claim protection, exhaustion logging dedupe (15 tests).
- `tests/Feature/ExternalOperationRecoveryConcurrencyTest.php` + `tests/Support/recover_external_operations_process.php` — real multi-process claim-concurrency proof (2 tests); plus (added in the review above) `tests/Support/lock_and_succeed_external_operation_process.php` — real, lock-synchronized proof that a mid-sweep success is never overwritten by exhaustion (1 test).
