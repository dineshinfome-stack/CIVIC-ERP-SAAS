<?php

/**
 * Standalone entry point for Phase A Task 4 item 2's real multi-process
 * concurrency test (tests/Feature/OrderCompletionConcurrencyTest.php).
 *
 * Calls OrderController::completeOrderAtomically() (private - reached via
 * reflection, matching tests/Feature/OrderNumberingIntegrationTest.php's
 * existing pattern for this same controller) from its own OS process with
 * its own DB connection, authenticated via this app's session('user')/
 * session('company') convention (App\Helper\start.php).
 *
 * Usage: php complete_order_process.php <userId> <companyId> <orderId>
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
$orderId = (int) ($argv[3] ?? 0);

if ($userId < 1 || $companyId < 1 || $orderId < 1) {
    fwrite(STDERR, "Usage: complete_order_process.php <userId> <companyId> <orderId>\n");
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

    $order = App\Models\Order::findOrFail($orderId);
    $controller = new App\Http\Controllers\OrderController();
    $controller->company = $company;

    $method = new ReflectionMethod(App\Http\Controllers\OrderController::class, 'completeOrderAtomically');
    $method->setAccessible(true);

    $invoice = $method->invoke($controller, $order, new Illuminate\Http\Request(), 'completed');

    echo json_encode(['invoice_id' => $invoice->id]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
