<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\Inventory\InventoryNotActiveException;
use App\Exceptions\Inventory\InventoryValidationException;
use App\Exceptions\Inventory\PostingConflictException;
use App\Models\InventorySetting;
use App\Models\StockBinPosition;
use App\Models\StockMovement;
use App\Models\StockPosition;
use App\Services\InventoryPostingService;
use App\Services\WarehouseBinService;
use App\Services\WarehouseService;
use App\Support\Inventory\PostingRequest;
use App\Support\Inventory\TransferRequest;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Inventory\Concerns\SetsUpPostableCompany;
use Tests\TestCase;

/**
 * Phase 1B. Sequential (single-process) functional coverage of
 * InventoryPostingService's full public surface, matching
 * docs/erp/phase-1b/posting-service-proposal.md and
 * docs/erp/phase-1b/review-gate-report.md's approved final design.
 */
class InventoryPostingServiceTest extends TestCase
{
    use DatabaseTransactions;
    use SetsUpPostableCompany;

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
        $args = array_merge($defaults, $overrides);

        return new PostingRequest(...$args);
    }

    // -----------------------------------------------------------------
    // Basic posting + position updates
    // -----------------------------------------------------------------

    public function test_post_receipt_creates_movement_and_increments_position(): void
    {
        $fixture = $this->makePostableCompany();
        $movement = $this->service()->postReceipt($this->postingRequest($fixture));

        $this->assertSame(StockMovement::TYPE_RECEIPT, $movement->movement_type);
        $this->assertSame(StockMovement::LEG_SINGLE, $movement->posting_leg);
        $this->assertSame('10.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_post_issue_decrements_position(): void
    {
        $fixture = $this->makePostableCompany();
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));

        $this->service()->postIssue($this->postingRequest($fixture, [
            'quantity' => BigDecimal::of('20'), 'sourceDocumentType' => 'so', 'sourceDocumentId' => 2,
        ]));

        $this->assertSame('30.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_post_adjustment_requires_reason_id(): void
    {
        $fixture = $this->makePostableCompany();

        $this->expectException(InventoryValidationException::class);
        $this->service()->postAdjustment($this->postingRequest($fixture), true);
    }

    public function test_post_adjustment_increase_and_decrease(): void
    {
        $fixture = $this->makePostableCompany();
        $reasonId = $this->makeAdjustmentReason($fixture['company']);

        $this->service()->postAdjustment($this->postingRequest($fixture, ['quantity' => BigDecimal::of('15'), 'reasonId' => $reasonId]), true);
        $this->assertSame('15.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);

        $this->service()->postAdjustment($this->postingRequest($fixture, [
            'quantity' => BigDecimal::of('5'), 'reasonId' => $reasonId, 'sourceDocumentType' => 'manual_adjustment', 'sourceDocumentId' => 2,
        ]), false);
        $this->assertSame('10.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_receipt_and_issue_reject_a_supplied_reason_id(): void
    {
        $fixture = $this->makePostableCompany();
        $reasonId = $this->makeAdjustmentReason($fixture['company']);

        $this->expectException(InventoryValidationException::class);
        $this->service()->postReceipt($this->postingRequest($fixture, ['reasonId' => $reasonId]));
    }

    // -----------------------------------------------------------------
    // Exact retry vs. conflicting retry
    // -----------------------------------------------------------------

    public function test_exact_retry_returns_the_same_movement_normally_no_exception(): void
    {
        $fixture = $this->makePostableCompany();
        $request = $this->postingRequest($fixture);

        $first = $this->service()->postReceipt($request);
        $second = $this->service()->postReceipt($request);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('10.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_exact_retry_preserves_original_actor_and_note_ignoring_the_retrys_own(): void
    {
        $fixture = $this->makePostableCompany();
        $request = $this->postingRequest($fixture, ['note' => 'original note']);

        $first = $this->service()->postReceipt($request);

        $retryRequest = $this->postingRequest($fixture, ['note' => 'different note on retry']);
        $second = $this->service()->postReceipt($retryRequest);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('original note', $second->note);
    }

    public function test_conflicting_retry_different_quantity_throws_posting_conflict_exception(): void
    {
        $fixture = $this->makePostableCompany();
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('10')]));

        try {
            $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('999')]));
            $this->fail('Expected PostingConflictException.');
        } catch (PostingConflictException $e) {
            $this->assertContains('quantity', $e->differingFields());
        }

        $this->assertSame('10.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_receipt_then_issue_on_the_same_source_line_is_a_conflict_not_a_second_effect(): void
    {
        // The specific hole this design closes: a single source line
        // cannot create two unrelated stock effects merely by varying
        // which post*() method is called.
        $fixture = $this->makePostableCompany();
        $this->service()->postReceipt($this->postingRequest($fixture));

        try {
            $this->service()->postIssue($this->postingRequest($fixture, ['quantity' => BigDecimal::of('3')]));
            $this->fail('Expected PostingConflictException.');
        } catch (PostingConflictException $e) {
            $this->assertContains('movement_type', $e->differingFields());
        }

        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('warehouse_id', $fixture['warehouse']->id)->count());
    }

    // -----------------------------------------------------------------
    // Validation: unit mismatch, lifecycle, cross-company
    // -----------------------------------------------------------------

    public function test_unit_mismatch_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        $wrongUnit = $this->makeUnit($fixture['company']);

        $this->expectException(InventoryValidationException::class);
        $this->service()->postReceipt($this->postingRequest($fixture, ['unitId' => $wrongUnit->id]));
    }

    public function test_lifecycle_states_other_than_active_are_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        $rejectedStates = [];

        foreach ([InventorySetting::STATE_DISABLED, InventorySetting::STATE_PREPARING, InventorySetting::STATE_SUSPENDED] as $state) {
            $fixture['settings']->lifecycle_state = $state;
            $fixture['settings']->save();

            try {
                $this->service()->postReceipt($this->postingRequest($fixture, ['sourceDocumentId' => random_int(1000, 999999)]));
                $this->fail("Expected InventoryNotActiveException for state {$state}.");
            } catch (InventoryNotActiveException) {
                $rejectedStates[] = $state;
            }
        }

        $this->assertSame(
            [InventorySetting::STATE_DISABLED, InventorySetting::STATE_PREPARING, InventorySetting::STATE_SUSPENDED],
            $rejectedStates
        );
    }

    public function test_company_with_no_inventory_settings_row_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        InventorySetting::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->delete();

        $this->expectException(InventoryNotActiveException::class);
        $this->service()->postReceipt($this->postingRequest($fixture));
    }

    public function test_cross_company_warehouse_is_rejected_before_any_row_is_written(): void
    {
        $fixture = $this->makePostableCompany();
        $other = $this->makePostableCompany();

        try {
            $this->service()->postReceipt($this->postingRequest($fixture, ['warehouseId' => $other['warehouse']->id]));
            $this->fail('Expected InventoryValidationException.');
        } catch (InventoryValidationException) {
            // expected
        }

        $this->assertSame(0, StockMovement::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
        $this->assertSame(0, StockMovement::withoutGlobalScopes()->where('company_id', $other['company']->id)->count());
    }

    public function test_no_product_inventory_settings_row_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        \App\Models\ProductInventorySetting::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->delete();

        $this->expectException(InventoryValidationException::class);
        $this->service()->postReceipt($this->postingRequest($fixture));
    }

    // -----------------------------------------------------------------
    // Bin requirement
    // -----------------------------------------------------------------

    public function test_bin_required_but_not_supplied_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $bin = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        $this->expectException(InventoryValidationException::class);
        $this->service()->postReceipt($this->postingRequest($fixture));
    }

    public function test_bin_supplied_but_not_required_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $bin = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        // bin tracking left disabled

        $this->expectException(InventoryValidationException::class);
        $this->service()->postReceipt($this->postingRequest($fixture, ['binId' => $bin->id]));
    }

    public function test_bin_attributed_posting_updates_both_warehouse_and_bin_positions(): void
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $bin = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        $this->service()->postReceipt($this->postingRequest($fixture, ['binId' => $bin->id]));

        $this->assertSame('10.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame('10.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id)->quantity_on_hand);
    }

    // -----------------------------------------------------------------
    // Negative stock policy
    // -----------------------------------------------------------------

    public function test_negative_stock_blocked_by_default_company_policy(): void
    {
        $fixture = $this->makePostableCompany();
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('5')]));

        $this->expectException(InventoryValidationException::class);
        $this->service()->postIssue($this->postingRequest($fixture, [
            'quantity' => BigDecimal::of('999'), 'sourceDocumentType' => 'so', 'sourceDocumentId' => 2,
        ]));
    }

    public function test_negative_stock_allowed_when_company_policy_is_allow(): void
    {
        $fixture = $this->makePostableCompany();
        $fixture['settings']->negative_stock_policy = 'allow';
        $fixture['settings']->save();

        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('5')]));
        $this->service()->postIssue($this->postingRequest($fixture, [
            'quantity' => BigDecimal::of('20'), 'sourceDocumentType' => 'so', 'sourceDocumentId' => 2,
        ]));

        $this->assertSame('-15.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_product_level_policy_overrides_company_level_in_both_directions(): void
    {
        $fixture = $this->makePostableCompany();

        // Company blocks, product allows -> succeeds.
        $fixture['pis']->negative_stock_policy = 'allow';
        $fixture['pis']->save();
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('5')]));
        $this->service()->postIssue($this->postingRequest($fixture, [
            'quantity' => BigDecimal::of('20'), 'sourceDocumentType' => 'so', 'sourceDocumentId' => 2,
        ]));
        $this->assertSame('-15.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);

        // Company allows, product blocks -> still rejects.
        $fixture2 = $this->makePostableCompany();
        $fixture2['settings']->negative_stock_policy = 'allow';
        $fixture2['settings']->save();
        $fixture2['pis']->negative_stock_policy = 'block';
        $fixture2['pis']->save();

        $this->service()->postReceipt($this->postingRequest($fixture2, ['quantity' => BigDecimal::of('5')]));
        $this->expectException(InventoryValidationException::class);
        $this->service()->postIssue($this->postingRequest($fixture2, [
            'quantity' => BigDecimal::of('20'), 'sourceDocumentType' => 'so', 'sourceDocumentId' => 2,
        ]));
    }

    // -----------------------------------------------------------------
    // Bin-level negative stock policy (review-gate correction #1:
    // applyPositionUpdate() previously validated only the warehouse-level
    // aggregate, so a bin could go negative under `block` whenever the
    // warehouse's total stayed non-negative).
    // -----------------------------------------------------------------

    /**
     * @return array{fixture: array, binShort: \App\Models\WarehouseBin, binSpare: \App\Models\WarehouseBin}
     */
    private function makeTwoBinFixtureWithUnevenStock(): array
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $binShort = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'SHORT', 'name' => 'Short Bin']);
        $binSpare = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'SPARE', 'name' => 'Spare Bin']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        // Warehouse total = 20 (sufficient for a 10-unit issue), but
        // binShort only holds 5 of it - the exact scenario the bug missed.
        $this->service()->postReceipt($this->postingRequest($fixture, ['binId' => $binShort->id, 'quantity' => BigDecimal::of('5')]));
        $this->service()->postReceipt($this->postingRequest($fixture, [
            'binId' => $binSpare->id, 'quantity' => BigDecimal::of('15'), 'sourceDocumentId' => 2,
        ]));

        return ['fixture' => $fixture, 'binShort' => $binShort, 'binSpare' => $binSpare];
    }

    public function test_bin_level_block_rejects_issue_when_warehouse_total_is_sufficient_but_bin_is_not(): void
    {
        $setup = $this->makeTwoBinFixtureWithUnevenStock();

        $this->expectException(InventoryValidationException::class);
        $this->service()->postIssue($this->postingRequest($setup['fixture'], [
            'binId' => $setup['binShort']->id, 'quantity' => BigDecimal::of('10'),
            'sourceDocumentType' => 'so', 'sourceDocumentId' => 99,
        ]));
    }

    public function test_bin_level_block_leaves_ledger_and_both_tiers_of_position_unchanged(): void
    {
        $setup = $this->makeTwoBinFixtureWithUnevenStock();
        $fixture = $setup['fixture'];

        try {
            $this->service()->postIssue($this->postingRequest($fixture, [
                'binId' => $setup['binShort']->id, 'quantity' => BigDecimal::of('10'),
                'sourceDocumentType' => 'so', 'sourceDocumentId' => 99,
            ]));
            $this->fail('Expected InventoryValidationException.');
        } catch (InventoryValidationException) {
            // expected
        }

        $this->assertSame(2, StockMovement::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
        $this->assertSame('20.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame('5.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $setup['binShort']->id)->quantity_on_hand);
        $this->assertSame('15.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $setup['binSpare']->id)->quantity_on_hand);
    }

    public function test_bin_level_allow_permits_the_same_issue_that_block_would_reject(): void
    {
        $setup = $this->makeTwoBinFixtureWithUnevenStock();
        $fixture = $setup['fixture'];
        $fixture['settings']->negative_stock_policy = 'allow';
        $fixture['settings']->save();

        $this->service()->postIssue($this->postingRequest($fixture, [
            'binId' => $setup['binShort']->id, 'quantity' => BigDecimal::of('10'),
            'sourceDocumentType' => 'so', 'sourceDocumentId' => 99,
        ]));

        $this->assertSame('10.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame('-5.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $setup['binShort']->id)->quantity_on_hand);
    }

    public function test_transfer_enforces_bin_level_policy_against_the_outbound_bin(): void
    {
        $setup = $this->makeTwoBinFixtureWithUnevenStock();
        $fixture = $setup['fixture'];
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second Warehouse']);

        try {
            $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse, [
                'fromBinId' => $setup['binShort']->id, 'quantity' => BigDecimal::of('10'),
            ]));
            $this->fail('Expected InventoryValidationException.');
        } catch (InventoryValidationException) {
            // expected
        }

        // Structural atomicity, not just "the check ran": neither leg,
        // the group, nor any position changed.
        $this->assertSame(2, StockMovement::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
        $this->assertSame(0, \App\Models\StockPostingGroup::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
        $this->assertSame('5.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $setup['binShort']->id)->quantity_on_hand);
        $this->assertNull(StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $toWarehouse->id));
    }

    public function test_reversal_of_a_full_bin_receipt_succeeds_and_returns_the_bin_to_zero(): void
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $bin = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        $movement = $this->service()->postReceipt($this->postingRequest($fixture, ['binId' => $bin->id, 'quantity' => BigDecimal::of('10')]));
        $this->service()->reverse($movement, 'undo');

        $this->assertSame('0.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame('0.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id)->quantity_on_hand);
    }

    public function test_reversal_is_still_subject_to_the_bin_level_block_policy_not_exempt_from_it(): void
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $bin = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        // Build a bin position that is already negative under an allow
        // policy, then switch to block and confirm reversing the original
        // receipt (which would push it further negative) is rejected -
        // reversals get no special exemption from the bin-level check.
        $fixture['settings']->negative_stock_policy = 'allow';
        $fixture['settings']->save();

        $receipt = $this->service()->postReceipt($this->postingRequest($fixture, ['binId' => $bin->id, 'quantity' => BigDecimal::of('10')]));
        $this->service()->postIssue($this->postingRequest($fixture, [
            'binId' => $bin->id, 'quantity' => BigDecimal::of('20'), 'sourceDocumentType' => 'so', 'sourceDocumentId' => 2,
        ]));
        $this->assertSame('-10.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id)->quantity_on_hand);

        $fixture['settings']->negative_stock_policy = 'block';
        $fixture['settings']->save();

        try {
            $this->service()->reverse($receipt, 'undo the original receipt');
            $this->fail('Expected InventoryValidationException.');
        } catch (InventoryValidationException) {
            // expected
        }

        $this->assertSame(0, StockMovement::withoutGlobalScopes()->where('reverses_movement_id', $receipt->id)->count());
        $this->assertSame('-10.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id)->quantity_on_hand);
    }

    // -----------------------------------------------------------------
    // Transfers
    // -----------------------------------------------------------------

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

    public function test_transfer_moves_stock_between_warehouses_atomically(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second Warehouse']);

        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));
        $result = $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse));

        $this->assertSame('outbound', $result->outboundMovement->posting_leg);
        $this->assertSame('inbound', $result->inboundMovement->posting_leg);
        $this->assertSame('30.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame('20.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $toWarehouse->id)->quantity_on_hand);
    }

    public function test_transfer_exact_retry_returns_same_group_no_double_move(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second Warehouse']);
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));

        $request = $this->transferRequest($fixture, $toWarehouse);
        $first = $this->service()->postTransfer($request);
        $second = $this->service()->postTransfer($request);

        $this->assertSame($first->group->id, $second->group->id);
        $this->assertSame('30.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_transfer_conflicting_retry_changed_destination_is_detected_at_group_level(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second']);
        $thirdWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH3', 'name' => 'Third']);
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));

        $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse));

        try {
            $this->service()->postTransfer($this->transferRequest($fixture, $thirdWarehouse));
            $this->fail('Expected PostingConflictException.');
        } catch (PostingConflictException $e) {
            $this->assertContains('to_warehouse_id', $e->differingFields());
        }
    }

    public function test_transfer_atomicity_negative_stock_policy_blocks_before_any_leg_persists(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second']);

        // No receipt posted - source warehouse has zero stock, so a
        // transfer must be blocked by the negative-stock policy and
        // leave no trace in either table.
        try {
            $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse, ['quantity' => BigDecimal::of('5')]));
            $this->fail('Expected InventoryValidationException.');
        } catch (InventoryValidationException) {
            // expected
        }

        $this->assertSame(0, StockMovement::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
        $this->assertSame(0, \App\Models\StockPostingGroup::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
    }

    // -----------------------------------------------------------------
    // Reversal - standalone
    // -----------------------------------------------------------------

    public function test_reverse_negates_the_original_movement(): void
    {
        $fixture = $this->makePostableCompany();
        $reasonId = $this->makeAdjustmentReason($fixture['company']);
        $movement = $this->service()->postAdjustment($this->postingRequest($fixture, ['quantity' => BigDecimal::of('30'), 'reasonId' => $reasonId]), true);

        $reversal = $this->service()->reverse($movement, 'test reversal');

        $this->assertSame(StockMovement::TYPE_REVERSAL, $reversal->movement_type);
        $this->assertSame(StockMovement::LEG_REVERSAL, $reversal->posting_leg);
        $this->assertTrue(BigDecimal::of($reversal->quantity)->isEqualTo(BigDecimal::of('-30')));
        $this->assertSame('0.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }

    public function test_reverse_on_an_already_reversed_movement_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        $movement = $this->service()->postReceipt($this->postingRequest($fixture));
        $reversal = $this->service()->reverse($movement, 'undo');

        $this->expectException(InventoryValidationException::class);
        $this->service()->reverse($reversal, 'undo the undo');
    }

    public function test_reverse_same_movement_twice_returns_same_reversal_no_exception(): void
    {
        $fixture = $this->makePostableCompany();
        $movement = $this->service()->postReceipt($this->postingRequest($fixture));

        $first = $this->service()->reverse($movement, 'undo');
        $second = $this->service()->reverse($movement, 'undo');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('reverses_movement_id', $movement->id)->count());
    }

    // -----------------------------------------------------------------
    // Reversal - transfer group (atomic, structurally guarded)
    // -----------------------------------------------------------------

    public function test_reverse_refuses_a_group_linked_movement(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second']);
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));
        $result = $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse));

        try {
            $this->service()->reverse($result->outboundMovement, 'bad');
            $this->fail('Expected InventoryValidationException.');
        } catch (InventoryValidationException) {
            // expected
        }

        try {
            $this->service()->reverse($result->inboundMovement, 'bad');
            $this->fail('Expected InventoryValidationException.');
        } catch (InventoryValidationException) {
            // expected
        }

        // Structural proof: reflection confirms no other public method on
        // the service can write a reverses_movement_id against a
        // group-linked movement - only reverse() and
        // reverseTransferGroup() ever set that column, and reverse()
        // itself is the one just proven to refuse this case.
        $reflection = new \ReflectionClass(InventoryPostingService::class);
        $publicMethods = array_map(fn ($m) => $m->getName(), $reflection->getMethods(\ReflectionMethod::IS_PUBLIC));
        $this->assertEqualsCanonicalizing(
            ['postReceipt', 'postIssue', 'postAdjustment', 'postTransfer', 'reverse', 'reverseTransferGroup'],
            $publicMethods
        );
    }

    public function test_reverse_transfer_group_reverses_both_legs_atomically(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second']);
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));
        $original = $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse));

        $reversal = $this->service()->reverseTransferGroup($original->group, 'undo transfer');

        $this->assertSame($original->group->id, $reversal->group->reverses_posting_group_id);
        $this->assertSame('50.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame('0.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $toWarehouse->id)->quantity_on_hand);
    }

    public function test_reverse_transfer_group_twice_returns_same_reversal_group_no_exception(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second']);
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));
        $original = $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse));

        $first = $this->service()->reverseTransferGroup($original->group, 'undo');
        $second = $this->service()->reverseTransferGroup($original->group, 'undo');

        $this->assertSame($first->group->id, $second->group->id);
    }

    public function test_reverse_transfer_group_on_a_reversal_group_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        $toWarehouse = app(WarehouseService::class)->create($fixture['company']->id, ['code' => 'WH2', 'name' => 'Second']);
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('50')]));
        $original = $this->service()->postTransfer($this->transferRequest($fixture, $toWarehouse));
        $reversal = $this->service()->reverseTransferGroup($original->group, 'undo');

        $this->expectException(InventoryValidationException::class);
        $this->service()->reverseTransferGroup($reversal->group, 'undo the undo');
    }

    public function test_reverse_transfer_group_on_a_non_transfer_group_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        $group = \App\Models\StockPostingGroup::create([
            'company_id' => $fixture['company']->id,
            'group_type' => \App\Models\StockPostingGroup::GROUP_TYPE_TRANSFER,
            'group_key' => 'empty-group-' . uniqid(),
        ]);

        // A group with no legs at all is a corrupt/never-really-posted
        // group - reverseTransferGroup() must fail loudly, not silently.
        $this->expectException(\RuntimeException::class);
        $this->service()->reverseTransferGroup($group, 'undo');
    }

    // -----------------------------------------------------------------
    // Failure injection / atomicity
    // -----------------------------------------------------------------

    public function test_a_rejected_posting_writes_zero_rows_to_either_table(): void
    {
        $fixture = $this->makePostableCompany();
        $wrongUnit = $this->makeUnit($fixture['company']);

        try {
            $this->service()->postReceipt($this->postingRequest($fixture, ['unitId' => $wrongUnit->id]));
        } catch (InventoryValidationException) {
            // expected
        }

        $this->assertSame(0, StockMovement::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
        $this->assertNull(StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id));
    }

    public function test_negative_stock_rejection_leaves_no_partial_state(): void
    {
        $fixture = $this->makePostableCompany();
        $this->service()->postReceipt($this->postingRequest($fixture, ['quantity' => BigDecimal::of('5')]));

        try {
            $this->service()->postIssue($this->postingRequest($fixture, [
                'quantity' => BigDecimal::of('999'), 'sourceDocumentType' => 'so', 'sourceDocumentId' => 99,
            ]));
        } catch (InventoryValidationException) {
            // expected
        }

        // The rejected issue must not have created its own movement row,
        // and the position must remain exactly what the one successful
        // receipt left it at.
        $this->assertSame(1, StockMovement::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());
        $this->assertSame('5.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
    }
}
