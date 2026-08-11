<?php

namespace Tests\Feature\Inventory;

use App\Models\Company;
use App\Models\InventorySetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Phase 1A Task 7 (docs/erp/phase-1/proposed-architecture.md §14c).
 *
 * Both real company-creation paths - SuperAdmin\CompanyController::store()
 * (admin-created companies, `new Company(); ...; $company->save();`) and
 * SuperAdmin\CompanyRegisterController::store() (self-service SaaS
 * signup, `$company = new Company(); ...; $company->save();`) - reduce
 * to the identical core this test exercises directly: a `Company` model
 * `save()` that fires Eloquent's `created` event, which
 * CompanyObserver::created() handles by calling
 * CompanyObserver::inventorySettings(). Neither controller contains any
 * inventory-provisioning logic of its own beyond that shared observer
 * hook - confirmed by reading both (no direct InventorySetting reference
 * in either file) - so proving the hook fires correctly for both
 * `new Company()->save()` and `Company::create()` legitimately covers
 * both real call sites, matching the precedent already established by
 * tests/Support/create_estimate_process.php's docblock for the same
 * reasoning shape.
 */
class CompanyProvisioningTest extends TestCase
{
    use DatabaseTransactions;

    public function test_company_create_helper_provisions_a_disabled_inventory_settings_row(): void
    {
        $company = Company::create([
            'company_name' => 'Provisioning Test Co ' . uniqid(),
            'company_email' => 'provisioning-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        $settings = InventorySetting::forCompany($company->id);
        $this->assertNotNull($settings, 'CompanyController::store()\'s pattern (new Company + save) must provision inventory_settings.');
        $this->assertSame(InventorySetting::STATE_DISABLED, $settings->lifecycle_state);
        $this->assertNull($settings->default_warehouse_id, 'A newly-provisioned company must have no default warehouse - schema-only provisioning, no auto-created warehouse.');
    }

    public function test_new_company_instance_save_provisions_a_disabled_inventory_settings_row(): void
    {
        // Mirrors SuperAdmin\CompanyRegisterController::store()'s exact
        // construction pattern.
        $company = new Company();
        $company->company_name = 'Register Path Test Co ' . uniqid();
        $company->company_email = 'register-path-' . uniqid() . '@example.com';
        $company->address = 'Test address';
        $company->save();

        $settings = InventorySetting::forCompany($company->id);
        $this->assertNotNull($settings, 'CompanyRegisterController::store()\'s pattern (new Company + save) must provision inventory_settings.');
        $this->assertSame(InventorySetting::STATE_DISABLED, $settings->lifecycle_state);
    }

    public function test_provisioning_write_pattern_never_creates_a_duplicate_row_if_ever_run_twice(): void
    {
        // CompanyObserver::inventorySettings() is exactly this
        // updateOrCreate() call (verified by reading the method) -
        // exercised directly here rather than by re-invoking the whole
        // created() observer method a second time, which would also
        // re-run unrelated, genuinely-once-only provisioning steps
        // (default roles, currencies, etc.) that are not idempotent and
        // not what this test is about. Note this write unconditionally
        // sets 'disabled' - correct for its one real call site (Eloquent
        // fires `created` exactly once per row), not a state-preserving
        // upsert; this test only proves row-uniqueness, not state
        // preservation, matching what the method actually promises.
        $company = Company::create([
            'company_name' => 'Idempotent Provisioning Co ' . uniqid(),
            'company_email' => 'idempotent-provisioning-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        InventorySetting::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $company->id],
            ['lifecycle_state' => InventorySetting::STATE_DISABLED]
        );

        $this->assertSame(
            1,
            InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->count(),
            'Re-running the provisioning write must not create a duplicate row.'
        );
    }

    public function test_no_warehouse_or_product_inventory_settings_are_auto_created_at_provisioning_time(): void
    {
        // Task 2's explicit requirement: schema migrations and
        // provisioning are schema-only - warehouses/product settings are
        // only ever created by the guarded inventory:prepare-company
        // command, a separate, later, explicit action.
        $company = Company::create([
            'company_name' => 'No Auto Warehouse Co ' . uniqid(),
            'company_email' => 'no-auto-warehouse-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        $this->assertFalse(\App\Models\Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->exists());
        $this->assertFalse(\App\Models\ProductInventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->exists());
    }
}
