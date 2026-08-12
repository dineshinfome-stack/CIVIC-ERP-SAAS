<?php

/**
 * Standalone entry point for Phase A Task 4 item 1's real multi-process
 * concurrency test (tests/Feature/VendorCreditApplicationConcurrencyTest.php).
 *
 * Calls Modules\Purchase\Http\Controllers\VendorCreditController::
 * applyBillCredit() directly (it's a plain public method - no HTTP/routing
 * layer needed to reach it) from its own OS process with its own DB
 * connection, authenticated via this app's session('user')/session('company')
 * convention (App\Helper\start.php - App\Models\User does not implement
 * Illuminate\Contracts\Auth\Authenticatable, so Auth::login() cannot be used).
 *
 * Usage: php apply_vendor_credit_process.php <userId> <companyId> <creditId> <billId> <amount>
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
$creditId = (int) ($argv[3] ?? 0);
$billId = (int) ($argv[4] ?? 0);
$amount = (string) ($argv[5] ?? '0');

if ($userId < 1 || $companyId < 1 || $creditId < 1 || $billId < 1) {
    fwrite(STDERR, "Usage: apply_vendor_credit_process.php <userId> <companyId> <creditId> <billId> <amount>\n");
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

    $request = new Illuminate\Http\Request([
        'invoices' => [['invoiceId' => (string) $billId, 'value' => $amount]],
        // Phase A Task 5 remediation: IdempotencyService::resolveToken()
        // now fails closed - each process needs its own distinct token
        // (a real gateway/browser retry sharing ONE token is covered by
        // VendorCreditApplicationIdempotencyTest instead; this script's
        // job is exercising the row-locked over-application check under
        // genuine concurrency between two DIFFERENT applications).
        'idempotency_token' => (string) Illuminate\Support\Str::uuid(),
    ]);

    $result = $app->make(Modules\Purchase\Http\Controllers\VendorCreditController::class)->applyBillCredit($request, $creditId);

    echo json_encode(['status' => $result['status'] ?? 'unknown', 'message' => $result['message'] ?? '']) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
