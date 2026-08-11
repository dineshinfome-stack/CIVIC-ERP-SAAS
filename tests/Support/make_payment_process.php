<?php

/**
 * Standalone entry point for Phase A Task 5's gateway-callback concurrency
 * test (tests/Feature/MakePaymentTraitConcurrencyTest.php).
 *
 * Simulates two (or more) concurrent deliveries of the SAME gateway
 * callback (identical transaction id) racing inside
 * App\Traits\MakePaymentTrait::makePayment() - exactly what a webhook
 * retry/duplicate delivery from a real payment gateway looks like.
 *
 * Usage: php make_payment_process.php <userId> <companyId> <invoiceId> <transactionId>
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
$invoiceId = (int) ($argv[3] ?? 0);
$transactionId = (string) ($argv[4] ?? '');

if ($userId < 1 || $companyId < 1 || $invoiceId < 1 || $transactionId === '') {
    fwrite(STDERR, "Usage: make_payment_process.php <userId> <companyId> <invoiceId> <transactionId>\n");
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

    $invoice = App\Models\Invoice::findOrFail($invoiceId);

    $harness = new class {
        use App\Traits\MakePaymentTrait;
    };

    $payment = $harness->makePayment('TestGateway', 25, $invoice, $transactionId, 'complete');

    echo json_encode(['status' => 'success', 'paymentId' => $payment->id]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
