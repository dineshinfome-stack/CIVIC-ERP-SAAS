<?php

/**
 * Real multi-process concurrency counterpart for
 * WarehouseService::enableBinTracking()/disableBinTracking() - proves
 * an administrative toggle and a concurrent posting (or another toggle)
 * against the same warehouse serialize correctly through the shared
 * warehouse-row lock.
 *
 * Usage: php toggle_bin_tracking_process.php <companyId> <warehouseId> <enable|disable>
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

[$script, $companyId, $warehouseId, $action] = array_pad($argv, 4, null);

try {
    App\Support\Testing\DatabaseSafetyGuard::ensureSafeToDestroy();
    $summary = App\Support\Testing\DatabaseSafetyGuard::resolvedEnvironmentSummary();
    fwrite(STDERR, sprintf("[env-check] app_env=%s connection=%s database=%s host=%s\n", $summary['app_env'], $summary['connection'], $summary['database'], $summary['host']));
} catch (\App\Support\Testing\UnsafeTestDatabaseException $e) {
    fwrite(STDERR, "Refusing to run: {$e->getMessage()}\n");
    exit(1);
}

try {
    $service = $app->make(App\Services\WarehouseService::class);

    $warehouse = $action === 'enable'
        ? $service->enableBinTracking((int) $companyId, (int) $warehouseId)
        : $service->disableBinTracking((int) $companyId, (int) $warehouseId);

    echo json_encode(['outcome' => 'success', 'bin_tracking_enabled' => (bool) $warehouse->bin_tracking_enabled]) . "\n";
    exit(0);
} catch (App\Exceptions\Inventory\InventoryValidationException $e) {
    echo json_encode(['outcome' => 'rejected', 'message' => $e->getMessage()]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
