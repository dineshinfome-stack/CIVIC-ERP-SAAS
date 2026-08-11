<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverExternalOperations;
use App\Models\ExternalOperation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A outbox-recovery correction (docs/erp/phase-a/outbox-recovery.md):
 * proves App\Console\Commands\RecoverExternalOperations' database-backed
 * claim is safe under REAL concurrency - multiple separate OS processes,
 * each with their own DB connection, racing to recover the SAME orphaned
 * external_operations row at the same time. A single PHPUnit process
 * (even with two DB connection handles) cannot prove this on its own, since
 * PHP itself is single-threaded and one process's queries never truly
 * interleave with another's - see tests/Support/
 * recover_external_operations_process.php, the standalone entry point each
 * child process runs. This is the "do not rely only on withoutOverlapping()
 * or cache locks" requirement's actual proof - withoutOverlapping() itself
 * plays no role here (each child is a bare `artisan external-operations:
 * recover` invocation, not a scheduled run).
 *
 * NOT wrapped in DatabaseTransactions: each child process opens its own
 * connection and commits independently, so a transaction in the parent test
 * process would not see their effects anyway, and the pre-seeded row must
 * be genuinely committed and visible to every child. Cleans up its own rows
 * explicitly instead.
 */
class ExternalOperationRecoveryConcurrencyTest extends TestCase
{
    private const CHILD_COUNT = 8;

    private array $operationIds = [];

    protected function tearDown(): void
    {
        if (!empty($this->operationIds)) {
            DB::table('external_operations')->whereIn('id', $this->operationIds)->delete();
        }

        DB::table('jobs')->delete();

        parent::tearDown();
    }

    private function runChild(): Process
    {
        $scriptPath = base_path('tests/Support/recover_external_operations_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $process = new Process([$phpBinary, $scriptPath]);
        $process->setEnv(['APP_ENV' => 'testing']);
        $process->setTimeout(30);

        return $process;
    }

    public function test_concurrent_recovery_processes_never_both_claim_and_dispatch_the_same_operation(): void
    {
        $admin = \App\Models\User::where('email', 'admin@example.com')->firstOrFail();

        $operationId = DB::table('external_operations')->insertGetId([
            'company_id' => $admin->company_id,
            'operation' => ExternalOperation::OPERATION_PAYMENT_RECEIPT_UPLOAD,
            'subject_type' => 'payment',
            'subject_id' => 900001,
            'status' => ExternalOperation::STATUS_PENDING,
            'attempts' => 0,
            'recovery_attempts' => 0,
            'available_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->operationIds[] = $operationId;

        DB::table('jobs')->delete();

        $processes = [];
        for ($i = 0; $i < self::CHILD_COUNT; $i++) {
            $process = $this->runChild();
            $process->start(); // start all children before waiting on any - this is
            // what actually creates the race, as opposed to running them one at a time
            $processes[] = $process;
        }

        $errors = [];
        foreach ($processes as $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $errors[] = $process->getErrorOutput();
            }
        }

        $this->assertSame([], $errors, 'Every child process must run successfully - errors: ' . implode(' | ', $errors));

        $this->assertSame(
            1,
            DB::table('jobs')->count(),
            'Exactly one job may be dispatched for the single orphaned operation, no matter how many recovery processes raced for it.'
        );

        $row = DB::table('external_operations')->find($operationId);
        $this->assertSame(
            1,
            (int) $row->recovery_attempts,
            'recovery_attempts must reflect exactly one successful claim - a second process winning a duplicate claim would double-increment it.'
        );
        $this->assertNull($row->locked_at, 'The claim must be released after the winning dispatch, not left held.');
        $this->assertNull($row->locked_by);
    }

    public function test_concurrent_recovery_processes_each_correctly_claim_their_own_distinct_operation(): void
    {
        $admin = \App\Models\User::where('email', 'admin@example.com')->firstOrFail();

        for ($i = 0; $i < self::CHILD_COUNT; $i++) {
            $this->operationIds[] = DB::table('external_operations')->insertGetId([
                'company_id' => $admin->company_id,
                'operation' => ExternalOperation::OPERATION_PAYMENT_RECEIPT_UPLOAD,
                'subject_type' => 'payment',
                'subject_id' => 910000 + $i,
                'status' => ExternalOperation::STATUS_PENDING,
                'attempts' => 0,
                'recovery_attempts' => 0,
                'available_at' => now()->subMinute(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('jobs')->delete();

        $processes = [];
        for ($i = 0; $i < self::CHILD_COUNT; $i++) {
            $process = $this->runChild();
            $process->start();
            $processes[] = $process;
        }

        foreach ($processes as $process) {
            $process->wait();
        }

        // With CHILD_COUNT distinct eligible rows and CHILD_COUNT concurrent
        // recovery processes racing, every row must still get claimed by
        // exactly one process each (no row starved, no row double-claimed) -
        // total dispatches must equal the number of distinct rows, not more
        // and not fewer.
        $this->assertSame(self::CHILD_COUNT, DB::table('jobs')->count());

        $rows = DB::table('external_operations')->whereIn('id', $this->operationIds)->get();
        foreach ($rows as $row) {
            $this->assertSame(1, (int) $row->recovery_attempts, "Operation #{$row->id} must have been claimed exactly once across the whole concurrent sweep.");
        }
    }

    /**
     * Real multi-process proof of the markExhausted() race correction
     * (docs/erp/phase-a/outbox-recovery.md "Correction: succeeded is
     * terminal under concurrency"). The original bug: markExhausted()
     * SELECTed candidate ids, then ran one bulk
     * `UPDATE ... WHERE id IN (ids)` with no re-check of status at write
     * time - a row that reached 'succeeded' in the gap between the SELECT
     * and the UPDATE would have been silently overwritten to 'exhausted'.
     *
     * That gap is only a few milliseconds wide in real production use -
     * this test does NOT try to win that race by sleeping and hoping (a
     * timing-based version of this test was tried and rejected during
     * development: it could not reliably land the write inside the old
     * bulk-update code's own SELECT-to-UPDATE gap either, since that gap is
     * even narrower than the fixed code's own per-row loop - proving
     * nothing reliably in either direction). Instead it forces a real,
     * deterministic rendezvous using an actual InnoDB row lock: a second
     * process (tests/Support/lock_and_succeed_external_operation_process.php)
     * opens a transaction, SELECT ... FOR UPDATE-locks the target row, and
     * signals readiness. This test then starts the recovery sweep, whose
     * own UPDATE against that exact row must block on the real row lock
     * until the second process transitions it to 'succeeded' and commits.
     * Once unblocked, MySQL/InnoDB re-evaluates the waiting UPDATE against
     * the now-current committed data - which is exactly the property that
     * makes this deterministic and exactly what protects a correct,
     * status-rechecking per-row UPDATE (and exactly what a stale,
     * status-blind bulk UPDATE would fail to protect, confirmed by
     * temporarily reverting the fix and re-running this exact test during
     * development, where it reliably failed).
     */
    public function test_a_row_that_succeeds_mid_sweep_is_never_overwritten_to_exhausted(): void
    {
        $admin = \App\Models\User::where('email', 'admin@example.com')->firstOrFail();

        $targetId = DB::table('external_operations')->insertGetId([
            'company_id' => $admin->company_id,
            'operation' => ExternalOperation::OPERATION_PAYMENT_RECEIPT_UPLOAD,
            'subject_type' => 'payment',
            'subject_id' => 929999,
            'status' => ExternalOperation::STATUS_PENDING,
            'attempts' => 3,
            'recovery_attempts' => RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->operationIds[] = $targetId;

        $scriptPath = base_path('tests/Support/lock_and_succeed_external_operation_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        // Holds the row lock for 300ms after signalling ready - comfortably
        // long enough for this test's own Artisan::call() below to reach
        // and block on the same row's UPDATE, on any reasonably-loaded
        // machine, without making the test slow.
        $locker = new Process([$phpBinary, $scriptPath, (string) $targetId, '300']);
        $locker->setEnv(['APP_ENV' => 'testing']);
        $locker->setTimeout(30);
        $locker->start();

        $readyDeadline = microtime(true) + 10;
        $output = '';
        do {
            $output .= $locker->getIncrementalOutput();

            if (!str_contains($output, 'READY')) {
                usleep(2000);
            }
        } while (!str_contains($output, 'READY') && microtime(true) < $readyDeadline);

        $this->assertStringContainsString('READY', $output, 'The locking process must signal that it holds the row lock before the sweep can start.');

        // At this point the target row is genuinely, actively locked by a
        // separate process/connection. This call's own attempt to update
        // that row (inside markExhausted()'s per-row loop) will block on
        // the real InnoDB row lock until the locker commits.
        Artisan::call('external-operations:recover', ['--limit' => 200]);

        $locker->wait();

        $this->assertTrue($locker->isSuccessful(), 'The locking process must run successfully: ' . $locker->getErrorOutput());

        $targetRow = DB::table('external_operations')->find($targetId);
        $this->assertSame(
            ExternalOperation::STATUS_SUCCEEDED,
            $targetRow->status,
            'A row that genuinely succeeded (committed by a concurrent process while the sweep was blocked waiting on its row lock) must never be found overwritten to exhausted - the per-row atomic UPDATE must have re-checked status against the now-current data once unblocked, and skipped it.'
        );
    }
}
