<?php

namespace App\Console\Commands;

use App\Services\InventoryReconciliationService;
use Illuminate\Console\Command;

/**
 * Phase 1B (docs/erp/phase-1b/operations-plan.md §1). Read-only
 * drift-detection by default; `--fix` repairs each drifted identity
 * through InventoryReconciliationService's locked
 * recompute-write-reverify sequence - the same lock the posting service
 * itself uses, so a concurrent posting and a repair against the same
 * identity are always mutually serialized through ordinary InnoDB
 * row-lock contention. Never touches `stock_movements` - only reads it
 * (via SUM()) and writes `stock_positions`/`stock_bin_positions`.
 *
 * Not a destructive command in the DatabaseSafetyGuard sense - safe to
 * run against a real production database, matching the same
 * characterization already established for `inventory:prepare-company`.
 */
class ReconcileInventory extends Command
{
    protected $signature = 'inventory:reconcile {--company=} {--product=} {--fix : Repair drifted rows; without this flag the command only reports drift}';

    protected $description = 'Reports stock_positions/stock_bin_positions drift against the stock_movements ledger; --fix repairs each drifted identity under lock.';

    public function handle(InventoryReconciliationService $service): int
    {
        $companyId = $this->option('company') !== null ? (int) $this->option('company') : null;
        $productId = $this->option('product') !== null ? (int) $this->option('product') : null;
        $fix = (bool) $this->option('fix');

        $positionDrift = $service->detectPositionDrift($companyId, $productId);
        $binDrift = $service->detectBinPositionDrift($companyId, $productId);
        $crossTierDrift = $service->detectCrossTierDrift($companyId, $productId);

        $this->info("Position drift: {$positionDrift->count()} row(s)");
        foreach ($positionDrift as $row) {
            $this->line("  company={$row->company_id} product={$row->product_id} warehouse={$row->warehouse_id} stored={$row->stored} computed={$row->computed}");
        }

        $this->info("Bin position drift: {$binDrift->count()} row(s)");
        foreach ($binDrift as $row) {
            $this->line("  company={$row->company_id} product={$row->product_id} warehouse={$row->warehouse_id} bin={$row->bin_id} stored={$row->stored} computed={$row->computed}");
        }

        $this->info("Cross-tier drift (position vs. SUM(bin positions)): {$crossTierDrift->count()} row(s)");
        foreach ($crossTierDrift as $row) {
            $this->line("  company={$row->company_id} product={$row->product_id} warehouse={$row->warehouse_id} position={$row->position} bin_sum={$row->bin_sum}");
        }

        if (!$fix) {
            $this->info('Dry run (no --fix) - nothing written.');

            return self::SUCCESS;
        }

        foreach ($positionDrift as $row) {
            $result = $service->repairPosition($row->company_id, $row->product_id, $row->warehouse_id);
            $this->line('  repaired position: ' . json_encode($result));
        }

        foreach ($binDrift as $row) {
            $result = $service->repairBinPosition($row->company_id, $row->product_id, $row->warehouse_id, $row->bin_id);
            $this->line('  repaired bin position: ' . json_encode($result));
        }

        $this->info('Repair complete. Cross-tier drift (if any) resolves itself once both tiers have been independently repaired against the ledger - re-run without --fix to confirm.');

        return self::SUCCESS;
    }
}
