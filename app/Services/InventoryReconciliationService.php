<?php

namespace App\Services;

use App\Models\StockBinPosition;
use App\Models\StockPosition;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Phase 1B (docs/erp/phase-1b/operations-plan.md §1, revision round 2's
 * locked-repair correction). Drift detection is read-only and unlocked -
 * it only selects which identities to look at, it never supplies the
 * value that gets written. Repair, per identity, opens its own
 * transaction: locks the exact `stock_positions`/`stock_bin_positions`
 * row via the same `lockForUpdate()` InventoryPostingService itself
 * uses (the entire serialization mechanism against concurrent postings -
 * no new locking primitive), recomputes `SUM(stock_movements.quantity)`
 * fresh under that lock (never reusing the earlier detection pass's
 * possibly-stale number), writes it, then reverifies by recomputing a
 * second time before commit - rolling back instead of committing if the
 * two disagree.
 *
 * Never writes to `stock_movements` - this class has no code path that
 * can reach that table for writing, only for reading via SUM().
 */
class InventoryReconciliationService
{
    /**
     * @return \Illuminate\Support\Collection<int, object{company_id:int,product_id:int,warehouse_id:int,stored:string,computed:string}>
     */
    public function detectPositionDrift(?int $companyId = null, ?int $productId = null): \Illuminate\Support\Collection
    {
        $sums = DB::table('stock_movements')
            ->select('company_id', 'product_id', 'warehouse_id', DB::raw('SUM(quantity) as computed'))
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->groupBy('company_id', 'product_id', 'warehouse_id');

        return DB::table('stock_positions')
            ->joinSub($sums, 'movement_sums', function ($join) {
                $join->on('stock_positions.company_id', '=', 'movement_sums.company_id')
                    ->on('stock_positions.product_id', '=', 'movement_sums.product_id')
                    ->on('stock_positions.warehouse_id', '=', 'movement_sums.warehouse_id');
            })
            ->when($companyId !== null, fn ($q) => $q->where('stock_positions.company_id', $companyId))
            ->when($productId !== null, fn ($q) => $q->where('stock_positions.product_id', $productId))
            ->whereColumn('stock_positions.quantity_on_hand', '!=', 'movement_sums.computed')
            ->select(
                'stock_positions.company_id',
                'stock_positions.product_id',
                'stock_positions.warehouse_id',
                'stock_positions.quantity_on_hand as stored',
                'movement_sums.computed'
            )
            ->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, object{company_id:int,product_id:int,warehouse_id:int,bin_id:int,stored:string,computed:string}>
     */
    public function detectBinPositionDrift(?int $companyId = null, ?int $productId = null): \Illuminate\Support\Collection
    {
        $sums = DB::table('stock_movements')
            ->select('company_id', 'product_id', 'warehouse_id', 'bin_id', DB::raw('SUM(quantity) as computed'))
            ->whereNotNull('bin_id')
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->groupBy('company_id', 'product_id', 'warehouse_id', 'bin_id');

        return DB::table('stock_bin_positions')
            ->joinSub($sums, 'movement_sums', function ($join) {
                $join->on('stock_bin_positions.company_id', '=', 'movement_sums.company_id')
                    ->on('stock_bin_positions.product_id', '=', 'movement_sums.product_id')
                    ->on('stock_bin_positions.warehouse_id', '=', 'movement_sums.warehouse_id')
                    ->on('stock_bin_positions.bin_id', '=', 'movement_sums.bin_id');
            })
            ->when($companyId !== null, fn ($q) => $q->where('stock_bin_positions.company_id', $companyId))
            ->when($productId !== null, fn ($q) => $q->where('stock_bin_positions.product_id', $productId))
            ->whereColumn('stock_bin_positions.quantity_on_hand', '!=', 'movement_sums.computed')
            ->select(
                'stock_bin_positions.company_id',
                'stock_bin_positions.product_id',
                'stock_bin_positions.warehouse_id',
                'stock_bin_positions.bin_id',
                'stock_bin_positions.quantity_on_hand as stored',
                'movement_sums.computed'
            )
            ->get();
    }

    /**
     * Cross-tier: for every bin-tracked (company, product, warehouse),
     * stock_positions.quantity_on_hand must equal
     * SUM(stock_bin_positions.quantity_on_hand) across that warehouse's
     * bins.
     *
     * @return \Illuminate\Support\Collection<int, object{company_id:int,product_id:int,warehouse_id:int,position:string,bin_sum:string}>
     */
    public function detectCrossTierDrift(?int $companyId = null, ?int $productId = null): \Illuminate\Support\Collection
    {
        $binSums = DB::table('stock_bin_positions')
            ->select('company_id', 'product_id', 'warehouse_id', DB::raw('SUM(quantity_on_hand) as bin_sum'))
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->groupBy('company_id', 'product_id', 'warehouse_id');

        return DB::table('stock_positions')
            ->joinSub($binSums, 'bin_sums', function ($join) {
                $join->on('stock_positions.company_id', '=', 'bin_sums.company_id')
                    ->on('stock_positions.product_id', '=', 'bin_sums.product_id')
                    ->on('stock_positions.warehouse_id', '=', 'bin_sums.warehouse_id');
            })
            ->when($companyId !== null, fn ($q) => $q->where('stock_positions.company_id', $companyId))
            ->when($productId !== null, fn ($q) => $q->where('stock_positions.product_id', $productId))
            ->whereColumn('stock_positions.quantity_on_hand', '!=', 'bin_sums.bin_sum')
            ->select(
                'stock_positions.company_id',
                'stock_positions.product_id',
                'stock_positions.warehouse_id',
                'stock_positions.quantity_on_hand as position',
                'bin_sums.bin_sum'
            )
            ->get();
    }

    /**
     * @return array{outcome: string, company_id: int, product_id: int, warehouse_id: int, before?: string, after?: string}
     */
    public function repairPosition(int $companyId, int $productId, int $warehouseId): array
    {
        return DB::transaction(function () use ($companyId, $productId, $warehouseId) {
            $position = StockPosition::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();

            if ($position === null) {
                return ['outcome' => 'no_position_row', 'company_id' => $companyId, 'product_id' => $productId, 'warehouse_id' => $warehouseId];
            }

            $before = $position->quantity_on_hand;
            $computed = $this->sumMovements($companyId, $productId, $warehouseId, null);

            $position->quantity_on_hand = (string) $computed;
            $position->save();

            $reverify = $this->sumMovements($companyId, $productId, $warehouseId, null);

            if (!$reverify->isEqualTo($computed)) {
                throw new RuntimeException("Reconciliation reverify mismatch for stock_positions company={$companyId} product={$productId} warehouse={$warehouseId}: computed {$computed} but reverify {$reverify} - refusing to commit an unverifiable value.");
            }

            return [
                'outcome' => BigDecimal::of($before)->isEqualTo($computed) ? 'already_correct' : 'repaired',
                'company_id' => $companyId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'before' => $before,
                'after' => (string) $computed,
            ];
        });
    }

    /**
     * @return array{outcome: string, company_id: int, product_id: int, warehouse_id: int, bin_id: int, before?: string, after?: string}
     */
    public function repairBinPosition(int $companyId, int $productId, int $warehouseId, int $binId): array
    {
        return DB::transaction(function () use ($companyId, $productId, $warehouseId, $binId) {
            $binPosition = StockBinPosition::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->where('bin_id', $binId)
                ->lockForUpdate()
                ->first();

            if ($binPosition === null) {
                return ['outcome' => 'no_position_row', 'company_id' => $companyId, 'product_id' => $productId, 'warehouse_id' => $warehouseId, 'bin_id' => $binId];
            }

            $before = $binPosition->quantity_on_hand;
            $computed = $this->sumMovements($companyId, $productId, $warehouseId, $binId);

            $binPosition->quantity_on_hand = (string) $computed;
            $binPosition->save();

            $reverify = $this->sumMovements($companyId, $productId, $warehouseId, $binId);

            if (!$reverify->isEqualTo($computed)) {
                throw new RuntimeException("Reconciliation reverify mismatch for stock_bin_positions company={$companyId} product={$productId} warehouse={$warehouseId} bin={$binId}: computed {$computed} but reverify {$reverify} - refusing to commit an unverifiable value.");
            }

            return [
                'outcome' => BigDecimal::of($before)->isEqualTo($computed) ? 'already_correct' : 'repaired',
                'company_id' => $companyId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'bin_id' => $binId,
                'before' => $before,
                'after' => (string) $computed,
            ];
        });
    }

    private function sumMovements(int $companyId, int $productId, int $warehouseId, ?int $binId): BigDecimal
    {
        $query = DB::table('stock_movements')
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId);

        if ($binId !== null) {
            $query->where('bin_id', $binId);
        }

        $sum = $query->sum('quantity');

        return BigDecimal::of((string) ($sum ?? '0'));
    }
}
