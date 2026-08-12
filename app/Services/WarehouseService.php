<?php

namespace App\Services;

use App\Exceptions\Inventory\InventoryValidationException;
use App\Models\InventorySetting;
use App\Models\ProductInventorySetting;
use App\Models\StockBinPosition;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1A (docs/erp/phase-1/proposed-architecture.md §5a). Every
 * warehouse write, and the one authoritative company-default change,
 * goes through this service - controllers/commands never touch
 * `warehouses`/`inventory_settings.default_warehouse_id` directly.
 *
 * Every method takes an explicit $companyId (never resolved from the
 * `company()` session helper internally) so this service behaves
 * identically whether called from a web request or a console command
 * with no session at all - consistent with this phase's "explicit
 * tenant identity everywhere" principle.
 */
class WarehouseService
{
    /**
     * @param array{code: string, name: string, address_line?: ?string} $attributes
     */
    public function create(int $companyId, array $attributes, ?int $actorUserId = null): Warehouse
    {
        try {
            return DB::transaction(function () use ($companyId, $attributes, $actorUserId) {
                $warehouse = new Warehouse();
                $warehouse->company_id = $companyId;
                $warehouse->code = $attributes['code'];
                $warehouse->name = $attributes['name'];
                $warehouse->address_line = $attributes['address_line'] ?? null;
                $warehouse->status = 'active';
                $warehouse->added_by = $actorUserId;
                $warehouse->last_updated_by = $actorUserId;
                $warehouse->save();

                return $warehouse;
            });
        } catch (QueryException $e) {
            throw $this->translateDuplicateCode($e, $attributes['code'] ?? '');
        }
    }

    /**
     * @param array{code?: string, name?: string, address_line?: ?string} $attributes
     */
    public function update(Warehouse $warehouse, array $attributes, ?int $actorUserId = null): Warehouse
    {
        try {
            return DB::transaction(function () use ($warehouse, $attributes, $actorUserId) {
                if (array_key_exists('code', $attributes)) {
                    $warehouse->code = $attributes['code'];
                }

                if (array_key_exists('name', $attributes)) {
                    $warehouse->name = $attributes['name'];
                }

                if (array_key_exists('address_line', $attributes)) {
                    $warehouse->address_line = $attributes['address_line'];
                }

                $warehouse->last_updated_by = $actorUserId;
                $warehouse->save();

                return $warehouse;
            });
        } catch (QueryException $e) {
            throw $this->translateDuplicateCode($e, $attributes['code'] ?? $warehouse->code);
        }
    }

    /**
     * The one authoritative default-warehouse change. Single-row update
     * under lock - no second field to keep in sync (warehouses.is_default
     * does not exist, per proposed-architecture.md §5a). Retries on
     * deadlock (5 attempts, matching WarehouseBinService::setDefaultFlag()
     * and DocumentNumberService's precedent) as defense in depth, even
     * though this method's fixed two-row lock order makes it lower-risk
     * than the bulk-update shape that triggered a real deadlock there.
     */
    public function setDefault(int $companyId, int $warehouseId): InventorySetting
    {
        return DB::transaction(function () use ($companyId, $warehouseId) {
            $warehouse = Warehouse::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('id', $warehouseId)
                ->lockForUpdate()
                ->first();

            if ($warehouse === null) {
                throw new InventoryValidationException("Warehouse {$warehouseId} does not belong to company {$companyId} or does not exist.");
            }

            if (!$warehouse->isActive()) {
                throw new InventoryValidationException('Cannot set an inactive warehouse as the company default.');
            }

            $settings = InventorySetting::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            if ($settings === null) {
                throw new InventoryValidationException("No inventory_settings row exists for company {$companyId} - run inventory:prepare-company first.");
            }

            $settings->default_warehouse_id = $warehouseId;
            $settings->save();

            return $settings;
        }, 5);
    }

    /**
     * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md "Bin
     * requirement"). Locks the warehouse row first - the exact same lock
     * position InventoryPostingService's own Step B takes for it - so a
     * concurrent posting and a concurrent toggle of this flag always
     * serialize against each other through ordinary InnoDB row-lock
     * contention, never a separate coordination mechanism. Requires at
     * least one active bin (checked while the lock is held): enabling
     * with zero eligible bins would make every future posting against
     * this warehouse unpostable.
     */
    public function enableBinTracking(int $companyId, int $warehouseId): Warehouse
    {
        return DB::transaction(function () use ($companyId, $warehouseId) {
            $warehouse = Warehouse::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('id', $warehouseId)
                ->lockForUpdate()
                ->first();

            if ($warehouse === null) {
                throw new InventoryValidationException("Warehouse {$warehouseId} does not belong to company {$companyId} or does not exist.");
            }

            $activeBinCount = WarehouseBin::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('warehouse_id', $warehouseId)
                ->where('status', 'active')
                ->count();

            if ($activeBinCount === 0) {
                throw new InventoryValidationException("Cannot enable bin tracking for warehouse {$warehouseId} - it has no active bins. Add at least one active bin first.");
            }

            $warehouse->bin_tracking_enabled = true;
            $warehouse->save();

            return $warehouse;
        });
    }

    /**
     * Requires zero `stock_bin_positions` rows for this warehouse - a
     * row is created only on the warehouse's first-ever bin-attributed
     * posting, so "zero rows" is exactly "this warehouse has never
     * received one," which is the precise, checkable meaning of "no
     * ledger/bin-position history" this rule uses. Any history at all is
     * unconditionally disqualifying - there is no override, since Phase
     * 1B has no mechanism for auditing or migrating bin-level history out
     * from under a disabled flag.
     */
    public function disableBinTracking(int $companyId, int $warehouseId): Warehouse
    {
        return DB::transaction(function () use ($companyId, $warehouseId) {
            $warehouse = Warehouse::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('id', $warehouseId)
                ->lockForUpdate()
                ->first();

            if ($warehouse === null) {
                throw new InventoryValidationException("Warehouse {$warehouseId} does not belong to company {$companyId} or does not exist.");
            }

            $hasBinPositionHistory = StockBinPosition::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('warehouse_id', $warehouseId)
                ->exists();

            if ($hasBinPositionHistory) {
                throw new InventoryValidationException("Cannot disable bin tracking for warehouse {$warehouseId} - it already has bin-level ledger history. This cannot be undone once any bin-attributed posting has occurred.");
            }

            $warehouse->bin_tracking_enabled = false;
            $warehouse->save();

            return $warehouse;
        });
    }

    public function activate(Warehouse $warehouse): Warehouse
    {
        $warehouse->status = 'active';
        $warehouse->save();

        return $warehouse;
    }

    public function deactivate(Warehouse $warehouse): Warehouse
    {
        return DB::transaction(function () use ($warehouse) {
            $settings = InventorySetting::withoutGlobalScopes()
                ->where('company_id', $warehouse->company_id)
                ->lockForUpdate()
                ->first();

            if ($settings !== null && $settings->default_warehouse_id === $warehouse->id) {
                throw new InventoryValidationException('Cannot deactivate the company default warehouse - choose a different default first.');
            }

            $warehouse->status = 'inactive';
            $warehouse->save();

            return $warehouse;
        });
    }

    public function delete(Warehouse $warehouse): void
    {
        DB::transaction(function () use ($warehouse) {
            $settings = InventorySetting::withoutGlobalScopes()
                ->where('company_id', $warehouse->company_id)
                ->lockForUpdate()
                ->first();

            if ($settings !== null && $settings->default_warehouse_id === $warehouse->id) {
                throw new InventoryValidationException('Cannot delete the company default warehouse - choose a different default first.');
            }

            $referencedByProductSettings = ProductInventorySetting::withoutGlobalScopes()
                ->where('company_id', $warehouse->company_id)
                ->where('default_warehouse_id', $warehouse->id)
                ->exists();

            if ($referencedByProductSettings) {
                throw new InventoryValidationException('Cannot delete this warehouse - one or more products have it configured as their default warehouse.');
            }

            $hasBins = $warehouse->bins()->withoutGlobalScopes()->exists();

            if ($hasBins) {
                throw new InventoryValidationException('Cannot delete this warehouse - it still has bins. Delete its bins first.');
            }

            // Defense in depth: even if every application-level check
            // above were somehow bypassed, the RESTRICT foreign keys
            // (inventory_settings.default_warehouse_id,
            // product_inventory_settings.default_warehouse_id,
            // warehouse_bins.warehouse_id, and - once Phase 1B ships -
            // every ledger table) make an actually-referenced warehouse
            // impossible to delete at the database layer regardless.
            try {
                $warehouse->delete();
            } catch (QueryException $e) {
                throw new InventoryValidationException('Cannot delete this warehouse - it is still referenced elsewhere.', previous: $e);
            }
        });
    }

    /**
     * @throws QueryException when $e is not a duplicate-key violation - rethrown as-is, never masked.
     */
    private function translateDuplicateCode(QueryException $e, string $code): InventoryValidationException
    {
        if (!$this->isDuplicateKeyViolation($e)) {
            throw $e;
        }

        return new InventoryValidationException("The warehouse code \"{$code}\" is already in use for this company.", previous: $e);
    }

    private function isDuplicateKeyViolation(QueryException $e): bool
    {
        return $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
