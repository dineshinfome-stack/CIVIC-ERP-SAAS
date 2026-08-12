<?php

/**
 * Real multi-process concurrency counterpart for reverseTransferGroup() -
 * proves concurrent reversal attempts against the same transfer group
 * converge on exactly one reversal group (both compensating legs),
 * every process returning successfully.
 *
 * Usage: php reverse_transfer_group_process.php <companyId> <groupId> <reason>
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

[$script, $companyId, $groupId, $reason] = array_pad($argv, 4, null);

try {
    App\Support\Testing\DatabaseSafetyGuard::ensureSafeToDestroy();
    $summary = App\Support\Testing\DatabaseSafetyGuard::resolvedEnvironmentSummary();
    fwrite(STDERR, sprintf("[env-check] app_env=%s connection=%s database=%s host=%s\n", $summary['app_env'], $summary['connection'], $summary['database'], $summary['host']));
} catch (\App\Support\Testing\UnsafeTestDatabaseException $e) {
    fwrite(STDERR, "Refusing to run: {$e->getMessage()}\n");
    exit(1);
}

try {
    $original = App\Models\StockPostingGroup::withoutGlobalScopes()
        ->where('company_id', (int) $companyId)
        ->where('id', (int) $groupId)
        ->firstOrFail();

    $result = $app->make(App\Services\InventoryPostingService::class)->reverseTransferGroup($original, $reason);

    echo json_encode(['outcome' => 'success', 'reversal_group_id' => $result->group->id]) . "\n";
    exit(0);
} catch (App\Exceptions\Inventory\PostingConflictException $e) {
    echo json_encode(['outcome' => 'conflict', 'differing_fields' => $e->differingFields()]) . "\n";
    exit(0);
} catch (App\Exceptions\Inventory\InventoryValidationException $e) {
    echo json_encode(['outcome' => 'rejected', 'message' => $e->getMessage()]) . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
