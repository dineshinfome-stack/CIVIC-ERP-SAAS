<?php

namespace Tests\Feature\Inventory;

use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Product;
use App\Models\ProductInventorySetting;
use App\Models\UnitType;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1A Task 10 (docs/erp/phase-1/proposed-architecture.md §14b).
 * Proves inventory:prepare-company's guarded, idempotent, halt-on-bad-data
 * behavior against real rows - dry-run genuinely writes nothing, a
 * second real run is a no-op, and a product with no unit_id is halted
 * (skipped) without aborting preparation of the rest of the company.
 */
class PrepareCompanyForInventoryCommandTest extends TestCase
{
    use DatabaseTransactions;

    private function freshCompany(): Company
    {
        return Company::create([
            'company_name' => 'Prepare Cmd Test Co ' . uniqid(),
            'company_email' => 'prepare-cmd-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
    }

    private function trackedProduct(Company $company, ?UnitType $unit): Product
    {
        $product = new Product();
        $product->forceFill([
            'company_id' => $company->id,
            'name' => 'Tracked Product ' . uniqid(),
            'price' => '10',
            'track_inventory' => '1',
            'type' => 'product',
            'unit_id' => $unit?->id,
        ])->save();

        return $product;
    }

    public function test_invalid_company_id_fails_cleanly(): void
    {
        $exitCode = Artisan::call('inventory:prepare-company', ['company' => '999999999']);

        $this->assertSame(1, $exitCode);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $company = $this->freshCompany();
        // CompanyObserver already created an inventory_settings row -
        // remove it so this test observes the command's own dry-run
        // reporting of "would be created" cleanly.
        InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->delete();

        $unit = UnitType::withoutGlobalScopes()->where('company_id', $company->id)->first()
            ?? UnitType::create(['unit_type' => 'Nos', 'company_id' => $company->id]);
        $product = $this->trackedProduct($company, $unit);

        Artisan::call('inventory:prepare-company', ['company' => $company->id, '--dry-run' => true]);

        $this->assertFalse(Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->exists());
        $this->assertFalse(InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->exists());
        $this->assertFalse(ProductInventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->where('product_id', $product->id)->exists());
    }

    public function test_real_run_creates_warehouse_settings_and_product_inventory_settings(): void
    {
        $company = $this->freshCompany();
        $unit = UnitType::create(['unit_type' => 'Nos', 'company_id' => $company->id]);
        $product = $this->trackedProduct($company, $unit);

        $exitCode = Artisan::call('inventory:prepare-company', ['company' => $company->id]);

        $this->assertSame(0, $exitCode);

        $warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->where('code', 'MAIN')->first();
        $this->assertNotNull($warehouse);

        $this->assertTrue(InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->where('lifecycle_state', InventorySetting::STATE_DISABLED)->exists());

        $productSetting = ProductInventorySetting::forCompany($company->id, $product->id);
        $this->assertNotNull($productSetting);
        $this->assertSame(ProductInventorySetting::TRACKING_QUANTITY_ONLY, $productSetting->tracking_mode);
        $this->assertSame($unit->id, $productSetting->inventory_unit_id);
        $this->assertSame($warehouse->id, $productSetting->default_warehouse_id);
    }

    public function test_second_run_is_idempotent_and_creates_no_duplicates(): void
    {
        $company = $this->freshCompany();
        $unit = UnitType::create(['unit_type' => 'Nos', 'company_id' => $company->id]);
        $this->trackedProduct($company, $unit);

        Artisan::call('inventory:prepare-company', ['company' => $company->id]);
        $warehouseCountAfterFirst = Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->count();
        $settingsCountAfterFirst = InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->count();
        $productSettingsCountAfterFirst = ProductInventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->count();

        $exitCode = Artisan::call('inventory:prepare-company', ['company' => $company->id]);

        $this->assertSame(0, $exitCode);
        $this->assertSame($warehouseCountAfterFirst, Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertSame($settingsCountAfterFirst, InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertSame($productSettingsCountAfterFirst, ProductInventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->count());
    }

    public function test_product_missing_unit_id_is_halted_without_aborting_the_rest_of_the_run(): void
    {
        $company = $this->freshCompany();
        $unit = UnitType::create(['unit_type' => 'Nos', 'company_id' => $company->id]);

        // Product::save() auto-fills a null unit_id from the company's
        // first unit type (App\Traits\UnitTypeSaveTrait) - genuinely
        // null unit_id only occurs in practice via legacy/imported data
        // that predates that trait, so a raw insert (bypassing Eloquent
        // entirely) is the faithful way to reproduce it here.
        $badProductId = DB::table('products')->insertGetId([
            'company_id' => $company->id,
            'name' => 'Bad Product ' . uniqid(),
            'price' => '10',
            'track_inventory' => '1',
            'type' => 'product',
            'unit_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $goodProduct = $this->trackedProduct($company, $unit);

        $exitCode = Artisan::call('inventory:prepare-company', ['company' => $company->id]);

        $this->assertSame(0, $exitCode);
        $this->assertNull(ProductInventorySetting::forCompany($company->id, $badProductId));
        $this->assertNotNull(ProductInventorySetting::forCompany($company->id, $goodProduct->id));
    }
}
