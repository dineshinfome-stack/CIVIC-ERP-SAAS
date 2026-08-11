<?php

namespace Tests\Feature\Inventory;

use App\Models\Company;
use App\Models\ProductInventorySetting;
use App\Models\UnitType;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Services\WarehouseService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1A Task 10 (docs/erp/phase-1/proposed-architecture.md §6, §10a).
 * Proves the database itself - not application code - enforces the
 * schema invariants: the two CHECK constraints on
 * product_inventory_settings, and composite-foreign-key rejection of
 * cross-company references on warehouse_bins and
 * product_inventory_settings. Every assertion here issues raw SQL
 * against civicdemo_test so a constraint silently dropped or weakened
 * in a future migration would fail this suite immediately.
 */
class InventoryDatabaseConstraintsTest extends TestCase
{
    use DatabaseTransactions;

    private function freshCompany(): Company
    {
        return Company::create([
            'company_name' => 'DB Constraint Test Co ' . uniqid(),
            'company_email' => 'db-constraint-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
    }

    public function test_chk_inventory_unit_required_rejects_tracked_product_with_no_unit(): void
    {
        $company = $this->freshCompany();
        $product = new \App\Models\Product();
        $product->forceFill(['company_id' => $company->id, 'name' => 'P', 'price' => '10'])->save();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_inventory_unit_required/');

        DB::table('product_inventory_settings')->insert([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'tracking_mode' => 'quantity_only',
            'valuation_method' => 'none',
            'inventory_unit_id' => null,
            'negative_stock_policy' => 'inherit_company',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_chk_inventory_unit_required_allows_none_tracking_with_no_unit(): void
    {
        $company = $this->freshCompany();
        $product = new \App\Models\Product();
        $product->forceFill(['company_id' => $company->id, 'name' => 'P', 'price' => '10'])->save();

        $id = DB::table('product_inventory_settings')->insertGetId([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'tracking_mode' => 'none',
            'valuation_method' => 'none',
            'inventory_unit_id' => null,
            'negative_stock_policy' => 'inherit_company',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertNotNull(DB::table('product_inventory_settings')->find($id));
    }

    public function test_chk_reorder_level_non_negative_rejects_negative_value(): void
    {
        $company = $this->freshCompany();
        $product = new \App\Models\Product();
        $product->forceFill(['company_id' => $company->id, 'name' => 'P', 'price' => '10'])->save();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/chk_reorder_level_non_negative/');

        DB::table('product_inventory_settings')->insert([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'tracking_mode' => 'none',
            'valuation_method' => 'none',
            'reorder_level' => -1,
            'negative_stock_policy' => 'inherit_company',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_warehouse_bin_composite_fk_rejects_cross_company_warehouse_reference(): void
    {
        $companyA = $this->freshCompany();
        $companyB = $this->freshCompany();
        $warehouseB = app(WarehouseService::class)->create($companyB->id, ['code' => 'MAIN', 'name' => 'B Warehouse']);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/foreign key constraint fails/');

        DB::table('warehouse_bins')->insert([
            'company_id' => $companyA->id,
            'warehouse_id' => $warehouseB->id,
            'code' => 'BIN-X',
            'name' => 'Cross Company Bin',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_product_inventory_settings_composite_fk_rejects_cross_company_product_reference(): void
    {
        $companyA = $this->freshCompany();
        $companyB = $this->freshCompany();
        $productB = new \App\Models\Product();
        $productB->forceFill(['company_id' => $companyB->id, 'name' => 'B Product', 'price' => '10'])->save();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/foreign key constraint fails/');

        DB::table('product_inventory_settings')->insert([
            'company_id' => $companyA->id,
            'product_id' => $productB->id,
            'tracking_mode' => 'none',
            'valuation_method' => 'none',
            'negative_stock_policy' => 'inherit_company',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_inventory_settings_composite_fk_rejects_cross_company_default_warehouse(): void
    {
        $companyA = $this->freshCompany();
        $companyB = $this->freshCompany();
        $warehouseB = app(WarehouseService::class)->create($companyB->id, ['code' => 'MAIN', 'name' => 'B Warehouse']);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/foreign key constraint fails/');

        DB::table('inventory_settings')->where('company_id', $companyA->id)->update([
            'default_warehouse_id' => $warehouseB->id,
        ]);
    }

    public function test_only_one_row_per_warehouse_can_hold_the_default_receiving_flag_at_the_database_level(): void
    {
        $company = $this->freshCompany();
        $warehouse = app(WarehouseService::class)->create($company->id, ['code' => 'MAIN', 'name' => 'Main']);

        $bin1 = new WarehouseBin();
        $bin1->forceFill([
            'company_id' => $company->id,
            'warehouse_id' => $warehouse->id,
            'code' => 'BIN-1',
            'name' => 'Bin 1',
            'status' => 'active',
            'is_default_receiving' => true,
        ])->save();

        $bin2 = new WarehouseBin();
        $bin2->company_id = $company->id;
        $bin2->warehouse_id = $warehouse->id;
        $bin2->code = 'BIN-2';
        $bin2->name = 'Bin 2';
        $bin2->status = 'active';
        $bin2->save();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/warehouse_bins_default_receiving_unique/');

        DB::table('warehouse_bins')->where('id', $bin2->id)->update(['is_default_receiving' => 1]);
    }

    public function test_products_company_id_id_unique_index_exists_for_composite_fk_targets(): void
    {
        $indexes = DB::select("SHOW INDEX FROM products WHERE Key_name = 'products_company_id_id_unique'");
        $this->assertNotEmpty($indexes, 'products must carry the composite (company_id, id) unique index every Phase 1A child table\'s composite FK depends on.');
    }
}
