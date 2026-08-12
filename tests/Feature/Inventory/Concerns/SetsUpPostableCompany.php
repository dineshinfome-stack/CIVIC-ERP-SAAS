<?php

namespace Tests\Feature\Inventory\Concerns;

use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Product;
use App\Models\ProductInventorySetting;
use App\Models\UnitType;
use App\Models\Warehouse;
use App\Services\WarehouseService;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1B test fixture helper, shared across the new Phase 1B test
 * files (a heavier fixture than Phase 1A's own per-file freshCompany()
 * pattern, since posting requires a canonical-unit-matched
 * product_inventory_settings row and an `active` lifecycle_state).
 * Every fixture created here belongs to a brand-new Company - never
 * company_id=1 or any other pre-existing row - so DatabaseTransactions'
 * automatic rollback is the only cleanup any test needs.
 */
trait SetsUpPostableCompany
{
    private function freshCompany(): Company
    {
        return Company::create([
            'company_name' => 'Ledger Test Co ' . uniqid(),
            'company_email' => 'ledger-test-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
    }

    private function makeUnit(Company $company): UnitType
    {
        return UnitType::create(['unit_type' => 'Nos', 'company_id' => $company->id]);
    }

    private function makeTrackedProduct(Company $company, UnitType $unit): Product
    {
        $product = new Product();
        $product->forceFill([
            'company_id' => $company->id,
            'name' => 'Ledger Test Product ' . uniqid(),
            'price' => '10',
            'track_inventory' => '1',
            'type' => 'product',
            'unit_id' => $unit->id,
        ])->save();

        return $product;
    }

    private function makeAdjustmentReason(Company $company): int
    {
        return DB::table('purchase_stock_adjustment_reasons')->insertGetId([
            'company_id' => $company->id,
            'name' => 'Test Reason',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeProductInventorySettings(Company $company, Product $product, UnitType $unit): ProductInventorySetting
    {
        return ProductInventorySetting::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'tracking_mode' => 'quantity_only',
            'inventory_unit_id' => $unit->id,
            'negative_stock_policy' => 'inherit_company',
        ]);
    }

    /**
     * Full postable setup: `active` inventory_settings (a direct test
     * fixture bypass of the real activation flow - Phase 1A's own gate 6
     * is hardcoded to fail, see docs/erp/phase-1b/current-foundation-audit.md
     * - not a claim real activation was exercised), a canonical-unit
     * -matched product_inventory_settings row, and a warehouse.
     *
     * @return array{company: Company, unit: UnitType, product: Product, pis: ProductInventorySetting, settings: InventorySetting, warehouse: Warehouse}
     */
    private function makePostableCompany(): array
    {
        $company = $this->freshCompany();
        $unit = $this->makeUnit($company);
        $product = $this->makeTrackedProduct($company, $unit);
        $pis = $this->makeProductInventorySettings($company, $product, $unit);

        // CompanyObserver already creates a `disabled` inventory_settings
        // row as a side effect of Company::create() (confirmed by
        // Phase 1A's own PrepareCompanyForInventoryCommandTest, which
        // removes it before testing "no row exists yet" behavior) -
        // fetch-and-update that row rather than a second, colliding
        // create() against its own primary key.
        $settings = InventorySetting::forCompany($company->id)
            ?? InventorySetting::withoutGlobalScopes()->create(['company_id' => $company->id, 'lifecycle_state' => InventorySetting::STATE_DISABLED]);
        $settings->lifecycle_state = InventorySetting::STATE_ACTIVE;
        $settings->negative_stock_policy = 'block';
        $settings->save();

        $warehouse = app(WarehouseService::class)->create($company->id, ['code' => 'MAIN', 'name' => 'Main Warehouse']);

        return compact('company', 'unit', 'product', 'pis', 'settings', 'warehouse');
    }
}
