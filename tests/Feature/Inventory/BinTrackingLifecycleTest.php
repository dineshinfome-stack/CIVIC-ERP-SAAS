<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\Inventory\InventoryValidationException;
use App\Models\StockBinPosition;
use App\Services\WarehouseBinService;
use App\Services\WarehouseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Inventory\Concerns\SetsUpPostableCompany;
use Tests\TestCase;

/**
 * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md "Bin
 * requirement", revision round 3). Sequential coverage of
 * `warehouses.bin_tracking_enabled`'s lifecycle rules - the correction
 * that replaced the earlier, unlocked "does this warehouse have any
 * active bin" existence query. Real-concurrency coverage of the same
 * rules lives in StockLedgerConcurrencyTest.
 */
class BinTrackingLifecycleTest extends TestCase
{
    use DatabaseTransactions;
    use SetsUpPostableCompany;

    public function test_enabling_with_no_active_bins_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();

        $this->expectException(InventoryValidationException::class);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);
    }

    public function test_enabling_with_an_active_bin_succeeds(): void
    {
        $fixture = $this->makePostableCompany();
        app(WarehouseBinService::class)->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);

        $warehouse = app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        $this->assertTrue($warehouse->isBinTrackingEnabled());
    }

    public function test_disabling_with_no_bin_position_history_succeeds(): void
    {
        $fixture = $this->makePostableCompany();
        app(WarehouseBinService::class)->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        $warehouse = app(WarehouseService::class)->disableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        $this->assertFalse($warehouse->isBinTrackingEnabled());
    }

    public function test_disabling_with_bin_position_history_is_rejected_unconditionally(): void
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $bin = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        // Simulate real ledger history via a stock_bin_positions row -
        // exactly what a bin-attributed posting would create.
        StockBinPosition::withoutGlobalScopes()->create([
            'company_id' => $fixture['company']->id,
            'product_id' => $fixture['product']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'bin_id' => $bin->id,
            'quantity_on_hand' => '3.0000',
        ]);

        $this->expectException(InventoryValidationException::class);
        app(WarehouseService::class)->disableBinTracking($fixture['company']->id, $fixture['warehouse']->id);
    }

    public function test_deactivating_the_last_active_bin_while_enabled_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $bin = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        $this->expectException(InventoryValidationException::class);
        $binService->deactivate($bin);
    }

    public function test_deactivating_a_non_last_active_bin_succeeds(): void
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $bin1 = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B2', 'name' => 'Bin 2']);
        app(WarehouseService::class)->enableBinTracking($fixture['company']->id, $fixture['warehouse']->id);

        $bin1 = $binService->deactivate($bin1);

        $this->assertSame('inactive', $bin1->status);
    }

    public function test_last_bin_guard_does_not_fire_when_tracking_disabled(): void
    {
        $fixture = $this->makePostableCompany();
        $binService = app(WarehouseBinService::class);
        $bin = $binService->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);
        // bin tracking left disabled

        $bin = $binService->deactivate($bin);

        $this->assertSame('inactive', $bin->status);
    }

    public function test_existing_warehouses_default_to_bin_tracking_disabled_never_inferred_from_bins(): void
    {
        $fixture = $this->makePostableCompany();
        // A warehouse with an active bin, never explicitly enabled -
        // must not silently be treated as bin-tracked.
        app(WarehouseBinService::class)->create($fixture['company']->id, $fixture['warehouse']->id, ['code' => 'B1', 'name' => 'Bin 1']);

        $this->assertFalse($fixture['warehouse']->fresh()->isBinTrackingEnabled());
    }
}
