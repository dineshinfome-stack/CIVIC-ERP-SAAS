<?php

/**
 * Standalone entry point for Phase A Task 5's recurring-invoice concurrency
 * test (tests/Feature/RecurringInvoiceConcurrencyTest.php).
 *
 * Simulates two (or more) scheduler workers racing to generate the SAME
 * occurrence of the SAME recurring profile - calls
 * App\Console\Commands\AutoCreateRecurringInvoices::invoiceCreate()
 * directly, exactly as the real `recurring-invoice-create` scheduled
 * command does.
 *
 * Usage: php generate_recurring_invoice_process.php <userId> <companyId> <recurringInvoiceId>
 * Requires APP_ENV=testing, same disposable-database guard as every other
 * script in tests/Support/.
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

$userId = (int) ($argv[1] ?? 0);
$companyId = (int) ($argv[2] ?? 0);
$recurringInvoiceId = (int) ($argv[3] ?? 0);

if ($userId < 1 || $companyId < 1 || $recurringInvoiceId < 1) {
    fwrite(STDERR, "Usage: generate_recurring_invoice_process.php <userId> <companyId> <recurringInvoiceId>\n");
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
    $user = App\Models\User::findOrFail($userId);
    $company = App\Models\Company::findOrFail($companyId);
    session(['user' => $user, 'company' => $company]);

    $recurring = App\Models\RecurringInvoice::withoutGlobalScopes()->findOrFail($recurringInvoiceId);

    $command = new App\Console\Commands\AutoCreateRecurringInvoices();
    $command->invoiceCreate($recurring, now());

    $invoice = App\Models\Invoice::withoutGlobalScopes()
        ->where('invoice_recurring_id', $recurringInvoiceId)
        ->first();

    echo json_encode(['status' => 'success', 'invoiceID' => $invoice?->id]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
