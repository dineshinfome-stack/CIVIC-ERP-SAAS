<?php

/**
 * Standalone entry point for Phase A Task 4 item 6's real multi-process
 * concurrency test (tests/Feature/PurchaseStockAdjustmentConcurrencyTest.php).
 *
 * Creates its own PurchaseOrder with one item for the given product and
 * calls PurchaseOrderObserver::processItemsAndAttachments() directly (the
 * same testability seam PurchaseOrderFileProcessingTest already uses -
 * created() itself is gated by isRunningInConsoleOrSeeding(), which is
 * unconditionally true for any PHP CLI process, including this one; the
 * race being tested here is on the shared purchase_stock_adjustments row
 * for the product, not on the gating itself), inside the same
 * DB::transaction() wrapping PurchaseOrderController::store() uses in
 * production.
 *
 * Usage: php deliver_purchase_order_process.php <userId> <companyId> <vendorId> <productId> <quantity>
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
$vendorId = (int) ($argv[3] ?? 0);
$productId = (int) ($argv[4] ?? 0);
$quantity = (int) ($argv[5] ?? 0);

if ($userId < 1 || $companyId < 1 || $vendorId < 1 || $productId < 1 || $quantity < 1) {
    fwrite(STDERR, "Usage: deliver_purchase_order_process.php <userId> <companyId> <vendorId> <productId> <quantity>\n");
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

    $fakeRequest = new Illuminate\Http\Request([
        'item_name' => ['Concurrency Test Item'],
        'item_summary' => [''],
        'cost_per_item' => [1],
        'quantity' => [$quantity],
        'amount' => [$quantity],
        'product_id' => [$productId],
    ]);
    $app->instance('request', $fakeRequest);

    $orderId = Illuminate\Support\Facades\DB::transaction(function () use ($companyId, $vendorId) {
        $order = Modules\Purchase\Entities\PurchaseOrder::create([
            'company_id' => $companyId,
            'vendor_id' => $vendorId,
            'sub_total' => 1,
            'total' => 1,
            'delivery_status' => 'delivered',
        ]);

        (new Modules\Purchase\Observers\PurchaseOrderObserver())->processItemsAndAttachments($order);

        return $order->id;
    }, App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);

    echo json_encode(['status' => 'success', 'order_id' => $orderId]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
