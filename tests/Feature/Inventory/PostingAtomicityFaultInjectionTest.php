<?php

namespace Tests\Feature\Inventory;

use App\Models\StockBinPosition;
use App\Models\StockMovement;
use App\Models\StockPosition;
use App\Models\StockPostingGroup;
use App\Services\InventoryPostingService;
use App\Services\WarehouseBinService;
use App\Services\WarehouseService;
use App\Support\Inventory\PostingRequest;
use App\Support\Inventory\TransferRequest;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Inventory\Concerns\SetsUpPostableCompany;
use Tests\Support\PostingFaultInjectedException;
use Tests\Support\PostingFaultInjector;
use Tests\TestCase;

/**
 * Phase 1B review-gate correction #2 (docs/erp/phase-1b/review-gate-report.md
 * "Atomicity proof"). The pre-existing atomicity tests
 * (InventoryPostingServiceTest's "Failure injection / atomicity" section)
 * only prove that a request rejected by validation before any write writes
 * nothing - that is not equivalent to proving a failure injected *after*
 * some writes already executed inside the same still-open transaction also
 * leaves zero trace. Each test here uses PostingFaultInjector to force a
 * failure at a specific checkpoint inside InventoryPostingService, then
 * compares a complete before/after snapshot (movements, groups, both
 * position tiers) to prove DB::transaction() rollback discarded
 * everything, not just the field validation would have caught anyway.
 *
 * PostingFaultInjector cannot be activated in production - see its own
 * docblock for the two independent reasons (DatabaseSafetyGuard gating
 * arm(), and the class only existing under composer's autoload-dev).
 */
class PostingAtomicityFaultInjectionTest extends TestCase
{
    use DatabaseTransactions;
    use SetsUpPostableCompany;

    protected function tearDown(): void
    {
        PostingFaultInjector::disarm();
        parent::tearDown();
    }

    private function service(): InventoryPostingService
    {
        return app(InventoryPostingService::class);
    }

    private function postingRequest(array $fixture, array $overrides = []): PostingRequest
    {
        $defaults = [
            'companyId' => $fixture['company']->id,
            'productId' => $fixture['product']->id,
            'warehouseId' => $fixture['warehouse']->id,
            'binId' => null,
            'unitId' => $fixture['unit']->id,
            'quantity' => BigDecimal::of('10'),
            'sourceDocumentType' => 'po',
            'sourceDocumentId' => 1,
            'sourceLineType' => 'po_line',
            'sourceLineId' => 1,
            'occurredAt' => new \DateTimeImmutable('2026-08-01'),
            'reasonId' => null,
        ];

        return new PostingRequest(...array_merge($defaults, $overrides));
    }

    private function transferRequest(array $fixture, $toWarehouse, array $overrides = []): TransferRequest
    {
        $defaults = [
            'companyId' => $fixture['company']->id,
            'productId' => $fixture['product']->id,
            'unitId' => $fixture['unit']->id,
            'quantity' => BigDecimal::of('20'),
            'fromWarehouseId' => $fixture['warehouse']->id,
            'fromBinId' => null,
            'toWarehouseId' => $toWarehouse->id,
            'toBinId' => null,
            'sourceDocumentType' => 'transfer_doc',
            'sourceDocumentId' => 1,
            'sourceLineType' => 'transfer_line',
            'sourceLineId' => 1,
            'occurredAt' => new \DateTimeImmutable('2026-08-04'),
        ];

        return new TransferRequest(...array_merge($defaults, $overrides));
    }

    /**
     * A complete state snapshot across every table InventoryPostingService
     * can write to - a rollback proof is only real if nothing in here
     * changes, not just the one field the test happens to be thinking
     * about.
     *
     * @param int[] $warehouseIds
     * @param array<int, array{warehouseId: int, binId: int}> $binKeys
     * @return array<string, mixed>
     */
    private function snapshot(array $fixture, array $warehouseIds, array $binKeys = []): array
    {
        $positions = [];
        foreach ($warehouseIds as $warehouseId) {
            $positions[$warehouseId] = optional(StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $warehouseId))->quantity_on_hand;
        }

        $binPositions = [];
        foreach ($binKeys as $key) {
            $binPositions[$key['warehouseId'] . ':' . $key['binId']] = optional(
                StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $key['warehouseId'], $key['binId'])
            )->quantity_on_hand;
        }

        return [
            'movements' => StockMovement::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count(),
            'groups' => StockPostingGroup::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count(),
            'positions' => $positions,
            'binPositions' => $binPositions,
        ];
    }

    // -----------------------------------------------------------------
    // Single-movement posting: fault after movement insert, before any
    // position mutation.
    // -----------------------------------------------------------------

    public function test_fault_after_movement_insert_before_position_mutation_rolls_back_the_whole_transaction(): void
    {
        $fixture = $this->makePostableCompany();
        $before = $this->snapshot($fixture, [$fixture['warehouse']->id]);

        PostingFaultInjector::armAt('movement_inserted');

        try {
            $this->service()->postReceipt($this->postingRequest($fixture));
            $this->fail('Expected PostingFaultInjectedException.');
        } catch (PostingFaultInjectedException) {
            // expected
        }

        $this->assertSame($before, $this->snapshot($fixture, [$fixture['warehouse']->id]), 'A fault after the movement insert but before any position write must leave zero trace of the movement itself.');
    }

    // -----------------------------------------------------------------
    // Single-movement posting: fault after the warehouse-level position
    // is saved, before the bin-level position is saved.
    // -----------------------------------------------------------------

    public function test_fault_after_warehouse_position_save_before_bin_position_save_rolls_back_both(): void
    {
        $fixture = $this->makePostableCompany();
        $bin = app(WarehouseBinService::class)->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        $binKeys = [['warehouseId' => $fixture['warehouse']->id, 'binId' => $bin->id]];
        $before = $this->snapshot($fixture, [$fixture['warehouse']->id], $binKeys);

        PostingFaultInjector::armAt('warehouse_position_saved');

        try {
            $this->service()->postReceipt($this->postingRequest($fixture, ['binId' => $bin->id]));
            $this->fail('Expected PostingFaultInjectedException.');
        } catch (PostingFaultInjectedException) {
            // expected
        }

        $after = $this->snapshot($fixture, [$fixture['warehouse']->id], $binKeys);
        $this->assertSame($before, $after, 'A fault between the warehouse-position save and the bin-position save must roll back the already-saved warehouse position too - not leave it half-applied.');
    }

    // -----------------------------------------------------------------
    // Single-movement posting: fault after every projection mutation,
    // right before the transaction would otherwise commit.
    // -----------------------------------------------------------------

    public function test_fault_after_projection_mutation_before_commit_rolls_back_everything(): void
    {
        $fixture = $this->makePostableCompany();
        $before = $this->snapshot($fixture, [$fixture['warehouse']->id]);

        PostingFaultInjector::armAt('before_commit');

        try {
            $this->service()->postReceipt($this->postingRequest($fixture));
            $this->fail('Expected PostingFaultInjectedException.');
        } catch (PostingFaultInjectedException) {
            // expected
        }

        $this->assertSame($before, $this->snapshot($fixture, [$fixture['warehouse']->id]), 'A fault firing after both the movement and the position were already written, but before commit, must still roll back both.');
    }

    // -----------------------------------------------------------------
    // Transfer: fault after only the outbound leg is written, before the
    // inbound leg - proves a two-leg group can never persist half-written.
    // -----------------------------------------------------------------

    public function test_transfer_fault_after_outbound_leg_before_inbound_leg_rolls_back_the_group_and_both_legs(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second Warehouse']);
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));

        $before = $this->snapshot($fixture, [$fixture['warehouse']->id, $toWarehouse->id]);

        PostingFaultInjector::armAt('leg_outbound_inserted');

        try {
            $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse));
            $this->fail('Expected PostingFaultInjectedException.');
        } catch (PostingFaultInjectedException) {
            // expected
        }

        $after = $this->snapshot($fixture, [$fixture['warehouse']->id, $toWarehouse->id]);
        $this->assertSame($before, $after, 'A fault between the two transfer legs must roll back the already-inserted outbound leg and the posting group itself - never a one-legged transfer.');
    }

    // -----------------------------------------------------------------
    // Reversal (single movement): fault after the reversal movement is
    // inserted, before position mutation.
    // -----------------------------------------------------------------

    public function test_reversal_fault_after_movement_insert_before_position_mutation_rolls_back_everything(): void
    {
        $fixture = $this->makePostableCompany();
        $movement = $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('10')]));

        $before = $this->snapshot($fixture, [$fixture['warehouse']->id]);
        $this->assertSame('10.0000', $before['positions'][$fixture['warehouse']->id]);

        PostingFaultInjector::armAt('movement_inserted');

        try {
            $this->service()->reverse($movement, 'undo');
            $this->fail('Expected PostingFaultInjectedException.');
        } catch (PostingFaultInjectedException) {
            // expected
        }

        $after = $this->snapshot($fixture, [$fixture['warehouse']->id]);
        $this->assertSame($before, $after, 'A fault after the reversal movement insert but before position mutation must leave the reversal itself, and the original position, exactly as before the call.');
        $this->assertSame(0, StockMovement::withoutGlobalScopes()->where('reverses_movement_id', $movement->id)->count());
    }

    // -----------------------------------------------------------------
    // Reversal (transfer group): fault after only the reversal's outbound
    // leg is written, before its inbound leg.
    // -----------------------------------------------------------------

    public function test_reverse_transfer_group_fault_after_outbound_leg_before_inbound_leg_rolls_back_the_reversal_group_and_both_legs(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second Warehouse']);
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));
        $original = $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse));

        $before = $this->snapshot($fixture, [$fixture['warehouse']->id, $toWarehouse->id]);
        $this->assertSame(1, $before['groups']);

        PostingFaultInjector::armAt('leg_outbound_inserted');

        try {
            $this->service()->reverseTransferGroup($original->group, 'undo transfer');
            $this->fail('Expected PostingFaultInjectedException.');
        } catch (PostingFaultInjectedException) {
            // expected
        }

        $after = $this->snapshot($fixture, [$fixture['warehouse']->id, $toWarehouse->id]);
        $this->assertSame($before, $after, 'A fault between the reversal groups two legs must roll back the reversal group and both partially-written legs - the original transfer group and its own legs must be untouched.');
    }
}
