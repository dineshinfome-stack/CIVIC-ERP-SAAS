<?php

namespace App\Services;

use App\Exceptions\Inventory\InventoryValidationException;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\ProductInventorySetting;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1A (docs/erp/phase-1/proposed-architecture.md §14d). Called
 * from CompanyObserver::deleting() for every company deletion attempt.
 * Without this, `inventory_settings.company_id`'s RESTRICT foreign key
 * would make ANY prepared company - even one that never activated
 * inventory - undeletable through the existing SuperAdmin company
 * deletion flow the moment it carries an inventory_settings row.
 *
 * Policy, by lifecycle_state:
 * - no inventory_settings row at all: unaffected, does nothing.
 * - `disabled`, no ledger history: cleans up product_inventory_settings/
 *   warehouse_bins/inventory_settings/warehouses in dependency-safe
 *   order, then lets the company delete proceed.
 * - `preparing`: rejects the deletion - requires explicit cancellation
 *   (InventorySettingsLifecycleService::cancelPreparing()) first, never
 *   an automatic side effect of the delete attempt.
 * - `active`/`suspended`, or any state with ledger history regardless
 *   of lifecycle_state: rejects the deletion outright - archival/
 *   deactivation only, no cleanup path, no override.
 *
 * Never touches another company's rows - every query is explicitly
 * scoped to the one company being deleted, never relying on the global
 * scope alone (this runs from a model observer during deletion, a
 * context where auth()/session state should not be trusted for tenant
 * scoping either way).
 */
class CompanyInventoryCleanupService
{
    public function prepareForDeletion(Company $company): void
    {
        $settings = InventorySetting::forCompany($company->id);

        if ($settings === null) {
            // Never prepared - legacy/unchanged behavior, nothing to do.
            return;
        }

        if ($settings->hasLedgerHistory()) {
            throw new InventoryValidationException(
                "Cannot delete company {$company->id}: it has posted inventory ledger history. Deactivate or archive it instead."
            );
        }

        if ($settings->lifecycle_state === InventorySetting::STATE_PREPARING) {
            throw new InventoryValidationException(
                "Cannot delete company {$company->id}: inventory setup is in progress. Cancel preparation first."
            );
        }

        if (in_array($settings->lifecycle_state, [InventorySetting::STATE_ACTIVE, InventorySetting::STATE_SUSPENDED], true)) {
            throw new InventoryValidationException(
                "Cannot delete company {$company->id}: its inventory ledger is {$settings->lifecycle_state}. Deactivate or archive it instead."
            );
        }

        // Only reachable when lifecycle_state === 'disabled' and there
        // is no ledger history - safe to clean up automatically.
        $this->cleanupDisabled($company->id);
    }

    private function cleanupDisabled(int $companyId): void
    {
        DB::transaction(function () use ($companyId) {
            // Dependency-safe order: children before parents, and
            // inventory_settings (which references warehouses via
            // default_warehouse_id) before warehouses itself, so no
            // RESTRICT foreign key is ever violated mid-cleanup.
            ProductInventorySetting::withoutGlobalScopes()->where('company_id', $companyId)->delete();
            InventorySetting::withoutGlobalScopes()->where('company_id', $companyId)->delete();
            WarehouseBin::withoutGlobalScopes()->where('company_id', $companyId)->delete();
            Warehouse::withoutGlobalScopes()->where('company_id', $companyId)->delete();
        });
    }
}
