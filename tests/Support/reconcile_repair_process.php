<?php

/**
 * Real multi-process concurrency counterpart proving posting and
 * repair against the same identity are serialized by the shared
 * stock_positions row lock - no new locking primitive, the same
 * lockForUpdate() InventoryPostingService itself uses.
 *
 * Usage: php reconcile_repair_process.php <companyId> <productId> <warehouseId>
 * Requires APP_ENV=testing.
 */

require __DIR__ . '/../../vendor/autoload.php';

if (getenv('APP_ENV') !== 'testing') {
    fwrite(STDERR, "Refusing to run: APP_ENV must be 'testing'.\n");
    exit(1);
}

$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

[$script, $companyId, $productId, $warehouseId] = array_pad($argv, 4, null);

try {
    App\Support\Testing\DatabaseSafetyGuard::ensureSafeToDestroy();
    $summary = App\Support\Testing\DatabaseSafetyGuard::resolvedEnvironmentSummary();
    fwrite(STDERR, sprintf("[env-check] app_env=%s connection=%s database=%s host=%s\n", $summary['app_env'], $summary['connection'], $summary['database'], $summary['host']));
} catch (\App\Support\Testing\UnsafeTestDatabaseException $e) {
    fwrite(STDERR, "Refusing to run: {$e->getMessage()}\n");
    exit(1);
}

try {
    $result = $app->make(App\Services\InventoryReconciliationService::class)
        ->repairPosition((int) $companyId, (int) $productId, (int) $warehouseId);

    echo json_encode(['outcome' => 'success'] + $result) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
