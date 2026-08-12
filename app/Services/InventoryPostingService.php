<?php

namespace App\Services;

use App\Exceptions\Inventory\InventoryNotActiveException;
use App\Exceptions\Inventory\InventoryValidationException;
use App\Exceptions\Inventory\PostingConflictException;
use App\Models\InventorySetting;
use App\Models\ProductInventorySetting;
use App\Models\StockBinPosition;
use App\Models\StockMovement;
use App\Models\StockPosition;
use App\Models\StockPostingGroup;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Support\Inventory\PostingGroupResult;
use App\Support\Inventory\PostingRequest;
use App\Support\Inventory\TransferRequest;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md). Modeled on
 * App\Services\DocumentNumberService's proven concurrency-safe pattern:
 * row-locked, no internal retry loop (retry is the outer transaction
 * owner's job via RECOMMENDED_RETRY_ATTEMPTS). Not integrated with any
 * existing controller, observer, or scheduled job - callable only from
 * tests and explicit internal tooling.
 *
 * Only pure syntax/value-object validation (enforced by
 * PostingRequest/TransferRequest's own constructors) happens before a
 * transaction opens. Every check that depends on another row's current
 * state is repeated, under lock, inside the transaction, in a fixed
 * global order: inventory_settings -> product_inventory_settings ->
 * warehouses -> warehouse_bins -> stock_positions -> stock_bin_positions.
 *
 * Exact retry contract: a source-identity collision whose existing row's
 * canonical payload matches the incoming request field-for-field returns
 * that row/result normally - never an exception. A collision with a
 * materially different payload throws PostingConflictException, the only
 * externally-visible outcome a collision can produce.
 */
class InventoryPostingService
{
    public const RECOMMENDED_RETRY_ATTEMPTS = 5;

    /**
     * Named checkpoints a test may force this service to fail at via
     * Tests\Support\PostingFaultInjector, to prove atomicity beyond what a
     * pre-transaction validation rejection can prove (docs/erp/phase-1b/
     * review-gate-report.md "Atomicity proof"). See injectTestFault().
     */
    private const FAULT_MOVEMENT_INSERTED = 'movement_inserted';
    private const FAULT_WAREHOUSE_POSITION_SAVED = 'warehouse_position_saved';
    private const FAULT_LEG_OUTBOUND_INSERTED = 'leg_outbound_inserted';
    private const FAULT_BEFORE_COMMIT = 'before_commit';

    public function postReceipt(PostingRequest $request): StockMovement
    {
        if ($request->reasonId !== null) {
            throw new InventoryValidationException('reasonId must not be supplied to postReceipt().');
        }

        return $this->postSingle($request, StockMovement::TYPE_RECEIPT, $request->quantity);
    }

    public function postIssue(PostingRequest $request): StockMovement
    {
        if ($request->reasonId !== null) {
            throw new InventoryValidationException('reasonId must not be supplied to postIssue().');
        }

        return $this->postSingle($request, StockMovement::TYPE_ISSUE, $request->quantity->negated());
    }

    public function postAdjustment(PostingRequest $request, bool $isIncrease): StockMovement
    {
        if ($request->reasonId === null) {
            throw new InventoryValidationException('reasonId is required for postAdjustment().');
        }

        $signedQuantity = $isIncrease ? $request->quantity : $request->quantity->negated();

        return $this->postSingle($request, StockMovement::TYPE_ADJUSTMENT, $signedQuantity);
    }

    /**
     * Ordinary, non-grouped movement only. Refuses outright, before any
     * transaction opens, anything belonging to a posting group - the
     * structural guarantee that no path capable of a single, unpaired
     * reversal can ever touch a transfer leg.
     */
    public function reverse(StockMovement $original, string $reason): StockMovement
    {
        if ($original->posting_group_id !== null) {
            throw new InventoryValidationException("Movement {$original->id} belongs to a posting group - use reverseTransferGroup() instead.");
        }

        if ($original->movement_type === StockMovement::TYPE_REVERSAL) {
            throw new InventoryValidationException("Movement {$original->id} is itself a reversal and cannot be reversed.");
        }

        return DB::transaction(function () use ($original, $reason) {
            $locked = StockMovement::withoutGlobalScopes()
                ->where('company_id', $original->company_id)
                ->where('id', $original->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new InventoryValidationException("Movement {$original->id} no longer exists.");
            }

            if ($locked->posting_group_id !== null) {
                throw new InventoryValidationException("Movement {$original->id} belongs to a posting group - use reverseTransferGroup() instead.");
            }

            if ($locked->movement_type === StockMovement::TYPE_REVERSAL) {
                throw new InventoryValidationException("Movement {$original->id} is itself a reversal and cannot be reversed.");
            }

            $companySettings = $this->lockInventorySettings($locked->company_id);
            $productSettings = $this->lockProductInventorySettings($locked->company_id, $locked->product_id);

            $signedQuantity = BigDecimal::of($locked->quantity)->negated();

            $canonical = [
                'movement_type' => StockMovement::TYPE_REVERSAL,
                'posting_leg' => StockMovement::LEG_REVERSAL,
                'product_id' => $locked->product_id,
                'warehouse_id' => $locked->warehouse_id,
                'bin_id' => $locked->bin_id,
                'unit_id' => $locked->unit_id,
                'quantity' => $signedQuantity,
                'reason_id' => null,
                'occurred_at' => now()->toDateString(),
                'source_document_type' => $locked->source_document_type,
                'source_document_id' => $locked->source_document_id,
                'source_line_type' => $locked->source_line_type,
                'source_line_id' => $locked->source_line_id,
            ];

            $insertAttributes = $canonical + [
                'company_id' => $locked->company_id,
                'posting_group_id' => null,
                'posting_key' => "reversal:{$locked->id}",
                'reverses_movement_id' => $locked->id,
                'posted_at' => now(),
                'posted_by' => null,
                'note' => $reason,
            ];

            [$movement, $isFreshInsert] = $this->insertMovementOrResolveCollision($locked->company_id, $insertAttributes, $canonical);

            if ($isFreshInsert) {
                $this->injectTestFault(self::FAULT_MOVEMENT_INSERTED);

                $this->applyPositionUpdate(
                    $locked->company_id,
                    $locked->product_id,
                    $locked->warehouse_id,
                    $locked->bin_id,
                    $signedQuantity,
                    $movement->id,
                    $productSettings,
                    $companySettings
                );
            }

            $this->injectTestFault(self::FAULT_BEFORE_COMMIT);

            return $movement;
        }, self::RECOMMENDED_RETRY_ATTEMPTS);
    }

    public function postTransfer(TransferRequest $request): PostingGroupResult
    {
        return DB::transaction(function () use ($request) {
            $companySettings = $this->lockInventorySettings($request->companyId);
            $productSettings = $this->lockProductInventorySettings($request->companyId, $request->productId);

            if ((int) $productSettings->inventory_unit_id !== $request->unitId) {
                throw new InventoryValidationException("Unit {$request->unitId} does not match product {$request->productId}'s canonical inventory unit.");
            }

            [$fromWarehouse, $toWarehouse] = $this->lockWarehousePairAscending(
                $request->companyId,
                $request->fromWarehouseId,
                $request->toWarehouseId
            );

            $this->validateBinRequirement($fromWarehouse, $request->fromBinId);
            $this->validateBinRequirement($toWarehouse, $request->toBinId);

            $fromBin = $request->fromBinId !== null
                ? $this->lockAndValidateBin($request->companyId, $fromWarehouse, $request->fromBinId)
                : null;
            $toBin = $request->toBinId !== null
                ? $this->lockAndValidateBin($request->companyId, $toWarehouse, $request->toBinId)
                : null;

            $groupKey = sprintf(
                'transfer|src:%s:%d:%s:%d',
                $request->sourceDocumentType,
                $request->sourceDocumentId,
                $request->sourceLineType,
                $request->sourceLineId
            );

            $canonicalGroup = [
                'product_id' => $request->productId,
                'unit_id' => $request->unitId,
                'quantity' => $request->quantity,
                'from_warehouse_id' => $request->fromWarehouseId,
                'from_bin_id' => $request->fromBinId,
                'to_warehouse_id' => $request->toWarehouseId,
                'to_bin_id' => $request->toBinId,
                'occurred_at' => $request->occurredAt->format('Y-m-d'),
                'source_document_type' => $request->sourceDocumentType,
                'source_document_id' => $request->sourceDocumentId,
                'source_line_type' => $request->sourceLineType,
                'source_line_id' => $request->sourceLineId,
            ];

            try {
                $group = StockPostingGroup::create([
                    'company_id' => $request->companyId,
                    'group_type' => StockPostingGroup::GROUP_TYPE_TRANSFER,
                    'group_key' => $groupKey,
                    'reverses_posting_group_id' => null,
                    'source_document_type' => $request->sourceDocumentType,
                    'source_document_id' => $request->sourceDocumentId,
                ]);
            } catch (QueryException $e) {
                if (!$this->isDuplicateKeyViolation($e)) {
                    throw $e;
                }

                $existingGroup = StockPostingGroup::withoutGlobalScopes()
                    ->where('company_id', $request->companyId)
                    ->where('group_key', $groupKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingGroup === null) {
                    throw $e;
                }

                return $this->resolveExistingTransferGroup($existingGroup, $canonicalGroup);
            }

            $outboundKey = sprintf('leg:outbound|src:%s:%d:%s:%d', $request->sourceDocumentType, $request->sourceDocumentId, $request->sourceLineType, $request->sourceLineId);
            $inboundKey = sprintf('leg:inbound|src:%s:%d:%s:%d', $request->sourceDocumentType, $request->sourceDocumentId, $request->sourceLineType, $request->sourceLineId);

            try {
                $outbound = StockMovement::create([
                    'company_id' => $request->companyId,
                    'movement_type' => StockMovement::TYPE_TRANSFER,
                    'posting_leg' => StockMovement::LEG_OUTBOUND,
                    'product_id' => $request->productId,
                    'warehouse_id' => $request->fromWarehouseId,
                    'bin_id' => $request->fromBinId,
                    'unit_id' => $request->unitId,
                    'reason_id' => null,
                    'quantity' => (string) $request->quantity->negated(),
                    'source_document_type' => $request->sourceDocumentType,
                    'source_document_id' => $request->sourceDocumentId,
                    'source_line_type' => $request->sourceLineType,
                    'source_line_id' => $request->sourceLineId,
                    'posting_group_id' => $group->id,
                    'posting_key' => $outboundKey,
                    'reverses_movement_id' => null,
                    'occurred_at' => $request->occurredAt->format('Y-m-d'),
                    'posted_at' => now(),
                    'posted_by' => $request->actorUserId,
                    'note' => $request->note,
                ]);

                $this->injectTestFault(self::FAULT_LEG_OUTBOUND_INSERTED);

                $inbound = StockMovement::create([
                    'company_id' => $request->companyId,
                    'movement_type' => StockMovement::TYPE_TRANSFER,
                    'posting_leg' => StockMovement::LEG_INBOUND,
                    'product_id' => $request->productId,
                    'warehouse_id' => $request->toWarehouseId,
                    'bin_id' => $request->toBinId,
                    'unit_id' => $request->unitId,
                    'reason_id' => null,
                    'quantity' => (string) $request->quantity,
                    'source_document_type' => $request->sourceDocumentType,
                    'source_document_id' => $request->sourceDocumentId,
                    'source_line_type' => $request->sourceLineType,
                    'source_line_id' => $request->sourceLineId,
                    'posting_group_id' => $group->id,
                    'posting_key' => $inboundKey,
                    'reverses_movement_id' => null,
                    'occurred_at' => $request->occurredAt->format('Y-m-d'),
                    'posted_at' => now(),
                    'posted_by' => $request->actorUserId,
                    'note' => $request->note,
                ]);
            } catch (QueryException $e) {
                throw new InventoryValidationException('Unexpected conflict creating transfer legs.', previous: $e);
            }

            $this->applyPositionUpdatesAscendingByWarehouse([
                [
                    'warehouseId' => $request->fromWarehouseId,
                    'binId' => $request->fromBinId,
                    'quantity' => $request->quantity->negated(),
                    'movementId' => $outbound->id,
                ],
                [
                    'warehouseId' => $request->toWarehouseId,
                    'binId' => $request->toBinId,
                    'quantity' => $request->quantity,
                    'movementId' => $inbound->id,
                ],
            ], $request->companyId, $request->productId, $productSettings, $companySettings);

            $this->injectTestFault(self::FAULT_BEFORE_COMMIT);

            return new PostingGroupResult($group, $outbound, $inbound);
        }, self::RECOMMENDED_RETRY_ATTEMPTS);
    }

    /**
     * The only supported way to reverse a transfer - always both legs,
     * atomically, in one transaction. No public/service path can reverse
     * only one transfer leg: reverse() refuses anything group-linked, and
     * this is the only method capable of writing a reverses_movement_id
     * against a group-linked movement.
     */
    public function reverseTransferGroup(StockPostingGroup $original, string $reason): PostingGroupResult
    {
        if (!$original->isTransfer()) {
            throw new InventoryValidationException("Group {$original->id} is not a transfer group.");
        }

        if ($original->reverses_posting_group_id !== null) {
            throw new InventoryValidationException("Group {$original->id} is itself a reversal group and cannot be reversed.");
        }

        return DB::transaction(function () use ($original, $reason) {
            $lockedGroup = StockPostingGroup::withoutGlobalScopes()
                ->where('company_id', $original->company_id)
                ->where('id', $original->id)
                ->lockForUpdate()
                ->first();

            if ($lockedGroup === null) {
                throw new InventoryValidationException("Group {$original->id} no longer exists.");
            }

            if (!$lockedGroup->isTransfer()) {
                throw new InventoryValidationException("Group {$original->id} is not a transfer group.");
            }

            if ($lockedGroup->reverses_posting_group_id !== null) {
                throw new InventoryValidationException("Group {$original->id} is itself a reversal group and cannot be reversed.");
            }

            $legs = StockMovement::withoutGlobalScopes()
                ->where('company_id', $lockedGroup->company_id)
                ->where('posting_group_id', $lockedGroup->id)
                ->orderBy('warehouse_id')
                ->lockForUpdate()
                ->get();

            $originalOutbound = $legs->firstWhere('posting_leg', StockMovement::LEG_OUTBOUND);
            $originalInbound = $legs->firstWhere('posting_leg', StockMovement::LEG_INBOUND);

            if ($originalOutbound === null || $originalInbound === null) {
                throw new RuntimeException("Corrupt transfer group {$lockedGroup->id}: missing a leg.");
            }

            $companySettings = $this->lockInventorySettings($lockedGroup->company_id);
            $productSettings = $this->lockProductInventorySettings($lockedGroup->company_id, $originalOutbound->product_id);

            $groupKey = "reversal:{$lockedGroup->id}";

            try {
                $reversalGroup = StockPostingGroup::create([
                    'company_id' => $lockedGroup->company_id,
                    'group_type' => StockPostingGroup::GROUP_TYPE_TRANSFER,
                    'group_key' => $groupKey,
                    'reverses_posting_group_id' => $lockedGroup->id,
                    'source_document_type' => $lockedGroup->source_document_type,
                    'source_document_id' => $lockedGroup->source_document_id,
                ]);
            } catch (QueryException $e) {
                if (!$this->isDuplicateKeyViolation($e)) {
                    throw $e;
                }

                $existingReversalGroup = StockPostingGroup::withoutGlobalScopes()
                    ->where('company_id', $lockedGroup->company_id)
                    ->where('reverses_posting_group_id', $lockedGroup->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingReversalGroup === null) {
                    throw $e;
                }

                $existingLegs = StockMovement::withoutGlobalScopes()
                    ->where('company_id', $lockedGroup->company_id)
                    ->where('posting_group_id', $existingReversalGroup->id)
                    ->get();

                $existingOutboundReversal = $existingLegs->firstWhere('reverses_movement_id', $originalOutbound->id);
                $existingInboundReversal = $existingLegs->firstWhere('reverses_movement_id', $originalInbound->id);

                if ($existingOutboundReversal === null || $existingInboundReversal === null) {
                    throw new RuntimeException("Corrupt reversal group {$existingReversalGroup->id} for original {$lockedGroup->id}.");
                }

                return new PostingGroupResult($existingReversalGroup, $existingOutboundReversal, $existingInboundReversal);
            }

            $outboundQty = BigDecimal::of($originalOutbound->quantity)->negated();
            $inboundQty = BigDecimal::of($originalInbound->quantity)->negated();

            try {
                $reversalOutbound = StockMovement::create([
                    'company_id' => $lockedGroup->company_id,
                    'movement_type' => StockMovement::TYPE_REVERSAL,
                    'posting_leg' => StockMovement::LEG_REVERSAL,
                    'product_id' => $originalOutbound->product_id,
                    'warehouse_id' => $originalOutbound->warehouse_id,
                    'bin_id' => $originalOutbound->bin_id,
                    'unit_id' => $originalOutbound->unit_id,
                    'reason_id' => null,
                    'quantity' => (string) $outboundQty,
                    'source_document_type' => $originalOutbound->source_document_type,
                    'source_document_id' => $originalOutbound->source_document_id,
                    'source_line_type' => $originalOutbound->source_line_type,
                    'source_line_id' => $originalOutbound->source_line_id,
                    'posting_group_id' => $reversalGroup->id,
                    'posting_key' => "reversal:{$originalOutbound->id}",
                    'reverses_movement_id' => $originalOutbound->id,
                    'occurred_at' => now()->toDateString(),
                    'posted_at' => now(),
                    'posted_by' => null,
                    'note' => $reason,
                ]);

                $this->injectTestFault(self::FAULT_LEG_OUTBOUND_INSERTED);

                $reversalInbound = StockMovement::create([
                    'company_id' => $lockedGroup->company_id,
                    'movement_type' => StockMovement::TYPE_REVERSAL,
                    'posting_leg' => StockMovement::LEG_REVERSAL,
                    'product_id' => $originalInbound->product_id,
                    'warehouse_id' => $originalInbound->warehouse_id,
                    'bin_id' => $originalInbound->bin_id,
                    'unit_id' => $originalInbound->unit_id,
                    'reason_id' => null,
                    'quantity' => (string) $inboundQty,
                    'source_document_type' => $originalInbound->source_document_type,
                    'source_document_id' => $originalInbound->source_document_id,
                    'source_line_type' => $originalInbound->source_line_type,
                    'source_line_id' => $originalInbound->source_line_id,
                    'posting_group_id' => $reversalGroup->id,
                    'posting_key' => "reversal:{$originalInbound->id}",
                    'reverses_movement_id' => $originalInbound->id,
                    'occurred_at' => now()->toDateString(),
                    'posted_at' => now(),
                    'posted_by' => null,
                    'note' => $reason,
                ]);
            } catch (QueryException $e) {
                throw new InventoryValidationException('Unexpected conflict creating transfer reversal legs.', previous: $e);
            }

            $this->applyPositionUpdatesAscendingByWarehouse([
                [
                    'warehouseId' => $originalOutbound->warehouse_id,
                    'binId' => $originalOutbound->bin_id,
                    'quantity' => $outboundQty,
                    'movementId' => $reversalOutbound->id,
                ],
                [
                    'warehouseId' => $originalInbound->warehouse_id,
                    'binId' => $originalInbound->bin_id,
                    'quantity' => $inboundQty,
                    'movementId' => $reversalInbound->id,
                ],
            ], $lockedGroup->company_id, $originalOutbound->product_id, $productSettings, $companySettings);

            $this->injectTestFault(self::FAULT_BEFORE_COMMIT);

            return new PostingGroupResult($reversalGroup, $reversalOutbound, $reversalInbound);
        }, self::RECOMMENDED_RETRY_ATTEMPTS);
    }

    // ---------------------------------------------------------------
    // Shared single-movement posting path (postReceipt/postIssue/postAdjustment)
    // ---------------------------------------------------------------

    private function postSingle(PostingRequest $request, string $movementType, BigDecimal $signedQuantity): StockMovement
    {
        return DB::transaction(function () use ($request, $movementType, $signedQuantity) {
            $companySettings = $this->lockInventorySettings($request->companyId);
            $productSettings = $this->lockProductInventorySettings($request->companyId, $request->productId);

            if ((int) $productSettings->inventory_unit_id !== $request->unitId) {
                throw new InventoryValidationException("Unit {$request->unitId} does not match product {$request->productId}'s canonical inventory unit.");
            }

            if ($movementType === StockMovement::TYPE_ADJUSTMENT) {
                $reasonExists = DB::table('purchase_stock_adjustment_reasons')
                    ->where('company_id', $request->companyId)
                    ->where('id', $request->reasonId)
                    ->exists();

                if (!$reasonExists) {
                    throw new InventoryValidationException("Adjustment reason {$request->reasonId} does not belong to company {$request->companyId} or does not exist.");
                }
            }

            $warehouse = $this->lockWarehouse($request->companyId, $request->warehouseId);
            $this->validateBinRequirement($warehouse, $request->binId);

            if ($request->binId !== null) {
                $this->lockAndValidateBin($request->companyId, $warehouse, $request->binId);
            }

            $postingKey = sprintf(
                'leg:single|src:%s:%d:%s:%d',
                $request->sourceDocumentType,
                $request->sourceDocumentId,
                $request->sourceLineType,
                $request->sourceLineId
            );

            $canonical = [
                'movement_type' => $movementType,
                'posting_leg' => StockMovement::LEG_SINGLE,
                'product_id' => $request->productId,
                'warehouse_id' => $request->warehouseId,
                'bin_id' => $request->binId,
                'unit_id' => $request->unitId,
                'quantity' => $signedQuantity,
                'reason_id' => $request->reasonId,
                'occurred_at' => $request->occurredAt->format('Y-m-d'),
                'source_document_type' => $request->sourceDocumentType,
                'source_document_id' => $request->sourceDocumentId,
                'source_line_type' => $request->sourceLineType,
                'source_line_id' => $request->sourceLineId,
            ];

            $insertAttributes = $canonical + [
                'company_id' => $request->companyId,
                'posting_group_id' => null,
                'posting_key' => $postingKey,
                'reverses_movement_id' => null,
                'posted_at' => now(),
                'posted_by' => $request->actorUserId,
                'note' => $request->note,
            ];

            [$movement, $isFreshInsert] = $this->insertMovementOrResolveCollision($request->companyId, $insertAttributes, $canonical);

            if ($isFreshInsert) {
                $this->injectTestFault(self::FAULT_MOVEMENT_INSERTED);

                $this->applyPositionUpdate(
                    $request->companyId,
                    $request->productId,
                    $request->warehouseId,
                    $request->binId,
                    $signedQuantity,
                    $movement->id,
                    $productSettings,
                    $companySettings
                );
            }

            $this->injectTestFault(self::FAULT_BEFORE_COMMIT);

            return $movement;
        }, self::RECOMMENDED_RETRY_ATTEMPTS);
    }

    // ---------------------------------------------------------------
    // Locking / validation helpers - fixed global order
    // ---------------------------------------------------------------

    private function lockInventorySettings(int $companyId): InventorySetting
    {
        $settings = InventorySetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->lockForUpdate()
            ->first();

        if ($settings === null || $settings->lifecycle_state !== InventorySetting::STATE_ACTIVE) {
            throw new InventoryNotActiveException("Company {$companyId}'s inventory ledger is not active.");
        }

        return $settings;
    }

    private function lockProductInventorySettings(int $companyId, int $productId): ProductInventorySetting
    {
        $settings = ProductInventorySetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->first();

        if ($settings === null) {
            throw new InventoryValidationException("No product_inventory_settings row exists for product {$productId} in company {$companyId} - run inventory:prepare-company first.");
        }

        return $settings;
    }

    private function lockWarehouse(int $companyId, int $warehouseId): Warehouse
    {
        $warehouse = Warehouse::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('id', $warehouseId)
            ->lockForUpdate()
            ->first();

        if ($warehouse === null) {
            throw new InventoryValidationException("Warehouse {$warehouseId} does not belong to company {$companyId} or does not exist.");
        }

        if (!$warehouse->isActive()) {
            throw new InventoryValidationException("Warehouse {$warehouseId} is not active.");
        }

        return $warehouse;
    }

    /**
     * @return array{0: Warehouse, 1: Warehouse} [fromWarehouse, toWarehouse], locked in ascending-id order internally regardless of logical direction.
     */
    private function lockWarehousePairAscending(int $companyId, int $fromWarehouseId, int $toWarehouseId): array
    {
        $ids = [$fromWarehouseId, $toWarehouseId];
        sort($ids);

        $locked = [];
        foreach ($ids as $id) {
            $locked[$id] = $this->lockWarehouse($companyId, $id);
        }

        return [$locked[$fromWarehouseId], $locked[$toWarehouseId]];
    }

    private function validateBinRequirement(Warehouse $warehouse, ?int $binId): void
    {
        if ($warehouse->isBinTrackingEnabled()) {
            if ($binId === null) {
                throw new InventoryValidationException("Warehouse {$warehouse->id} requires a bin - none supplied.");
            }
        } elseif ($binId !== null) {
            throw new InventoryValidationException("Warehouse {$warehouse->id} does not track bins - a bin must not be supplied.");
        }
    }

    private function lockAndValidateBin(int $companyId, Warehouse $warehouse, int $binId): WarehouseBin
    {
        $bin = WarehouseBin::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('id', $binId)
            ->lockForUpdate()
            ->first();

        if ($bin === null || (int) $bin->warehouse_id !== (int) $warehouse->id) {
            throw new InventoryValidationException("Bin {$binId} does not belong to warehouse {$warehouse->id} or does not exist.");
        }

        if (!$bin->isActive()) {
            throw new InventoryValidationException("Bin {$binId} is not active.");
        }

        return $bin;
    }

    // ---------------------------------------------------------------
    // Idempotency / exact-retry / conflict resolution
    // ---------------------------------------------------------------

    /**
     * @param array<string, mixed> $insertAttributes
     * @param array<string, mixed> $canonical
     * @return array{0: StockMovement, 1: bool} [$movement, $isFreshInsert]
     */
    private function insertMovementOrResolveCollision(int $companyId, array $insertAttributes, array $canonical): array
    {
        try {
            $movement = StockMovement::create($insertAttributes);

            return [$movement, true];
        } catch (QueryException $e) {
            if (!$this->isDuplicateKeyViolation($e)) {
                throw $e;
            }

            $existing = $this->findCollidingMovement($companyId, $insertAttributes);

            if ($existing === null) {
                throw $e;
            }

            $differences = $this->compareCanonicalPayload($existing, $canonical);

            if ($differences === []) {
                return [$existing, false];
            }

            throw new PostingConflictException(
                'A conflicting posting already exists for this source identity: ' . implode(', ', $differences) . ' differ.',
                $existing,
                $differences
            );
        }
    }

    private function findCollidingMovement(int $companyId, array $attrs): ?StockMovement
    {
        return StockMovement::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where(function ($query) use ($attrs) {
                $query->where('posting_key', $attrs['posting_key']);

                if (($attrs['reverses_movement_id'] ?? null) !== null) {
                    $query->orWhere('reverses_movement_id', $attrs['reverses_movement_id']);
                } else {
                    $query->orWhere(function ($inner) use ($attrs) {
                        $inner->where('source_document_type', $attrs['source_document_type'])
                            ->where('source_document_id', $attrs['source_document_id'])
                            ->where('source_line_type', $attrs['source_line_type'])
                            ->where('source_line_id', $attrs['source_line_id'])
                            ->where('posting_leg', $attrs['posting_leg']);
                    });
                }
            })
            ->lockForUpdate()
            ->first();
    }

    /**
     * The canonical-payload comparison (docs/erp/phase-1b/
     * posting-service-proposal.md "Exact retry vs. conflicting retry").
     * `posted_at`, `posted_by`, and `note` deliberately never participate.
     *
     * @param array<string, mixed> $canonical
     * @return string[]
     */
    private function compareCanonicalPayload(StockMovement $existing, array $canonical): array
    {
        $diff = [];

        if ($existing->movement_type !== $canonical['movement_type']) {
            $diff[] = 'movement_type';
        }

        if ($existing->posting_leg !== $canonical['posting_leg']) {
            $diff[] = 'posting_leg';
        }

        if ((int) $existing->product_id !== (int) $canonical['product_id']) {
            $diff[] = 'product_id';
        }

        if ((int) $existing->warehouse_id !== (int) $canonical['warehouse_id']) {
            $diff[] = 'warehouse_id';
        }

        if ($existing->bin_id !== $canonical['bin_id']) {
            $diff[] = 'bin_id';
        }

        if ((int) $existing->unit_id !== (int) $canonical['unit_id']) {
            $diff[] = 'unit_id';
        }

        if (!BigDecimal::of($existing->quantity)->isEqualTo($canonical['quantity'])) {
            $diff[] = 'quantity';
        }

        if ($existing->reason_id !== $canonical['reason_id']) {
            $diff[] = 'reason_id';
        }

        if ($existing->occurred_at->format('Y-m-d') !== $canonical['occurred_at']) {
            $diff[] = 'occurred_at';
        }

        if ($existing->source_document_type !== $canonical['source_document_type']) {
            $diff[] = 'source_document_type';
        }

        if ((int) $existing->source_document_id !== (int) $canonical['source_document_id']) {
            $diff[] = 'source_document_id';
        }

        if ($existing->source_line_type !== $canonical['source_line_type']) {
            $diff[] = 'source_line_type';
        }

        if ((int) $existing->source_line_id !== (int) $canonical['source_line_id']) {
            $diff[] = 'source_line_id';
        }

        return $diff;
    }

    /**
     * @param array<string, mixed> $canonical
     */
    private function resolveExistingTransferGroup(StockPostingGroup $existingGroup, array $canonical): PostingGroupResult
    {
        $legs = StockMovement::withoutGlobalScopes()
            ->where('company_id', $existingGroup->company_id)
            ->where('posting_group_id', $existingGroup->id)
            ->get();

        $outbound = $legs->firstWhere('posting_leg', StockMovement::LEG_OUTBOUND);
        $inbound = $legs->firstWhere('posting_leg', StockMovement::LEG_INBOUND);

        if ($outbound === null || $inbound === null) {
            throw new RuntimeException("Corrupt transfer group {$existingGroup->id}: missing a leg.");
        }

        $differences = $this->compareCanonicalTransferPayload($outbound, $inbound, $canonical);

        if ($differences === []) {
            return new PostingGroupResult($existingGroup, $outbound, $inbound);
        }

        throw new PostingConflictException(
            'A conflicting transfer already exists for this source identity: ' . implode(', ', $differences) . ' differ.',
            new PostingGroupResult($existingGroup, $outbound, $inbound),
            $differences
        );
    }

    /**
     * Group-level comparison (docs/erp/phase-1b/posting-service-proposal.md
     * "Transfer conflict comparison happens at the group level, not per
     * leg") - both legs of the existing group are compared against the
     * full incoming TransferRequest as a single unit.
     *
     * @param array<string, mixed> $canonical
     * @return string[]
     */
    private function compareCanonicalTransferPayload(StockMovement $outbound, StockMovement $inbound, array $canonical): array
    {
        $diff = [];

        if ((int) $outbound->product_id !== (int) $canonical['product_id']) {
            $diff[] = 'product_id';
        }

        if ((int) $outbound->unit_id !== (int) $canonical['unit_id']) {
            $diff[] = 'unit_id';
        }

        if (!BigDecimal::of($outbound->quantity)->abs()->isEqualTo($canonical['quantity'])) {
            $diff[] = 'quantity';
        }

        if ((int) $outbound->warehouse_id !== (int) $canonical['from_warehouse_id']) {
            $diff[] = 'from_warehouse_id';
        }

        if ($outbound->bin_id !== $canonical['from_bin_id']) {
            $diff[] = 'from_bin_id';
        }

        if ((int) $inbound->warehouse_id !== (int) $canonical['to_warehouse_id']) {
            $diff[] = 'to_warehouse_id';
        }

        if ($inbound->bin_id !== $canonical['to_bin_id']) {
            $diff[] = 'to_bin_id';
        }

        if ($outbound->occurred_at->format('Y-m-d') !== $canonical['occurred_at']) {
            $diff[] = 'occurred_at';
        }

        if ($outbound->source_document_type !== $canonical['source_document_type']) {
            $diff[] = 'source_document_type';
        }

        if ((int) $outbound->source_document_id !== (int) $canonical['source_document_id']) {
            $diff[] = 'source_document_id';
        }

        if ($outbound->source_line_type !== $canonical['source_line_type']) {
            $diff[] = 'source_line_type';
        }

        if ((int) $outbound->source_line_id !== (int) $canonical['source_line_id']) {
            $diff[] = 'source_line_id';
        }

        return $diff;
    }

    // ---------------------------------------------------------------
    // Position projection updates - absent-position concurrency
    // ---------------------------------------------------------------

    /**
     * Applies multiple position updates in ascending-warehouse-id order,
     * regardless of the order their movements were created in - the same
     * fixed ordering rule used for locking the warehouse rows themselves,
     * so two concurrent transfers touching overlapping warehouses can
     * never lock position rows in opposite orders.
     *
     * @param array<int, array{warehouseId: int, binId: ?int, quantity: BigDecimal, movementId: int}> $jobs
     */
    private function applyPositionUpdatesAscendingByWarehouse(
        array $jobs,
        int $companyId,
        int $productId,
        ProductInventorySetting $productSettings,
        InventorySetting $companySettings
    ): void {
        usort($jobs, static fn (array $a, array $b): int => $a['warehouseId'] <=> $b['warehouseId']);

        foreach ($jobs as $job) {
            $this->applyPositionUpdate(
                $companyId,
                $productId,
                $job['warehouseId'],
                $job['binId'],
                $job['quantity'],
                $job['movementId'],
                $productSettings,
                $companySettings
            );
        }
    }

    /**
     * Both the warehouse-level position and (when a bin is involved) the
     * bin-level position are locked and their resulting quantities computed
     * before either is validated or saved. This closes a real gap: a
     * warehouse can carry sufficient aggregate stock while the specific bin
     * a movement targets does not, so the block policy must be checked
     * against both tiers, not just the warehouse aggregate. Validation runs
     * before any write, so a rejection here leaves both rows exactly as
     * locked (unmodified) and the caller's DB::transaction() rolls back the
     * movement insert that already happened - no partial projection state
     * is ever persisted.
     */
    private function applyPositionUpdate(
        int $companyId,
        int $productId,
        int $warehouseId,
        ?int $binId,
        BigDecimal $signedQuantity,
        int $movementId,
        ProductInventorySetting $productSettings,
        InventorySetting $companySettings
    ): void {
        $position = $this->lockOrCreatePosition($companyId, $productId, $warehouseId);
        $newQuantity = BigDecimal::of($position->quantity_on_hand)->plus($signedQuantity);

        $binPosition = null;
        $newBinQuantity = null;

        if ($binId !== null) {
            $binPosition = $this->lockOrCreateBinPosition($companyId, $productId, $warehouseId, $binId);
            $newBinQuantity = BigDecimal::of($binPosition->quantity_on_hand)->plus($signedQuantity);
        }

        $this->enforceNegativeStockPolicy($newQuantity, $productSettings, $companySettings);

        if ($newBinQuantity !== null) {
            $this->enforceNegativeStockPolicy($newBinQuantity, $productSettings, $companySettings);
        }

        $position->quantity_on_hand = (string) $newQuantity;
        $position->last_movement_id = $movementId;
        $position->save();

        if ($binPosition !== null) {
            $this->injectTestFault(self::FAULT_WAREHOUSE_POSITION_SAVED);

            $binPosition->quantity_on_hand = (string) $newBinQuantity;
            $binPosition->last_movement_id = $movementId;
            $binPosition->save();
        }
    }

    /**
     * Insert-or-fall-through-to-locked-select (docs/erp/phase-1b/
     * posting-service-proposal.md "Absent-position concurrency"):
     * firstOrCreate() cannot lock a row that doesn't exist yet. Attempt a
     * plain insert; on a duplicate-key collision (the row already exists,
     * created either long ago or by a concurrent transaction racing this
     * one right now), fall through to a real, blocking SELECT ... FOR
     * UPDATE - never a lost update, never a duplicate row, never a manual
     * retry loop.
     */
    private function lockOrCreatePosition(int $companyId, int $productId, int $warehouseId): StockPosition
    {
        try {
            StockPosition::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'quantity_on_hand' => '0.0000',
            ]);
        } catch (QueryException $e) {
            if (!$this->isDuplicateKeyViolation($e)) {
                throw $e;
            }
        }

        $position = StockPosition::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->lockForUpdate()
            ->first();

        if ($position === null) {
            throw new RuntimeException("Unreachable: stock_positions row for company={$companyId} product={$productId} warehouse={$warehouseId} must exist after insert-or-fallback.");
        }

        return $position;
    }

    private function lockOrCreateBinPosition(int $companyId, int $productId, int $warehouseId, int $binId): StockBinPosition
    {
        try {
            StockBinPosition::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'bin_id' => $binId,
                'quantity_on_hand' => '0.0000',
            ]);
        } catch (QueryException $e) {
            if (!$this->isDuplicateKeyViolation($e)) {
                throw $e;
            }
        }

        $binPosition = StockBinPosition::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('bin_id', $binId)
            ->lockForUpdate()
            ->first();

        if ($binPosition === null) {
            throw new RuntimeException("Unreachable: stock_bin_positions row for company={$companyId} product={$productId} warehouse={$warehouseId} bin={$binId} must exist after insert-or-fallback.");
        }

        return $binPosition;
    }

    private function enforceNegativeStockPolicy(
        BigDecimal $resultingQuantity,
        ProductInventorySetting $productSettings,
        InventorySetting $companySettings
    ): void {
        if (!$resultingQuantity->isNegative()) {
            return;
        }

        $policy = $productSettings->resolveNegativeStockPolicy($companySettings);

        if ($policy === 'block') {
            throw new InventoryValidationException('This posting would take stock negative, which is blocked by the effective negative-stock policy.');
        }
    }

    private function isDuplicateKeyViolation(QueryException $e): bool
    {
        return $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    /**
     * No-op outside a testing environment - see PostingFaultInjector's own
     * docblock for the two independent reasons this cannot be activated in
     * production. Deliberately checks the environment before referencing
     * the class at all: Tests\Support\ is mapped only under composer's
     * autoload-dev, so the class reference must never be evaluated outside
     * testing.
     */
    private function injectTestFault(string $point): void
    {
        if (!app()->environment('testing')) {
            return;
        }

        if (!class_exists(\Tests\Support\PostingFaultInjector::class)) {
            return;
        }

        \Tests\Support\PostingFaultInjector::maybeFail($point);
    }
}
