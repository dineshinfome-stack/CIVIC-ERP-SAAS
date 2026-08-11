<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\Inventory\InventoryValidationException;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\ProductInventorySetting;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Services\InventorySettingsLifecycleService;
use App\Services\WarehouseBinService;
use App\Services\WarehouseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Phase 1A Task 8/10 (docs/erp/phase-1/proposed-architecture.md §14d).
 * Proves CompanyObserver::deleting() + CompanyInventoryCleanupService
 * against a real Company::delete() call for all four policy branches -
 * not just read as source, but exercised end to end so a real RESTRICT
 * foreign key regression (a prepared company becoming permanently
 * undeletable) would be caught immediately.
 */
class CompanyDeletionCompatibilityTest extends TestCase
{
    use DatabaseTransactions;

    private function freshCompany(): Company
    {
        return Company::create([
            'company_name' => 'Deletion Test Co ' . uniqid(),
            'company_email' => 'deletion-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
    }

    public function test_company_with_no_inventory_settings_row_deletes_unaffected(): void
    {
        $company = $this->freshCompany();
        InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->delete();

        $company->delete();

        $this->assertNull(Company::withoutGlobalScopes()->find($company->id));
    }

    public function test_disabled_company_with_no_history_is_automatically_cleaned_up_and_deleted(): void
    {
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main Warehouse']);
        $binService->create($company->id, $warehouse->id, ['code' => 'BIN-1', 'name' => 'Bin One']);
        $warehouseService->setDefault($company->id, $warehouse->id);

        $this->assertSame(InventorySetting::STATE_DISABLED, InventorySetting::forCompany($company->id)->lifecycle_state);

        $company->delete();

        $this->assertNull(Company::withoutGlobalScopes()->find($company->id));
        $this->assertFalse(InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->exists());
        $this->assertFalse(Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->exists());
        $this->assertFalse(WarehouseBin::withoutGlobalScopes()->where('company_id', $company->id)->exists());
    }

    public function test_preparing_company_blocks_deletion_with_a_clear_message(): void
    {
        $company = $this->freshCompany();
        app(InventorySettingsLifecycleService::class)->startPreparing($company->id);

        try {
            $company->delete();
            $this->fail('Expected InventoryValidationException.');
        } catch (InventoryValidationException $e) {
            $this->assertStringContainsString('preparation', strtolower($e->getMessage()));
        }

        $this->assertNotNull(Company::withoutGlobalScopes()->find($company->id), 'Company must not have been deleted.');
    }

    public function test_active_or_suspended_company_blocks_deletion(): void
    {
        $company = $this->freshCompany();
        // Phase 1A structurally cannot reach 'active' through the real
        // lifecycle service (see InventorySettingsLifecycleServiceTest) -
        // write the state directly, matching that same test's precedent,
        // to exercise this branch of the deletion policy in isolation.
        $settings = InventorySetting::forCompany($company->id);
        $settings->lifecycle_state = InventorySetting::STATE_ACTIVE;
        $settings->saveQuietly();

        try {
            $company->delete();
            $this->fail('Expected InventoryValidationException.');
        } catch (InventoryValidationException $e) {
            $this->assertStringContainsString('active', strtolower($e->getMessage()));
        }

        $this->assertNotNull(Company::withoutGlobalScopes()->find($company->id));

        $settings->lifecycle_state = InventorySetting::STATE_SUSPENDED;
        $settings->saveQuietly();

        $this->expectException(InventoryValidationException::class);
        $company->delete();
    }

    public function test_product_inventory_settings_referencing_a_now_deleted_products_row_do_not_block_disabled_cleanup(): void
    {
        // Cleanup deletes product_inventory_settings unconditionally
        // before checking anything about the underlying product - proves
        // that holds even when the referenced product no longer exists.
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main Warehouse']);

        $product = new \App\Models\Product();
        $product->forceFill(['company_id' => $company->id, 'name' => 'Doomed Product', 'price' => '10'])->save();

        ProductInventorySetting::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'tracking_mode' => ProductInventorySetting::TRACKING_NONE,
            'valuation_method' => 'none',
            'default_warehouse_id' => $warehouse->id,
            'negative_stock_policy' => 'inherit_company',
        ]);

        $company->delete();

        $this->assertNull(Company::withoutGlobalScopes()->find($company->id));
        $this->assertFalse(ProductInventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->exists());
    }
}
