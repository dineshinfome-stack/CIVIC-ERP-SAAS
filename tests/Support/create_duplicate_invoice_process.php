<?php

/**
 * Standalone entry point for Phase A Task 5's invoice-creation-idempotency
 * concurrency test (tests/Feature/InvoiceCreationConcurrencyTest.php).
 *
 * Calls App\Http\Controllers\InvoiceController::store() directly with an
 * IDENTICAL payload across all child processes (except invoice_number,
 * which is not part of the idempotency fingerprint - see
 * InvoiceCreationIdempotencyTest's request() helper for why), simulating N
 * real, concurrent double-submissions of the same invoice-creation form.
 * The idempotency token is passed in explicitly (a real browser retry
 * carries the same token minted when the form was first rendered) - reused
 * across every process to prove the same-token race is closed; the caller
 * may instead pass a distinct token per process to prove the opposite (N
 * independent invoices).
 *
 * Usage: php create_duplicate_invoice_process.php <userId> <companyId> [idempotencyToken]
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

if ($userId < 1 || $companyId < 1) {
    fwrite(STDERR, "Usage: create_duplicate_invoice_process.php <userId> <companyId>\n");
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

    $currencyId = App\Models\Currency::where('company_id', $companyId)->value('id') ?? App\Models\Currency::first()->id;

    $data = [
        'invoice_number' => 'CONCURRENT-TEST-' . uniqid(),
        'client_id' => $userId,
        'issue_date' => now()->format('d-m-Y'),
        'due_date' => now()->addDays(7)->format('d-m-Y'),
        'sub_total' => 500,
        'discount_value' => 0,
        'discount_type' => 'fixed',
        'total' => 500,
        'currency_id' => $currencyId,
        'exchange_rate' => 1,
        'item_name' => ['Concurrency Test Item'],
        'item_summary' => [''],
        'cost_per_item' => [500],
        'quantity' => [1],
        'amount' => [500],
        'redirect_url' => '',
        'idempotency_token' => $argv[3] ?? (string) Illuminate\Support\Str::uuid(),
    ];

    $request = App\Http\Requests\Invoices\StoreInvoice::create('/invoices', 'POST', $data);
    $request->setContainer($app);
    $request->setRedirector($app->make('redirect'));
    $app->instance('request', $request);
    $request->validateResolved();

    $controller = new App\Http\Controllers\InvoiceController();
    $controller->company = $company;

    $result = $controller->store($request);

    echo json_encode(['status' => $result['status'] ?? 'unknown', 'invoiceID' => $result['invoiceID'] ?? null]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
