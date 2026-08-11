<?php

namespace App\Console\Commands;

use App\Jobs\SyncInvoiceCalendarJob;
use App\Jobs\SyncInvoiceQuickBooksJob;
use App\Jobs\UploadPaymentReceiptJob;
use App\Models\ExternalOperation;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Purchase\Jobs\UploadPurchaseOrderItemImageJob;

/**
 * Phase A outbox-recovery correction (docs/erp/phase-a/outbox-recovery.md).
 *
 * Gap this closes: every durable external_operations row is written inside
 * the same transaction as the financial/business document it belongs to,
 * and its queue job is dispatched with ->afterCommit() immediately after
 * that transaction commits (App\Jobs\UploadPaymentReceiptJob,
 * SyncInvoiceCalendarJob, SyncInvoiceQuickBooksJob, Modules\Purchase\Jobs\
 * UploadPurchaseOrderItemImageJob). Those are two separate writes - if the
 * PHP process dies in the gap between the transaction committing and the
 * afterCommit callback actually pushing a row onto the `jobs` table, the
 * external_operations row is durably 'pending' with zero queue attempts,
 * but nothing will ever look at it again: the scheduled
 * `queue:work database --tries=3 --stop-when-empty` (Kernel.php) can only
 * process rows that already exist in `jobs` - it has no way to notice a
 * `jobs` row that was never created in the first place. This command is
 * that missing backstop: it periodically finds `external_operations` rows
 * that look abandoned and re-dispatches the correct job for each one.
 *
 * CONCURRENCY-SAFE CLAIM (requirement: database-backed, not
 * withoutOverlapping()/cache locks): every claim is a single atomic
 * conditional UPDATE - `WHERE id = ? AND <all eligibility conditions>` -
 * and only the process whose UPDATE actually matched the row (checked via
 * the affected-row count) proceeds to dispatch it. Two recovery processes
 * racing for the same row: at most one UPDATE can match, because MySQL/
 * InnoDB serializes concurrent UPDATEs against the same row - the loser's
 * WHERE clause simply no longer matches (locked_at is now recent) by the
 * time its UPDATE runs, so it affects 0 rows and moves on. This holds
 * across separate PHP processes and separate machines, unlike
 * withoutOverlapping() (single-server, relies on one cache store) or an
 * explicit cache lock (only as durable as the cache backend, and this app's
 * default cache driver is not guaranteed to be a real distributed lock
 * provider in every environment).
 *
 * LIFECYCLE:
 *   pending/failed, recovery_attempts < MAX_RECOVERY_ATTEMPTS, available_at
 *   in the past, not locked (or lock is stale)
 *     -> [claimed: one atomic UPDATE sets locked_at/locked_by, increments
 *        recovery_attempts, and pushes available_at out by backoff]
 *     -> job dispatched (fresh $tries=3 at the queue level)
 *     -> [lock released only now that dispatch() has returned - see
 *        claimAndDispatch()'s own docblock for why the ordering matters]
 *     -> succeeded (job's own handle()) - never touched again
 *        OR pending/failed again (job's own failed() hook, or the process
 *        running the job died too) - eligible for another recovery pass
 *        once its new available_at arrives
 *   pending/failed with recovery_attempts >= MAX_RECOVERY_ATTEMPTS, not
 *   currently under an active (non-stale) claim
 *     -> exhausted (terminal - logged, never touched again, until a human
 *        intervenes; see markExhausted() - this transition is itself one
 *        atomic conditional UPDATE per row, re-checked at write time, so a
 *        row that reaches 'succeeded' first is never overwritten)
 *   succeeded / exhausted
 *     -> never selected as a candidate again, by construction of the
 *        candidate query below (status IN ('pending','failed') only)
 *
 * GRACE PERIOD: every creation (and invoice-quickbooks-sync's reset-to-
 * pending on update) sets `available_at = now()->addMinutes(RECOVERY_
 * GRACE_MINUTES)` - see ExternalOperation::RECOVERY_GRACE_MINUTES. Without
 * this, a recovery sweep running in the same second as a completely normal,
 * still-succeeding afterCommit dispatch could "steal" that legitimate
 * dispatch and produce a harmless-but-confusing duplicate job execution.
 *
 * BACKOFF: after each recovery dispatch, available_at is pushed out by
 * BACKOFF_MINUTES[recovery_attempts] (5, 15, 30, 60, 120 minutes) - always
 * comfortably longer than the dispatched job's own internal retry window
 * ($tries=3, backoff=[10s,60s,300s], ~6 minutes worst case), so recovery
 * never redispatches while the job's own queue-level retries are still
 * legitimately in progress.
 *
 * IDEMPOTENCY: this command never re-implements or overrides any job's own
 * business-level idempotency checks - it only ever calls the same
 * `SomeJob::dispatch(...)` used by the normal path. Every one of the four
 * jobs already treats a duplicate/retried invocation as a safe no-op
 * (status===STATUS_SUCCEEDED short-circuit, plus a belt-and-braces
 * existing-row check for the two upload jobs) - recovery relies on that
 * unchanged behavior rather than adding a second, parallel guard.
 */
class RecoverExternalOperations extends Command
{
    protected $signature = 'external-operations:recover {--limit=200 : Maximum number of operations to consider in one run}';

    protected $description = 'Re-dispatch external_operations rows whose queue job was never persisted (process died after commit, before dispatch) or whose job has since failed - concurrency-safe, backed by a database claim, never touches an already-succeeded or already-exhausted row';

    public const MAX_RECOVERY_ATTEMPTS = 5;

    public const STALE_CLAIM_MINUTES = 10;

    /** Indexed by the row's recovery_attempts value BEFORE this claim increments it. */
    public const BACKOFF_MINUTES = [5, 15, 30, 60, 120];

    private const RECOVERABLE_STATUSES = [ExternalOperation::STATUS_PENDING, ExternalOperation::STATUS_FAILED];

    public function handle(): int
    {
        $now = Carbon::now();
        $token = (string) Str::uuid();

        $exhausted = $this->markExhausted($now);

        if ($exhausted > 0) {
            $this->warn("Marked {$exhausted} operation(s) exhausted (reached " . self::MAX_RECOVERY_ATTEMPTS . ' recovery attempts without succeeding) - see log for detail.');
        }

        $limit = max(1, (int) $this->option('limit'));

        $candidates = DB::table('external_operations')
            ->select(['id'])
            ->whereIn('status', self::RECOVERABLE_STATUSES)
            ->where('recovery_attempts', '<', self::MAX_RECOVERY_ATTEMPTS)
            ->where(function ($q) use ($now) {
                $q->whereNull('available_at')->orWhere('available_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('locked_at')->orWhere('locked_at', '<=', $now->copy()->subMinutes(self::STALE_CLAIM_MINUTES));
            })
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $dispatched = 0;
        $lostRace = 0;

        foreach ($candidates as $id) {
            if ($this->claimAndDispatch((int) $id, $token, $now)) {
                $dispatched++;
            } else {
                $lostRace++;
            }
        }

        $this->info("external-operations:recover complete. Exhausted: {$exhausted}. Claimed and dispatched: {$dispatched}. Lost the claim race or no longer eligible: {$lostRace}.");

        return self::SUCCESS;
    }

    /**
     * Terminal transition - runs first, before any claim/dispatch, so a row
     * that already hit the cap on a previous run is swept into 'exhausted'
     * (and logged) rather than silently re-entering the candidate query
     * below every single run forever with no operator-visible signal.
     *
     * CORRECTED (was: SELECT candidate ids, then one bulk `UPDATE ... WHERE
     * id IN (...)`). That bulk update trusted the SELECT's snapshot with no
     * re-check at write time - a queue worker could mark one of those exact
     * rows 'succeeded' in the gap between the SELECT and the UPDATE (a
     * dispatched job from an earlier attempt finally completing, entirely
     * plausible given recovery_attempts only reaches the cap after several
     * backoff cycles - real elapsed time, not a narrow instant), and the
     * bulk update would then blindly overwrite that genuine success with
     * 'exhausted'. Fixed the same way claimAndDispatch() already claims:
     * one atomic conditional UPDATE PER ROW, re-checking every eligibility
     * condition (status, recovery_attempts, "not under an active claim") at
     * write time, never trusting the earlier SELECT. A row is counted/
     * logged as exhausted if and only if THIS call's UPDATE actually
     * affected it (affected === 1) - a row that resolved to 'succeeded',
     * got claimed, or was already exhausted by a concurrent recovery
     * process in the meantime simply no longer matches the WHERE clause,
     * affects 0 rows, and is silently skipped: no overwrite, no log, no
     * double transition. Two concurrent recovery processes racing to
     * exhaust the SAME row: only one UPDATE can match (MySQL/InnoDB
     * serializes concurrent UPDATEs against the same row), so at most one
     * Log::critical() is ever emitted for it, from at most one process.
     */
    private function markExhausted(Carbon $now): int
    {
        $staleBefore = $now->copy()->subMinutes(self::STALE_CLAIM_MINUTES);

        $candidateIds = DB::table('external_operations')
            ->select(['id'])
            ->whereIn('status', self::RECOVERABLE_STATUSES)
            ->where('recovery_attempts', '>=', self::MAX_RECOVERY_ATTEMPTS)
            ->orderBy('id')
            ->pluck('id');

        $exhaustedCount = 0;

        foreach ($candidateIds as $id) {
            $affected = DB::table('external_operations')
                ->where('id', $id)
                ->whereIn('status', self::RECOVERABLE_STATUSES)
                ->where('recovery_attempts', '>=', self::MAX_RECOVERY_ATTEMPTS)
                // Not protected by a current, still-active claim - a row a
                // concurrent process is mid-way through claiming/dispatching
                // right now (locked_at recent, not yet stale) still
                // represents a live, possibly-about-to-succeed attempt and
                // must not be exhausted out from under it.
                ->where(function ($q) use ($staleBefore) {
                    $q->whereNull('locked_at')->orWhere('locked_at', '<=', $staleBefore);
                })
                ->update([
                    'status' => ExternalOperation::STATUS_EXHAUSTED,
                    'locked_at' => null,
                    'locked_by' => null,
                    'updated_at' => $now,
                ]);

            if ($affected !== 1) {
                // Lost the race - the row succeeded, got claimed, or was
                // already exhausted by another process between the
                // candidate SELECT above and this UPDATE. Not an error;
                // never overwrite whatever it actually resolved to, and
                // never log a transition that did not happen.
                continue;
            }

            $exhaustedCount++;

            Log::critical(sprintf(
                'external_operations #%d exhausted %d recovery attempt(s) without ever succeeding - now terminal, requires manual intervention.',
                $id,
                self::MAX_RECOVERY_ATTEMPTS
            ));
        }

        return $exhaustedCount;
    }

    /**
     * Single atomic conditional UPDATE: claim (lock), increment
     * recovery_attempts, and apply backoff all in one statement, re-checking
     * every eligibility condition in the WHERE clause (never trusting the
     * earlier SELECT, which can be stale by the time this runs under real
     * concurrency). Returns true only if THIS call's UPDATE affected exactly
     * one row - i.e. this process, and no other, won the claim.
     */
    private function claimAndDispatch(int $id, string $token, Carbon $now): bool
    {
        $staleBefore = $now->copy()->subMinutes(self::STALE_CLAIM_MINUTES);

        $lastBackoffMinutes = self::BACKOFF_MINUTES[count(self::BACKOFF_MINUTES) - 1];

        $backoffCase = 'CASE recovery_attempts ' .
            implode(' ', array_map(
                fn (int $attempts, int $minutes) => "WHEN {$attempts} THEN DATE_ADD(?, INTERVAL {$minutes} MINUTE)",
                array_keys(self::BACKOFF_MINUTES),
                self::BACKOFF_MINUTES
            )) .
            " ELSE DATE_ADD(?, INTERVAL {$lastBackoffMinutes} MINUTE) END";

        $backoffBindings = array_fill(0, count(self::BACKOFF_MINUTES), $now);
        $backoffBindings[] = $now;

        $affected = DB::update(
            "UPDATE external_operations
             SET locked_at = ?, locked_by = ?, recovery_attempts = recovery_attempts + 1,
                 available_at = {$backoffCase}, updated_at = ?
             WHERE id = ?
               AND status IN ('" . implode("','", self::RECOVERABLE_STATUSES) . "')
               AND recovery_attempts < ?
               AND (available_at IS NULL OR available_at <= ?)
               AND (locked_at IS NULL OR locked_at <= ?)",
            [
                $now, $token,
                ...$backoffBindings,
                $now,
                $id,
                self::MAX_RECOVERY_ATTEMPTS,
                $now,
                $staleBefore,
            ]
        );

        if ($affected !== 1) {
            // Another concurrent recovery process claimed it first, or it
            // resolved (succeeded / got locked) between the candidate SELECT
            // and this UPDATE - not an error, just lost the race.
            return false;
        }

        $operation = DB::table('external_operations')->where('id', $id)->first(['id', 'operation', 'subject_id']);

        if (!$operation) {
            return false;
        }

        $this->dispatchJobFor($operation);

        // Release the claim only now that dispatch() has actually returned -
        // "locked" therefore means "this attempt, including the dispatch
        // step itself, has not yet been confirmed complete." If this
        // process dies at any point before reaching this line (including
        // mid-dispatchJobFor()), the lock is deliberately left in place
        // rather than cleared early: it stays a visible breadcrumb that
        // this attempt may not have actually dispatched anything, and
        // STALE_CLAIM_MINUTES (10) still guarantees the row becomes
        // reclaimable on its own once it does. recovery_attempts/
        // available_at were already committed by the claim UPDATE above
        // regardless of where a crash happens after that point, so this
        // crash scenario costs at most one wasted attempt either way - see
        // outbox-recovery.md's "Known limitation".
        DB::table('external_operations')->where('id', $id)->where('locked_by', $token)->update([
            'locked_at' => null,
            'locked_by' => null,
        ]);

        return true;
    }

    private function dispatchJobFor(object $operation): void
    {
        match ($operation->operation) {
            ExternalOperation::OPERATION_PURCHASE_ORDER_ITEM_IMAGE_UPLOAD =>
                UploadPurchaseOrderItemImageJob::dispatch((int) $operation->id)->onConnection('database'),

            ExternalOperation::OPERATION_PAYMENT_RECEIPT_UPLOAD =>
                UploadPaymentReceiptJob::dispatch((int) $operation->id)->onConnection('database'),

            ExternalOperation::OPERATION_INVOICE_QUICKBOOKS_SYNC =>
                SyncInvoiceQuickBooksJob::dispatch((int) $operation->id, (int) $operation->subject_id)->onConnection('database'),

            ExternalOperation::OPERATION_INVOICE_CALENDAR_SYNC =>
                SyncInvoiceCalendarJob::dispatch((int) $operation->id, (int) $operation->subject_id)->onConnection('database'),

            default => Log::error("RecoverExternalOperations: unrecognized operation type '{$operation->operation}' for external_operations #{$operation->id} - nothing dispatched."),
        };
    }
}
