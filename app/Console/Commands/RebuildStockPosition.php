<?php

namespace App\Console\Commands;

use App\Services\InventoryReconciliationService;
use Illuminate\Console\Command;

/**
 * Phase 1B (docs/erp/phase-1b/operations-plan.md §2). Guarded, narrow,
 * single-row projection rebuild - all of --company/--product/--warehouse
 * are required (the command errors out, doing nothing, if any is
 * omitted); deliberately no "rebuild everything" shortcut. Uses the
 * identical lock -> recompute -> write -> reverify sequence as
 * `inventory:reconcile --fix`'s own per-identity repair pass, narrowed to
 * the one identity named by these flags.
 */
class RebuildStockPosition extends Command
{
    protected $signature = 'inventory:rebuild-position {--company=} {--product=} {--warehouse=} {--bin=}';

    protected $description = 'Recomputes one stock_positions (or, with --bin, one stock_bin_positions) row from the ledger under lock. All of --company/--product/--warehouse are required.';

    public function handle(InventoryReconciliationService $service): int
    {
        foreach (['company', 'product', 'warehouse'] as $required) {
            if ($this->option($required) === null) {
                $this->error("--{$required} is required.");

                return self::FAILURE;
            }
        }

        $companyId = (int) $this->option('company');
        $productId = (int) $this->option('product');
        $warehouseId = (int) $this->option('warehouse');
        $binId = $this->option('bin') !== null ? (int) $this->option('bin') : null;

        $result = $binId !== null
            ? $service->repairBinPosition($companyId, $productId, $warehouseId, $binId)
            : $service->repairPosition($companyId, $productId, $warehouseId);

        $this->info(json_encode($result));

        return self::SUCCESS;
    }
}
