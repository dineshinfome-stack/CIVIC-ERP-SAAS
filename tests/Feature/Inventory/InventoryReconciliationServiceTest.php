<?php

namespace Tests\Feature\Inventory;

use App\Models\StockBinPosition;
use App\Models\StockMovement;
use App\Models\StockPosition;
use App\Services\InventoryPostingService;
use App\Services\InventoryReconciliationService;
use App\Services\WarehouseBinService;
use App\Services\WarehouseService;
use App\Support\Inventory\PostingRequest;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Inventory\Concerns\SetsUpPostableCompany;
use Tests\TestCase;

/**
 * Phase 1B (docs/erp/phase-1b/operations-plan.md §1, revision round 2's
 * locked-repair correction). Drift detection/repair proofs, and the
 * explicit guarantee that repair never writes to `stock_movements`.
 */
class InventoryReconciliationServiceTest extends TestCase
{
    use DatabaseTransactions;
    use SetsUpPostableCompany;

    private function service(): InventoryReconciliationService
    {
        return app(InventoryReconciliationService::class);
    }

    public function test_reconciliation_reports_zero_drift_for_a_correct_ledger(): void
    {
        $fixture = $this->makePostableCompany();
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('10'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        $drift = $this->service()->detectPositionDrift($fixture['company']->id, $fixture['product']->id);

        $this->assertCount(0, $drift);
    }

    public function test_reconciliation_detects_corrupted_position_drift(): void
    {
        $fixture = $this->makePostableCompany();
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('10'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        // Corrupt directly, bypassing the service - the service itself
        // can never produce drift by construction.
        StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)
            ->update(['quantity_on_hand' => '999.0000']);

        $drift = $this->service()->detectPositionDrift($fixture['company']->id, $fixture['product']->id);

        $this->assertCount(1, $drift);
        $this->assertSame('999.0000', $drift->first()->stored);
        $this->assertSame('10.0000', $drift->first()->computed);
    }

    public function test_repair_position_writes_the_correct_value_never_touches_the_ledger(): void
    {
        $fixture = $this->makePostableCompany();
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('10'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));
        StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)
            ->update(['quantity_on_hand' => '999.0000']);

        $ledgerCountBefore = StockMovement::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count();

        $result = $this->service()->repairPosition($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id);

        $this->assertSame('repaired', $result['outcome']);
        $this->assertSame('10.0000', StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)->quantity_on_hand);
        $this->assertSame($ledgerCountBefore, StockMovement::withoutGlobalScopes()->where('company_id', $fixture['company']->id)->count());

        $driftAfter = $this->service()->detectPositionDrift($fixture['company']->id, $fixture['product']->id);
        $this->assertCount(0, $driftAfter);
    }

    public function test_repairing_an_already_correct_row_is_idempotent(): void
    {
        $fixture = $this->makePostableCompany();
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('10'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        $first = $this->service()->repairPosition($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id);
        $second = $this->service()->repairPosition($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id);

        $this->assertSame('already_correct', $first['outcome']);
        $this->assertSame('already_correct', $second['outcome']);
    }

    public function test_bin_position_drift_detection_and_repair(): void
    {
        $fixture = $this->makePostableCompany();
        $bin = app(WarehouseBinService::class)->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id, $fixture['unit']->id,
            BigDecimal::of('7'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id)
            ->update(['quantity_on_hand' => '0.0000']);

        $drift = $this->service()->detectBinPositionDrift($fixture['company']->id, $fixture['product']->id);
        $this->assertCount(1, $drift);

        $result = $this->service()->repairBinPosition($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id);
        $this->assertSame('repaired', $result['outcome']);
        $this->assertSame('7.0000', StockBinPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id)->quantity_on_hand);
    }

    public function test_cross_tier_drift_detection(): void
    {
        $fixture = $this->makePostableCompany();
        $bin = app(WarehouseBinService::class)->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, $bin->id, $fixture['unit']->id,
            BigDecimal::of('7'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        // Corrupt only the warehouse-level position, leaving the bin
        // position correct - a cross-tier disagreement.
        StockPosition::forCompany($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id)
            ->update(['quantity_on_hand' => '100.0000']);

        $crossTierDrift = $this->service()->detectCrossTierDrift($fixture['company']->id, $fixture['product']->id);

        $this->assertCount(1, $crossTierDrift);
        $this->assertSame('100.0000', $crossTierDrift->first()->position);
        $this->assertSame('7.0000', $crossTierDrift->first()->bin_sum);
    }

    public function test_repair_on_a_nonexistent_position_row_reports_no_position_row(): void
    {
        $fixture = $this->makePostableCompany();

        $result = $this->service()->repairPosition($fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id);

        $this->assertSame('no_position_row', $result['outcome']);
    }
}
