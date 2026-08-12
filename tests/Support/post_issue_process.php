<?php

/**
 * Real multi-process concurrency counterpart to post_receipt_process.php,
 * for postIssue() - used to prove negative-stock policy behaves
 * correctly under genuine contention (exactly enough concurrent issues
 * succeed to exhaust available quantity, the rest are cleanly rejected).
 *
 * Usage: php post_issue_process.php <companyId> <productId> <warehouseId>
 *        <unitId> <quantity> <sourceDocumentType> <sourceDocumentId>
 *        <sourceLineType> <sourceLineId> <occurredAt> [binId]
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

[$script, $companyId, $productId, $warehouseId, $unitId, $quantity, $sourceDocumentType, $sourceDocumentId, $sourceLineType, $sourceLineId, $occurredAt, $binId] = array_pad($argv, 12, null);

try {
    App\Support\Testing\DatabaseSafetyGuard::ensureSafeToDestroy();
    $summary = App\Support\Testing\DatabaseSafetyGuard::resolvedEnvironmentSummary();
    fwrite(STDERR, sprintf("[env-check] app_env=%s connection=%s database=%s host=%s\n", $summary['app_env'], $summary['connection'], $summary['database'], $summary['host']));
} catch (\App\Support\Testing\UnsafeTestDatabaseException $e) {
    fwrite(STDERR, "Refusing to run: {$e->getMessage()}\n");
    exit(1);
}

try {
    $request = new App\Support\Inventory\PostingRequest(
        (int) $companyId,
        (int) $productId,
        (int) $warehouseId,
        $binId !== null ? (int) $binId : null,
        (int) $unitId,
        \Brick\Math\BigDecimal::of($quantity),
        $sourceDocumentType,
        (int) $sourceDocumentId,
        $sourceLineType,
        (int) $sourceLineId,
        new DateTimeImmutable($occurredAt)
    );

    $movement = $app->make(App\Services\InventoryPostingService::class)->postIssue($request);

    echo json_encode(['outcome' => 'success', 'movement_id' => $movement->id]) . "\n";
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
