<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\Inventory\InventoryValidationException;
use App\Models\Company;
use App\Models\ProductInventorySetting;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Services\WarehouseBinService;
use App\Services\WarehouseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Phase 1A Task 10 (docs/erp/phase-1/proposed-architecture.md §5a/§5b).
 * Business-rule and tenant-isolation coverage for WarehouseService/
 * WarehouseBinService beyond what InventorySettingsUiSmokeTest's happy
 * path already exercises: duplicate-code rejection, every
 * delete/deactivate guard, and cross-company rejection at the service
 * layer (not just the database layer, proven separately in
 * InventoryDatabaseConstraintsTest).
 */
class WarehouseAndBinServiceTest extends TestCase
{
    use DatabaseTransactions;

    private function freshCompany(): Company
    {
        return Company::create([
            'company_name' => 'Service Test Co ' . uniqid(),
            'company_email' => 'service-test-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
    }

    public function test_duplicate_warehouse_code_within_a_company_is_rejected_with_a_clean_exception(): void
    {
        $company = $this->freshCompany();
        $service = app(WarehouseService::class);

        $service->create($company->id, ['code' => 'MAIN', 'name' => 'Main Warehouse']);

        $this->expectException(InventoryValidationException::class);
        $this->expectExceptionMessageMatches('/already in use/');
        $service->create($company->id, ['code' => 'MAIN', 'name' => 'Duplicate Warehouse']);
    }

    public function test_same_warehouse_code_is_allowed_across_different_companies(): void
    {
        $companyA = $this->freshCompany();
        $companyB = $this->freshCompany();
        $service = app(WarehouseService::class);

        $warehouseA = $service->create($companyA->id, ['code' => 'MAIN', 'name' => 'A Main']);
        $warehouseB = $service->create($companyB->id, ['code' => 'MAIN', 'name' => 'B Main']);

        $this->assertNotSame($warehouseA->id, $warehouseB->id);
        $this->assertSame('MAIN', $warehouseA->code);
        $this->assertSame('MAIN', $warehouseB->code);
    }

    public function test_set_default_rejects_a_warehouse_belonging_to_a_different_company(): void
    {
        $companyA = $this->freshCompany();
        $companyB = $this->freshCompany();
        $service = app(WarehouseService::class);

        $warehouseB = $service->create($companyB->id, ['code' => 'MAIN', 'name' => 'B Main']);

        $this->expectException(InventoryValidationException::class);
        $service->setDefault($companyA->id, $warehouseB->id);
    }

    public function test_set_default_rejects_an_inactive_warehouse(): void
    {
        $company = $this->freshCompany();
        $service = app(WarehouseService::class);

        $warehouse = $service->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);
        $service->deactivate($warehouse);

        $this->expectException(InventoryValidationException::class);
        $service->setDefault($company->id, $warehouse->id);
    }

    public function test_cannot_deactivate_the_current_default_warehouse(): void
    {
        $company = $this->freshCompany();
        $service = app(WarehouseService::class);

        $warehouse = $service->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);
        $service->setDefault($company->id, $warehouse->id);

        $this->expectException(InventoryValidationException::class);
        $this->expectExceptionMessageMatches('/default warehouse/');
        $service->deactivate($warehouse);
    }

    public function test_cannot_delete_a_warehouse_that_still_has_bins(): void
    {
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);
        $binService->create($company->id, $warehouse->id, ['code' => 'BIN-1', 'name' => 'Bin One']);

        $this->expectException(InventoryValidationException::class);
        $this->expectExceptionMessageMatches('/still has bins/');
        $warehouseService->delete($warehouse);
    }

    public function test_cannot_delete_a_warehouse_referenced_by_a_products_default_warehouse(): void
    {
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);

        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);

        $product = new \App\Models\Product();
        $product->forceFill(['company_id' => $company->id, 'name' => 'P', 'price' => '10'])->save();

        ProductInventorySetting::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'tracking_mode' => ProductInventorySetting::TRACKING_NONE,
            'valuation_method' => 'none',
            'default_warehouse_id' => $warehouse->id,
            'negative_stock_policy' => 'inherit_company',
        ]);

        $this->expectException(InventoryValidationException::class);
        $this->expectExceptionMessageMatches('/default warehouse/');
        $warehouseService->delete($warehouse);
    }

    public function test_warehouse_with_no_bins_and_no_references_deletes_successfully(): void
    {
        $company = $this->freshCompany();
        $service = app(WarehouseService::class);

        $warehouse = $service->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);
        $service->delete($warehouse);

        $this->assertNull(Warehouse::withoutGlobalScopes()->find($warehouse->id));
    }

    public function test_duplicate_bin_code_within_a_warehouse_is_rejected(): void
    {
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);
        $binService->create($company->id, $warehouse->id, ['code' => 'BIN-1', 'name' => 'Bin One']);

        $this->expectException(InventoryValidationException::class);
        $this->expectExceptionMessageMatches('/already in use/');
        $binService->create($company->id, $warehouse->id, ['code' => 'BIN-1', 'name' => 'Duplicate']);
    }

    public function test_same_bin_code_is_allowed_across_different_warehouses(): void
    {
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouse1 = $warehouseService->create($company->id, ['code' => 'WH1', 'name' => 'Warehouse 1']);
        $warehouse2 = $warehouseService->create($company->id, ['code' => 'WH2', 'name' => 'Warehouse 2']);

        $bin1 = $binService->create($company->id, $warehouse1->id, ['code' => 'BIN-1', 'name' => 'Bin One']);
        $bin2 = $binService->create($company->id, $warehouse2->id, ['code' => 'BIN-1', 'name' => 'Bin One']);

        $this->assertNotSame($bin1->id, $bin2->id);
    }

    public function test_cannot_add_a_bin_to_an_inactive_warehouse(): void
    {
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);
        $warehouseService->deactivate($warehouse);

        $this->expectException(InventoryValidationException::class);
        $binService->create($company->id, $warehouse->id, ['code' => 'BIN-1', 'name' => 'Bin One']);
    }

    public function test_setting_default_receiving_on_a_bin_from_a_different_company_is_rejected(): void
    {
        $companyA = $this->freshCompany();
        $companyB = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouseB = $warehouseService->create($companyB->id, ['code' => 'MAIN', 'name' => 'B Main']);
        $binB = $binService->create($companyB->id, $warehouseB->id, ['code' => 'BIN-1', 'name' => 'B Bin']);

        $this->expectException(InventoryValidationException::class);
        $binService->setDefaultReceiving($companyA->id, $binB->id);
    }

    public function test_cannot_deactivate_a_bin_that_is_a_current_default(): void
    {
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);
        $bin = $binService->create($company->id, $warehouse->id, ['code' => 'BIN-1', 'name' => 'Bin One']);
        $binService->setDefaultReceiving($company->id, $bin->id);

        $this->expectException(InventoryValidationException::class);
        $binService->deactivate($bin->fresh());
    }

    public function test_cannot_delete_a_bin_that_is_a_current_default(): void
    {
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);
        $bin = $binService->create($company->id, $warehouse->id, ['code' => 'BIN-1', 'name' => 'Bin One']);
        $binService->setDefaultShipping($company->id, $bin->id);

        $this->expectException(InventoryValidationException::class);
        $binService->delete($bin->fresh());
    }

    public function test_switching_default_receiving_bin_flips_the_previous_bin_off(): void
    {
        $company = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);
        $bin1 = $binService->create($company->id, $warehouse->id, ['code' => 'BIN-1', 'name' => 'Bin One']);
        $bin2 = $binService->create($company->id, $warehouse->id, ['code' => 'BIN-2', 'name' => 'Bin Two']);

        $binService->setDefaultReceiving($company->id, $bin1->id);
        $binService->setDefaultReceiving($company->id, $bin2->id);

        $this->assertFalse((bool) $bin1->fresh()->is_default_receiving);
        $this->assertTrue((bool) $bin2->fresh()->is_default_receiving);

        $defaultCount = WarehouseBin::withoutGlobalScopes()
            ->where('warehouse_id', $warehouse->id)
            ->where('is_default_receiving', true)
            ->count();
        $this->assertSame(1, $defaultCount);
    }

    public function test_forCompany_lookups_return_null_across_company_boundaries(): void
    {
        $companyA = $this->freshCompany();
        $companyB = $this->freshCompany();
        $warehouseService = app(WarehouseService::class);
        $binService = app(WarehouseBinService::class);

        $warehouseB = $warehouseService->create($companyB->id, ['code' => 'MAIN', 'name' => 'B Main']);
        $binB = $binService->create($companyB->id, $warehouseB->id, ['code' => 'BIN-1', 'name' => 'B Bin']);

        $this->assertNull(Warehouse::forCompany($companyA->id, $warehouseB->id));
        $this->assertNull(WarehouseBin::forCompany($companyA->id, $binB->id));
        $this->assertNotNull(Warehouse::forCompany($companyB->id, $warehouseB->id));
        $this->assertNotNull(WarehouseBin::forCompany($companyB->id, $binB->id));
    }
}
