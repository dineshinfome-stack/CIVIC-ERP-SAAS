<?php

/**
 * Real multi-process concurrency counterpart for postTransfer() - proves
 * the fixed (warehouse_id, product_id)-ascending lock order prevents
 * opposite-direction deadlocks, and that exact-retry/conflict resolution
 * for transfers holds under genuine contention.
 *
 * Usage: php post_transfer_process.php <companyId> <productId> <unitId>
 *        <quantity> <fromWarehouseId> <toWarehouseId> <sourceDocumentType>
 *        <sourceDocumentId> <sourceLineType> <sourceLineId> <occurredAt>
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

[$script, $companyId, $productId, $unitId, $quantity, $fromWarehouseId, $toWarehouseId, $sourceDocumentType, $sourceDocumentId, $sourceLineType, $sourceLineId, $occurredAt] = array_pad($argv, 12, null);

try {
    App\Support\Testing\DatabaseSafetyGuard::ensureSafeToDestroy();
    $summary = App\Support\Testing\DatabaseSafetyGuard::resolvedEnvironmentSummary();
    fwrite(STDERR, sprintf("[env-check] app_env=%s connection=%s database=%s host=%s\n", $summary['app_env'], $summary['connection'], $summary['database'], $summary['host']));
} catch (\App\Support\Testing\UnsafeTestDatabaseException $e) {
    fwrite(STDERR, "Refusing to run: {$e->getMessage()}\n");
    exit(1);
}

try {
    $request = new App\Support\Inventory\TransferRequest(
        (int) $companyId,
        (int) $productId,
        (int) $unitId,
        \Brick\Math\BigDecimal::of($quantity),
        (int) $fromWarehouseId,
        null,
        (int) $toWarehouseId,
        null,
        $sourceDocumentType,
        (int) $sourceDocumentId,
        $sourceLineType,
        (int) $sourceLineId,
        new DateTimeImmutable($occurredAt)
    );

    $result = $app->make(App\Services\InventoryPostingService::class)->postTransfer($request);

    echo json_encode(['outcome' => 'success', 'group_id' => $result->group->id, 'outbound_id' => $result->outboundMovement->id, 'inbound_id' => $result->inboundMovement->id]) . "\n";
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
