<?php

/**
 * Standalone entry point for Phase A's document-numbering concurrency tests
 * (tests/Feature/DocumentNumberServiceConcurrencyTest.php).
 *
 * Boots the full Laravel application in its OWN, separate PHP process - with
 * its own OS-level database connection, not just a second connection handle
 * inside the test's own process - and calls DocumentNumberService::allocate()
 * exactly once, printing the result as JSON on a single stdout line. This is
 * what lets the test prove parallel-process safety (multiple real, concurrent
 * OS processes racing to allocate), not just multiple connections within one
 * PHPUnit process.
 *
 * Usage: php tests/Support/allocate_number_process.php <companyId> <documentType>
 * Requires APP_ENV=testing (or another explicitly non-civicdemo environment)
 * to already be set by the caller - this script does not choose or default
 * the environment itself, so it can never silently run against the real
 * development database.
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

$companyId = (int) ($argv[1] ?? 0);
$documentType = (string) ($argv[2] ?? '');

if ($companyId < 1 || $documentType === '') {
    fwrite(STDERR, "Usage: allocate_number_process.php <companyId> <documentType>\n");
    exit(1);
}

// Guard against ever running this against a non-disposable database, mirroring
// the runtime guard added in Step 11 (docs/erp/phase-a/test-environment.md) -
// belt-and-braces, since this script is deliberately reachable outside the
// normal PHPUnit bootstrap.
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
    // Phase A Task 0: DocumentNumberService no longer retries deadlocks
    // internally (see its class docblock's RETRY CONTRACT) - the caller now
    // owns the transaction and retry boundary via Laravel's native
    // DB::transaction($closure, $attempts). This script simulates a real
    // call site, so it must do the same thing a real controller does.
    $allocation = \Illuminate\Support\Facades\DB::transaction(
        fn () => $app->make(App\Services\DocumentNumberService::class)->allocate($companyId, $documentType),
        App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS
    );
    echo json_encode(['number' => $allocation->number, 'formatted' => $allocation->formatted]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
