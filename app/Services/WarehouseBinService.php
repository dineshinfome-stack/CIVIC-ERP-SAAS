<?php

namespace App\Services;

use App\Exceptions\Inventory\InventoryValidationException;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1A (docs/erp/phase-1/proposed-architecture.md §5b). Every bin
 * write, and default-receiving/default-shipping changes, go through
 * this service. The generated-column unique indexes
 * (warehouse_bins_default_receiving_unique/_shipping_unique) are the
 * database concurrency backstop; this service's transactional flip is
 * what makes the common case race-free without ever relying on the
 * backstop alone.
 */
class WarehouseBinService
{
    /**
     * setDefaultFlag() locks its target bin row first, then bulk-updates
     * every *other* bin in the warehouse - two concurrent calls
     * targeting different bins in the same warehouse therefore lock
     * overlapping row sets in opposite orders, which is a textbook
     * InnoDB deadlock shape. Confirmed under real multi-process
     * contention (tests/Feature/Inventory/WarehouseBinDefaultConcurrencyTest.php),
     * matching the exact lesson already learned for DocumentNumberService
     * (see its RECOMMENDED_RETRY_ATTEMPTS) - MySQL's deadlock victim
     * selection aborts the whole transaction, and Laravel's
     * DB::transaction($callback, $attempts) retries automatically only
     * when told to.
     */
    private const RETRY_ATTEMPTS = 5;

    /**
     * @param array{code: string, name: string} $attributes
     */
    public function create(int $companyId, int $warehouseId, array $attributes): WarehouseBin
    {
        try {
            return DB::transaction(function () use ($companyId, $warehouseId, $attributes) {
                $warehouse = $this->requireActiveWarehouse($companyId, $warehouseId);

                $bin = new WarehouseBin();
                $bin->company_id = $companyId;
                $bin->warehouse_id = $warehouse->id;
                $bin->code = $attributes['code'];
                $bin->name = $attributes['name'];
                $bin->status = 'active';
                $bin->save();

                return $bin;
            });
        } catch (QueryException $e) {
            throw $this->translateDuplicateCode($e, $attributes['code'] ?? '');
        }
    }

    /**
     * @param array{code?: string, name?: string} $attributes
     */
    public function update(WarehouseBin $bin, array $attributes): WarehouseBin
    {
        try {
            return DB::transaction(function () use ($bin, $attributes) {
                if (array_key_exists('code', $attributes)) {
                    $bin->code = $attributes['code'];
                }

                if (array_key_exists('name', $attributes)) {
                    $bin->name = $attributes['name'];
                }

                $bin->save();

                return $bin;
            });
        } catch (QueryException $e) {
            throw $this->translateDuplicateCode($e, $attributes['code'] ?? $bin->code);
        }
    }

    public function setDefaultReceiving(int $companyId, int $binId): WarehouseBin
    {
        return $this->setDefaultFlag($companyId, $binId, 'is_default_receiving');
    }

    public function setDefaultShipping(int $companyId, int $binId): WarehouseBin
    {
        return $this->setDefaultFlag($companyId, $binId, 'is_default_shipping');
    }

    private function setDefaultFlag(int $companyId, int $binId, string $flag): WarehouseBin
    {
        return DB::transaction(function () use ($companyId, $binId, $flag) {
            $bin = WarehouseBin::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('id', $binId)
                ->lockForUpdate()
                ->first();

            if ($bin === null) {
                throw new InventoryValidationException("Bin {$binId} does not belong to company {$companyId} or does not exist.");
            }

            if (!$bin->isActive()) {
                throw new InventoryValidationException('Cannot set an inactive bin as a default.');
            }

            $warehouse = Warehouse::forCompany($companyId, $bin->warehouse_id);

            if ($warehouse === null || !$warehouse->isActive()) {
                throw new InventoryValidationException('Cannot set a default bin on an inactive warehouse.');
            }

            // Flip every other bin in this warehouse off first, then the
            // target bin on - both inside the same lock/transaction, so
            // there is never a window with zero or two defaults. The
            // generated-column unique index is the backstop if this
            // order were ever violated, not the primary mechanism.
            WarehouseBin::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('warehouse_id', $bin->warehouse_id)
                ->where('id', '!=', $binId)
                ->update([$flag => false]);

            $bin->{$flag} = true;
            $bin->save();

            return $bin->refresh();
        }, self::RETRY_ATTEMPTS);
    }

    public function activate(WarehouseBin $bin): WarehouseBin
    {
        $warehouse = Warehouse::forCompany($bin->company_id, $bin->warehouse_id);

        if ($warehouse === null || !$warehouse->isActive()) {
            throw new InventoryValidationException('Cannot activate a bin on an inactive warehouse.');
        }

        $bin->status = 'active';
        $bin->save();

        return $bin;
    }

    /**
     * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md "Bin
     * requirement"). Locks the warehouse row first, then the target bin
     * row - the same relative order (warehouse before bin)
     * InventoryPostingService's own Step B uses - so this serializes
     * correctly against a concurrent posting or a concurrent
     * WarehouseService::enableBinTracking()/disableBinTracking() call.
     * Rejects deactivating a warehouse's last active bin while
     * bin_tracking_enabled is true - a warehouse can never be left
     * claiming bin tracking with zero eligible bins.
     */
    public function deactivate(WarehouseBin $bin): WarehouseBin
    {
        return DB::transaction(function () use ($bin) {
            $this->guardLastActiveBin($bin, 'deactivate');

            $lockedBin = $this->lockBin($bin);

            if ($lockedBin->is_default_receiving || $lockedBin->is_default_shipping) {
                throw new InventoryValidationException('Cannot deactivate a bin that is currently a default receiving or shipping bin - choose a replacement default first.');
            }

            $lockedBin->status = 'inactive';
            $lockedBin->save();

            return $lockedBin;
        });
    }

    public function delete(WarehouseBin $bin): void
    {
        DB::transaction(function () use ($bin) {
            $this->guardLastActiveBin($bin, 'delete');

            $lockedBin = $this->lockBin($bin);

            if ($lockedBin->is_default_receiving || $lockedBin->is_default_shipping) {
                throw new InventoryValidationException('Cannot delete a bin that is currently a default receiving or shipping bin - choose a replacement default first.');
            }

            try {
                $lockedBin->delete();
            } catch (QueryException $e) {
                throw new InventoryValidationException('Cannot delete this bin - it is still referenced elsewhere.', previous: $e);
            }
        });
    }

    /**
     * Locks the warehouse row (if it still exists) before the bin row,
     * then rejects if this bin is the last remaining active bin of a
     * warehouse with bin_tracking_enabled = true. Counts under the same
     * locks acquired here, so "last active bin" is a stable fact for the
     * duration of this call, not a value read earlier and trusted.
     */
    private function guardLastActiveBin(WarehouseBin $bin, string $action): void
    {
        $warehouse = Warehouse::withoutGlobalScopes()
            ->where('company_id', $bin->company_id)
            ->where('id', $bin->warehouse_id)
            ->lockForUpdate()
            ->first();

        if ($warehouse === null || !$warehouse->isBinTrackingEnabled()) {
            return;
        }

        $remainingActiveBins = WarehouseBin::withoutGlobalScopes()
            ->where('company_id', $bin->company_id)
            ->where('warehouse_id', $bin->warehouse_id)
            ->where('status', 'active')
            ->where('id', '!=', $bin->id)
            ->count();

        if ($remainingActiveBins === 0) {
            throw new InventoryValidationException("Cannot {$action} bin {$bin->id} - it is the last active bin in a warehouse with bin tracking enabled. Disable bin tracking first, or activate another bin.");
        }
    }

    private function lockBin(WarehouseBin $bin): WarehouseBin
    {
        $lockedBin = WarehouseBin::withoutGlobalScopes()
            ->where('company_id', $bin->company_id)
            ->where('id', $bin->id)
            ->lockForUpdate()
            ->first();

        if ($lockedBin === null) {
            throw new InventoryValidationException("Bin {$bin->id} no longer exists.");
        }

        return $lockedBin;
    }

    private function requireActiveWarehouse(int $companyId, int $warehouseId): Warehouse
    {
        $warehouse = Warehouse::forCompany($companyId, $warehouseId);

        if ($warehouse === null) {
            throw new InventoryValidationException("Warehouse {$warehouseId} does not belong to company {$companyId} or does not exist.");
        }

        if (!$warehouse->isActive()) {
            throw new InventoryValidationException('Cannot add a bin to an inactive warehouse.');
        }

        return $warehouse;
    }

    /**
     * @throws QueryException when $e is not a duplicate-key violation - rethrown as-is, never masked.
     */
    private function translateDuplicateCode(QueryException $e, string $code): InventoryValidationException
    {
        if (!$this->isDuplicateKeyViolation($e)) {
            throw $e;
        }

        return new InventoryValidationException("The bin code \"{$code}\" is already in use for this warehouse.", previous: $e);
    }

    private function isDuplicateKeyViolation(QueryException $e): bool
    {
        return $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
