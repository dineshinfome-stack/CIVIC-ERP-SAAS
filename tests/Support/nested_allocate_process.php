<?php

/**
 * Standalone entry point for Phase A Task 0's nested-transaction concurrency
 * test (tests/Feature/DocumentNumberServiceNestedTransactionTest.php).
 *
 * Simulates the real shape of every controller call site (OrderController::
 * store, and every Invoice call site in Task 1): a caller-owned
 * DB::transaction() that does some other write ("the marker", standing in for
 * a document header row) and, NESTED inside that same transaction, calls
 * DocumentNumberService::allocate(). This is deliberately different from
 * allocate_number_process.php, which only proves allocate() is safe when
 * IT owns the outer transaction - this script exists specifically to find out
 * what happens when it does not, per Phase A Task 0's mandatory condition:
 * "prove nested transaction/deadlock behavior using a real multi-process
 * test" before deciding whether DocumentNumberService's internal retry loop
 * is safe to keep as-is under nesting.
 *
 * Prints JSON {"number":..., "formatted":..., "marker_series":...} on success
 * (meaning the caller believes its whole outer transaction, marker write
 * included, committed). The test then independently verifies the marker row
 * actually exists in the database for every process that reported success,
 * and does NOT exist for any process that reported failure - the concrete
 * proof of "no silent partial commit" this task requires.
 *
 * Usage: php nested_allocate_process.php <companyId> <documentType> <markerSeries>
 * Requires APP_ENV=testing, same non-civicdemo guard as allocate_number_process.php.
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
$markerSeries = (string) ($argv[3] ?? '');

if ($companyId < 1 || $documentType === '' || $markerSeries === '') {
    fwrite(STDERR, "Usage: nested_allocate_process.php <companyId> <documentType> <markerSeries>\n");
    exit(1);
}

// Same belt-and-braces disposable-database guard as allocate_number_process.php.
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
    // The $attempts argument is what makes THIS transaction - not
    // DocumentNumberService::allocate() itself - the owner of the retry
    // boundary, per Phase A Task 0's RETRY CONTRACT. A retried attempt
    // re-runs this entire closure (marker insert included) from a fresh
    // transaction, which is safe here specifically because the marker
    // insert has no external side effect and the prior attempt's rows were
    // fully rolled back first - the same property every real call site's
    // closure must have.
    $result = \Illuminate\Support\Facades\DB::transaction(function () use ($companyId, $documentType, $markerSeries, $app) {
        // Stands in for "the document header row" a real controller writes in
        // the same transaction as its number allocation (e.g. OrderController::
        // store's $order->save(), or every Invoice call site being migrated in
        // Task 1). Using document_sequences itself for the marker (a distinct,
        // low-contention series per process) means no schema change is needed
        // for this test and the marker is trivially verifiable afterward with
        // the exact same table the allocation itself writes to.
        \App\Models\DocumentSequence::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'document_type' => 'phase_a_nested_marker_test',
            'series' => $markerSeries,
            'next_number' => 1,
        ]);

        $allocation = $app->make(App\Services\DocumentNumberService::class)->allocate($companyId, $documentType);

        return ['number' => $allocation->number, 'formatted' => $allocation->formatted];
    }, App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);

    echo json_encode(['number' => $result['number'], 'formatted' => $result['formatted'], 'marker_series' => $markerSeries]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
