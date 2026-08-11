<?php

/**
 * Standalone entry point for Phase A Task 1's invoice-numbering concurrency
 * test (tests/Feature/InvoiceNumberingConcurrencyTest.php).
 *
 * Reproduces the EXACT pattern every migrated invoice call site now uses
 * (InvoiceController::store(), PublicUrlController::estimateAccept(), etc.):
 * a caller-owned DB::transaction($closure, DocumentNumberService::
 * RECOMMENDED_RETRY_ATTEMPTS) that allocates a number via
 * DocumentNumberService::allocate() and saves a real Invoice row inside it -
 * not just a call to allocate() in isolation (that generic proof already
 * exists in DocumentNumberServiceConcurrencyTest/
 * DocumentNumberServiceNestedTransactionTest). This is what lets the test
 * prove the two highest-risk invoice call sites specifically (the normal
 * create form and the public, unauthenticated estimate-acceptance path) are
 * safe under genuine multi-process contention, per Phase A's mandatory
 * conditions.
 *
 * Runs via `php artisan` bootstrap in its own OS process, same guard pattern
 * as allocate_number_process.php / nested_allocate_process.php.
 *
 * Usage: php create_invoice_process.php <companyId>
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

if ($companyId < 1) {
    fwrite(STDERR, "Usage: create_invoice_process.php <companyId>\n");
    exit(1);
}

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
    $invoice = \Illuminate\Support\Facades\DB::transaction(function () use ($companyId, $app) {
        $invoice = new App\Models\Invoice();
        $invoice->company_id = $companyId;
        $invoice->issue_date = now()->toDateString();
        $invoice->due_date = now()->addDays(7)->toDateString();
        $invoice->sub_total = 10;
        $invoice->total = 10;
        $invoice->status = 'unpaid';
        $invoice->hash = md5(microtime() . uniqid());
        // Deliberately unsent/no client: this test exists to prove numbering
        // concurrency, not to exercise Modules\Webhooks' send-on-save side
        // effect (which needs a real client and crashes on a client-less
        // fixture invoice - unrelated to Phase A, a pre-existing gap in that
        // module's own null-handling, not something this phase touches).
        $invoice->send_status = 0;

        $allocation = $app->make(App\Services\DocumentNumberService::class)->allocate(
            $companyId,
            App\Services\DocumentNumberService::TYPE_INVOICE
        );
        $invoice->invoice_number = $allocation->formatted;
        $invoice->save();

        return $invoice;
    }, App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);

    echo json_encode(['id' => $invoice->id, 'invoice_number' => $invoice->invoice_number, 'original_invoice_number' => $invoice->original_invoice_number]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
