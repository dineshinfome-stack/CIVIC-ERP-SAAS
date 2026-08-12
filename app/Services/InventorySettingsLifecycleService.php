<?php

namespace App\Services;

use App\Exceptions\Inventory\InvalidLifecycleTransitionException;
use App\Models\InventorySetting;
use App\Models\Product;
use App\Models\ProductInventorySetting;
use App\Models\Warehouse;
use App\Support\Inventory\ActivationGateResult;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1A (docs/erp/phase-1/proposed-architecture.md §5). The sole
 * writer of InventorySetting::lifecycle_state. Enforces the approved
 * state machine:
 *
 *   disabled   -> preparing   (no gate)
 *   preparing  -> active      (all activation gates must pass)
 *   preparing  -> disabled    (no gate - nothing irreversible has happened)
 *   active     -> suspended   (always allowed)
 *   suspended  -> active      (re-checks the same activation gates)
 *
 * Every other transition (active -> disabled, suspended -> disabled,
 * disabled -> active, disabled -> suspended, active -> preparing, ...)
 * is rejected outright - once a company has ever been active/suspended,
 * lifecycle_state can never return to disabled, since that would imply
 * erasing/hiding ledger history.
 *
 * Phase 1A cannot activate any company: three of the required
 * activation-gate categories (legacy-adjustment conversion, opening-
 * balance review, ledger reconciliation) depend on Phase 1B/1C tooling
 * that does not exist yet. activate()/resume() fail closed with an
 * explicit, itemized reason - this service never pretends those gates
 * passed just because Phase 1A's own four checkable gates did.
 */
class InventorySettingsLifecycleService
{
    public function startPreparing(int $companyId): InventorySetting
    {
        return $this->transition($companyId, InventorySetting::STATE_DISABLED, InventorySetting::STATE_PREPARING, function (InventorySetting $settings) {
            $settings->lifecycle_state = InventorySetting::STATE_PREPARING;
            $settings->save();

            return $settings;
        });
    }

    public function cancelPreparing(int $companyId): InventorySetting
    {
        return $this->transition($companyId, InventorySetting::STATE_PREPARING, InventorySetting::STATE_DISABLED, function (InventorySetting $settings) {
            $settings->lifecycle_state = InventorySetting::STATE_DISABLED;
            $settings->save();

            return $settings;
        });
    }

    public function activate(int $companyId, ?int $actorUserId = null): InventorySetting
    {
        return $this->transition($companyId, InventorySetting::STATE_PREPARING, InventorySetting::STATE_ACTIVE, function (InventorySetting $settings) use ($companyId, $actorUserId) {
            $gateResult = $this->checkActivationGates($companyId, $settings);

            if (!$gateResult->passed()) {
                throw new InvalidLifecycleTransitionException(sprintf(
                    'Cannot activate company %d: %s',
                    $companyId,
                    implode('; ', $gateResult->failureReasons())
                ));
            }

            $settings->lifecycle_state = InventorySetting::STATE_ACTIVE;
            $settings->cutover_at = now();
            $settings->activated_by = $actorUserId;
            $settings->activated_at = now();
            $settings->save();

            return $settings;
        });
    }

    public function suspend(int $companyId): InventorySetting
    {
        return $this->transition($companyId, InventorySetting::STATE_ACTIVE, InventorySetting::STATE_SUSPENDED, function (InventorySetting $settings) {
            $settings->lifecycle_state = InventorySetting::STATE_SUSPENDED;
            $settings->save();

            return $settings;
        });
    }

    public function resume(int $companyId, ?int $actorUserId = null): InventorySetting
    {
        return $this->transition($companyId, InventorySetting::STATE_SUSPENDED, InventorySetting::STATE_ACTIVE, function (InventorySetting $settings) use ($companyId, $actorUserId) {
            // Gates are re-checked, not cached from the original
            // activation - e.g. the default warehouse could have been
            // deactivated while suspended.
            $gateResult = $this->checkActivationGates($companyId, $settings);

            if (!$gateResult->passed()) {
                throw new InvalidLifecycleTransitionException(sprintf(
                    'Cannot resume company %d: %s',
                    $companyId,
                    implode('; ', $gateResult->failureReasons())
                ));
            }

            $settings->lifecycle_state = InventorySetting::STATE_ACTIVE;
            $settings->activated_by = $actorUserId;
            $settings->activated_at = now();
            $settings->save();

            return $settings;
        });
    }

    /**
     * Checks every activation gate this phase is able to establish, plus
     * one hard-blocking gate for the Phase 1B/1C tooling this phase
     * deliberately does not implement. Public so callers (UI, the
     * preparation command's reporting) can show gate status without
     * attempting a real transition.
     */
    public function checkActivationGates(int $companyId, ?InventorySetting $settings = null): ActivationGateResult
    {
        $settings ??= InventorySetting::forCompany($companyId);

        $gates = [];

        $gates['inventory_settings_exist'] = [
            'passed' => $settings !== null,
            'reason' => $settings !== null
                ? 'inventory_settings row exists.'
                : "No inventory_settings row exists for company {$companyId} - run inventory:prepare-company first.",
        ];

        if ($settings === null) {
            // Every subsequent gate is meaningless without a settings
            // row - report them all as failed-for-the-same-reason rather
            // than throwing, so the caller still gets one consistent
            // ActivationGateResult to inspect.
            foreach (['active_default_warehouse', 'product_inventory_settings_valid', 'inventory_units_present_for_tracked_products', 'no_cross_company_references', 'phase_1b_1c_tooling_available'] as $key) {
                $gates[$key] = ['passed' => false, 'reason' => 'Cannot evaluate - no inventory_settings row exists.'];
            }

            return new ActivationGateResult($gates);
        }

        $gates['active_default_warehouse'] = $this->checkActiveDefaultWarehouse($companyId, $settings);
        $gates['product_inventory_settings_valid'] = $this->checkProductInventorySettingsValid($companyId);
        $gates['inventory_units_present_for_tracked_products'] = $this->checkInventoryUnitsPresentForTrackedProducts($companyId);
        $gates['no_cross_company_references'] = $this->checkNoCrossCompanyReferences($companyId, $settings);

        // Deliberately hard-blocking, always false in Phase 1A: gates 3-5
        // of the originally-approved 5-gate design (legacy-adjustment
        // conversion reporting zero halts, opening-balance review
        // completed, ledger reconciliation reporting zero drift) all
        // depend on Phase 1B/1C tooling that does not exist yet. This
        // service fails closed rather than treating "not checkable" as
        // "passed."
        $gates['phase_1b_1c_tooling_available'] = [
            'passed' => false,
            'reason' => 'Legacy-adjustment conversion, opening-balance review, and ledger reconciliation gates require Phase 1B/1C tooling, which is not implemented in Phase 1A. This company cannot be activated until those phases ship.',
        ];

        return new ActivationGateResult($gates);
    }

    /**
     * @return array{passed: bool, reason: string}
     */
    private function checkActiveDefaultWarehouse(int $companyId, InventorySetting $settings): array
    {
        if ($settings->default_warehouse_id === null) {
            return ['passed' => false, 'reason' => 'No default warehouse has been chosen (inventory_settings.default_warehouse_id is null).'];
        }

        $warehouse = Warehouse::forCompany($companyId, $settings->default_warehouse_id);

        if ($warehouse === null) {
            return ['passed' => false, 'reason' => 'The configured default warehouse does not exist or does not belong to this company.'];
        }

        if (!$warehouse->isActive()) {
            return ['passed' => false, 'reason' => 'The configured default warehouse is not active.'];
        }

        return ['passed' => true, 'reason' => 'An active default warehouse is configured.'];
    }

    /**
     * @return array{passed: bool, reason: string}
     */
    private function checkProductInventorySettingsValid(int $companyId): array
    {
        // Every row's own tracking_mode/inventory_unit_id consistency is
        // already guaranteed by the chk_inventory_unit_required database
        // CHECK constraint - re-verified here defensively rather than
        // trusted blindly, per this whole phase's "do not assume"
        // standard, since a gate check is exactly the place a silent
        // schema/data drift should be caught rather than only relied on
        // implicitly.
        $invalidCount = ProductInventorySetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('tracking_mode', '!=', ProductInventorySetting::TRACKING_NONE)
            ->whereNull('inventory_unit_id')
            ->count();

        if ($invalidCount > 0) {
            return ['passed' => false, 'reason' => "{$invalidCount} product_inventory_settings row(s) have a tracking mode requiring an inventory unit but none is set."];
        }

        return ['passed' => true, 'reason' => 'All product_inventory_settings rows are internally valid.'];
    }

    /**
     * @return array{passed: bool, reason: string}
     */
    private function checkInventoryUnitsPresentForTrackedProducts(int $companyId): array
    {
        $trackedProductIds = Product::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('track_inventory', '1')
            ->where('type', '!=', 'service')
            ->pluck('id');

        if ($trackedProductIds->isEmpty()) {
            return ['passed' => true, 'reason' => 'No stock-tracked products exist for this company.'];
        }

        $preparedProductIds = ProductInventorySetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('product_id', $trackedProductIds)
            ->whereNotNull('inventory_unit_id')
            ->pluck('product_id');

        $missing = $trackedProductIds->diff($preparedProductIds);

        if ($missing->isNotEmpty()) {
            return ['passed' => false, 'reason' => "{$missing->count()} tracked product(s) have no product_inventory_settings row with an inventory unit - run inventory:prepare-company (it halts and reports each one) before activating."];
        }

        return ['passed' => true, 'reason' => 'Every stock-tracked product has an inventory unit configured.'];
    }

    /**
     * @return array{passed: bool, reason: string}
     */
    private function checkNoCrossCompanyReferences(int $companyId, InventorySetting $settings): array
    {
        // Redundant with the composite foreign keys (proposed-architecture.md
        // §6) by design - defense in depth, never relying on one layer
        // alone. Checks the two relationships a gate can meaningfully
        // re-verify without walking every row in the database.
        if ($settings->default_warehouse_id !== null) {
            $warehouseCompanyId = Warehouse::withoutGlobalScopes()
                ->where('id', $settings->default_warehouse_id)
                ->value('company_id');

            if ($warehouseCompanyId !== $companyId) {
                return ['passed' => false, 'reason' => 'The configured default warehouse belongs to a different company - this should be structurally impossible given the composite foreign key and indicates a serious inconsistency.'];
            }
        }

        $mismatchedSettings = ProductInventorySetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereHas('product', function ($query) use ($companyId) {
                $query->withoutGlobalScopes()->where('company_id', '!=', $companyId);
            })
            ->count();

        if ($mismatchedSettings > 0) {
            return ['passed' => false, 'reason' => "{$mismatchedSettings} product_inventory_settings row(s) reference a product belonging to a different company."];
        }

        return ['passed' => true, 'reason' => 'No cross-company references found.'];
    }

    /**
     * @param callable(InventorySetting): InventorySetting $callback
     */
    private function transition(int $companyId, string $fromState, string $toState, callable $callback): InventorySetting
    {
        return DB::transaction(function () use ($companyId, $fromState, $toState, $callback) {
            $settings = InventorySetting::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first();

            if ($settings === null) {
                throw new InvalidLifecycleTransitionException("No inventory_settings row exists for company {$companyId}.");
            }

            if ($settings->lifecycle_state !== $fromState) {
                throw new InvalidLifecycleTransitionException(sprintf(
                    'Cannot transition company %d from "%s" to "%s" - current state is "%s".',
                    $companyId,
                    $fromState,
                    $toState,
                    $settings->lifecycle_state
                ));
            }

            return $callback($settings);
        });
    }
}
