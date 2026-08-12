<?php

/**
 * Standalone entry point for Phase 1A's warehouse-bin default-flag
 * concurrency test (tests/Feature/Inventory/WarehouseBinDefaultConcurrencyTest.php).
 *
 * Calls the real WarehouseBinService::setDefaultReceiving() - the same
 * method WarehouseBinController::setDefaultReceiving() calls - so this
 * proves the actual production code path, not a re-implementation of it.
 * Several sibling processes each try to make a DIFFERENT bin in the same
 * warehouse the default receiving bin at the same time; the service locks
 * only the target bin row directly, but its "flip every other bin off,
 * then this one on" UPDATE necessarily takes InnoDB row locks on the
 * other bins in that warehouse too - this script's job is to prove that
 * real overlapping-row contention resolves cleanly (each process either
 * commits a fully consistent single-default state or fails loudly) rather
 * than silently leaving two bins flagged as default or the generated
 * column's own unique index throwing an uncaught duplicate-key error.
 *
 * Usage: php set_default_bin_process.php <companyId> <binId>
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

$companyId = (int) ($argv[1] ?? 0);
$binId = (int) ($argv[2] ?? 0);

if ($companyId < 1 || $binId < 1) {
    fwrite(STDERR, "Usage: set_default_bin_process.php <companyId> <binId>\n");
    exit(1);
}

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
    $bin = $app->make(App\Services\WarehouseBinService::class)->setDefaultReceiving($companyId, $binId);

    echo json_encode([
        'bin_id' => $bin->id,
        'is_default_receiving' => (bool) $bin->is_default_receiving,
    ]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
