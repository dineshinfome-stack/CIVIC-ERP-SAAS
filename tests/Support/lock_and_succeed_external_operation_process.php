<?php

/**
 * Standalone entry point for
 * tests/Feature/ExternalOperationRecoveryConcurrencyTest.php::
 * test_a_row_that_succeeds_mid_sweep_is_never_overwritten_to_exhausted.
 *
 * Deterministic (not timing-based) reproduction of the markExhausted() race
 * (docs/erp/phase-a/outbox-recovery.md "Correction: succeeded is terminal
 * under concurrency"): the original bug SELECTed candidate ids and then ran
 * one bulk `UPDATE ... WHERE id IN (ids)` with no re-check of status at
 * write time - a row that reached 'succeeded' in the gap between the
 * SELECT and the UPDATE would have been silently overwritten to
 * 'exhausted'. That gap is only a few milliseconds wide in practice, far
 * too narrow to hit reliably by racing two independently-scheduled OS
 * processes against a wall clock. This script instead uses a real InnoDB
 * row lock to force a deterministic rendezvous:
 *
 *   1. Opens a transaction and SELECT ... FOR UPDATE locks the target row.
 *   2. Prints "READY" to stdout (the parent test polls for this) - at this
 *      point the row is genuinely locked; any other connection's UPDATE
 *      against this exact row will block until this transaction ends.
 *   3. Holds the lock for a short, real duration - long enough to
 *      guarantee the parent's own recovery sweep has, by then, reached (or
 *      is already blocked waiting on) this row's own UPDATE statement.
 *   4. Transitions the row pending -> succeeded (the exact write a real
 *      job's handle() makes on success) and commits, releasing the lock.
 *
 * Once unblocked, MySQL/InnoDB re-evaluates the waiting UPDATE's WHERE
 * clause against the now-current committed row - which is exactly the
 * mechanism that makes this deterministic: a per-row conditional UPDATE
 * that re-checks status will correctly see 'succeeded' and skip; a stale
 * bulk UPDATE with no status re-check will not.
 *
 * Usage: php tests/Support/lock_and_succeed_external_operation_process.php <operationId> <holdMilliseconds>
 * Requires APP_ENV=testing.
 */

require __DIR__ . '/../../vendor/autoload.php';

$appEnv = getenv('APP_ENV');

if ($appEnv !== 'testing') {
    fwrite(STDERR, "Refusing to run: APP_ENV must be 'testing' (was: " . var_export($appEnv, true) . ").\n");
    exit(1);
}

$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

try {
    App\Support\Testing\DatabaseSafetyGuard::ensureSafeToDestroy();
    $__envSummary = App\Support\Testing\DatabaseSafetyGuard::resolvedEnvironmentSummary();
    fwrite(STDERR, sprintf(
        "[env-check] app_env=%s connection=%s database=%s host=%s\n",
        $__envSummary['app_env'],
        $__envSummary['connection'],
        $__envSummary['database'],
        $__envSummary['host']
    ));
} catch (\App\Support\Testing\UnsafeTestDatabaseException $e) {
    fwrite(STDERR, "Refusing to run: {$e->getMessage()}\n");
    exit(1);
}

$operationId = (int) ($argv[1] ?? 0);
$holdMicroseconds = ((int) ($argv[2] ?? 0)) * 1000;

if ($operationId < 1) {
    fwrite(STDERR, "Usage: lock_and_succeed_external_operation_process.php <operationId> <holdMilliseconds>\n");
    exit(1);
}

try {
    \Illuminate\Support\Facades\DB::beginTransaction();

    \Illuminate\Support\Facades\DB::table('external_operations')
        ->where('id', $operationId)
        ->lockForUpdate()
        ->first();

    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);

    if ($holdMicroseconds > 0) {
        usleep($holdMicroseconds);
    }

    $affected = \Illuminate\Support\Facades\DB::table('external_operations')
        ->where('id', $operationId)
        ->where('status', \App\Models\ExternalOperation::STATUS_PENDING)
        ->update([
            'status' => \App\Models\ExternalOperation::STATUS_SUCCEEDED,
            'external_id' => 'succeeded-concurrently-with-a-recovery-sweep',
        ]);

    \Illuminate\Support\Facades\DB::commit();

    echo json_encode(['affected' => $affected]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    \Illuminate\Support\Facades\DB::rollBack();
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
