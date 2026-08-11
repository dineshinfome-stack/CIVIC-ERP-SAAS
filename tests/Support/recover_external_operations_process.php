<?php

/**
 * Standalone entry point for the outbox-recovery concurrency test
 * (tests/Feature/ExternalOperationRecoveryConcurrencyTest.php).
 *
 * Boots the full Laravel application in its OWN, separate PHP process - with
 * its own OS-level database connection - and runs
 * `php artisan external-operations:recover` exactly once. Multiple copies of
 * this script are started in parallel, all racing to claim the SAME
 * pre-seeded external_operations row, proving RecoverExternalOperations'
 * database-backed atomic claim (not withoutOverlapping()/a cache lock)
 * actually serializes concurrent recovery processes - only one may ever win
 * the claim and dispatch the job.
 *
 * Usage: php tests/Support/recover_external_operations_process.php
 * Requires APP_ENV=testing (or another explicitly non-civicdemo environment)
 * to already be set by the caller.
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

// Phase A Task 6 (docs/erp/phase-a/test-environment.md): the same shared
// guard PHPUnit's own base TestCase runs before any destructive database
// operation - belt-and-braces here too, since this script is deliberately
// reachable outside the normal PHPUnit bootstrap.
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

try {
    $exitCode = $kernel->call('external-operations:recover');
    echo json_encode(['exitCode' => $exitCode]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
