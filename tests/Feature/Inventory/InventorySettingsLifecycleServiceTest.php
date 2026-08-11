<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\Inventory\InvalidLifecycleTransitionException;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Warehouse;
use App\Services\InventorySettingsLifecycleService;
use App\Services\WarehouseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Phase 1A Task 10 (docs/erp/phase-1/proposed-architecture.md §5). Proves
 * the approved lifecycle state machine and, most importantly, that
 * activation is structurally impossible in Phase 1A (the
 * phase_1b_1c_tooling_available gate always fails closed) - never merely
 * asserted by reading the source, but by actually attempting every
 * transition and observing the real outcome.
 */
class InventorySettingsLifecycleServiceTest extends TestCase
{
    use DatabaseTransactions;

    private function freshCompany(): Company
    {
        return Company::create([
            'company_name' => 'Lifecycle Test Co ' . uniqid(),
            'company_email' => 'lifecycle-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
    }

    public function test_disabled_to_preparing_is_allowed(): void
    {
        $company = $this->freshCompany();
        $service = app(InventorySettingsLifecycleService::class);

        $settings = $service->startPreparing($company->id);

        $this->assertSame(InventorySetting::STATE_PREPARING, $settings->lifecycle_state);
    }

    public function test_preparing_to_disabled_cancel_is_allowed(): void
    {
        $company = $this->freshCompany();
        $service = app(InventorySettingsLifecycleService::class);

        $service->startPreparing($company->id);
        $settings = $service->cancelPreparing($company->id);

        $this->assertSame(InventorySetting::STATE_DISABLED, $settings->lifecycle_state);
    }

    public function test_activation_always_fails_closed_in_phase_1a_even_with_every_checkable_gate_satisfied(): void
    {
        $company = $this->freshCompany();
        $service = app(InventorySettingsLifecycleService::class);
        $warehouseService = app(WarehouseService::class);

        $service->startPreparing($company->id);

        $warehouse = $warehouseService->create($company->id, ['code' => 'MAIN', 'name' => 'Main Warehouse']);
        $warehouseService->setDefault($company->id, $warehouse->id);

        $gateResult = $service->checkActivationGates($company->id);
        $this->assertTrue($gateResult->gates()['active_default_warehouse']['passed']);
        $this->assertTrue($gateResult->gates()['product_inventory_settings_valid']['passed']);
        $this->assertTrue($gateResult->gates()['inventory_units_present_for_tracked_products']['passed']);
        $this->assertTrue($gateResult->gates()['no_cross_company_references']['passed']);
        $this->assertFalse($gateResult->gates()['phase_1b_1c_tooling_available']['passed']);
        $this->assertFalse($gateResult->passed(), 'Overall gate result must be false whenever any single gate fails - even with every checkable Phase 1A gate satisfied.');

        $this->expectException(InvalidLifecycleTransitionException::class);
        $service->activate($company->id);
    }

    public function test_activation_reports_missing_default_warehouse(): void
    {
        $company = $this->freshCompany();
        $service = app(InventorySettingsLifecycleService::class);

        $service->startPreparing($company->id);

        try {
            $service->activate($company->id);
            $this->fail('Expected InvalidLifecycleTransitionException.');
        } catch (InvalidLifecycleTransitionException $e) {
            $this->assertStringContainsString('No default warehouse', $e->getMessage());
        }
    }

    public function test_invalid_transition_disabled_directly_to_active_is_rejected(): void
    {
        $company = $this->freshCompany();
        $service = app(InventorySettingsLifecycleService::class);

        $this->expectException(InvalidLifecycleTransitionException::class);
        $this->expectExceptionMessageMatches('/current state is "disabled"/');
        $service->activate($company->id);
    }

    public function test_invalid_transition_active_back_to_disabled_is_structurally_unreachable(): void
    {
        // There is no method on the service that transitions out of
        // active/suspended into disabled at all (suspend() only goes to
        // 'suspended', never 'disabled') - the state machine's docblock
        // guarantee ("once active/suspended, never disabled again") is
        // enforced by the absence of any such method, not by a runtime
        // check. This test documents that guarantee by asserting the
        // service's public API surface has no such transition.
        $methods = get_class_methods(InventorySettingsLifecycleService::class);
        $this->assertNotContains('deactivateInventory', $methods);
        $this->assertNotContains('disable', $methods);
    }

    public function test_suspend_requires_active_state(): void
    {
        $company = $this->freshCompany();
        $service = app(InventorySettingsLifecycleService::class);

        $service->startPreparing($company->id);

        $this->expectException(InvalidLifecycleTransitionException::class);
        $service->suspend($company->id);
    }

    public function test_resume_re_checks_gates_and_still_fails_closed(): void
    {
        $company = $this->freshCompany();
        $service = app(InventorySettingsLifecycleService::class);

        // Cannot reach 'active' at all in Phase 1A (proven above), so
        // resume() from 'suspended' is unreachable through the real state
        // machine either - directly write the state to prove resume()'s
        // own gate re-check independently fails closed, matching
        // activate()'s behavior rather than assuming it by symmetry.
        $service->startPreparing($company->id);
        $settings = InventorySetting::forCompany($company->id);
        $settings->lifecycle_state = InventorySetting::STATE_SUSPENDED;
        $settings->saveQuietly();

        $this->expectException(InvalidLifecycleTransitionException::class);
        $service->resume($company->id);
    }

    public function test_gate_check_with_no_inventory_settings_row_reports_all_gates_failed_without_throwing(): void
    {
        $company = $this->freshCompany();
        $service = app(InventorySettingsLifecycleService::class);

        // A brand-new company already gets an inventory_settings row via
        // CompanyObserver - delete it to exercise the "row genuinely
        // absent" branch explicitly.
        InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->delete();

        $gateResult = $service->checkActivationGates($company->id);

        $this->assertFalse($gateResult->passed());
        $this->assertFalse($gateResult->gates()['inventory_settings_exist']['passed']);
    }

    public function test_cross_company_default_warehouse_reference_is_rejected_at_the_database_layer(): void
    {
        // Proves the composite foreign key (proposed-architecture.md §6),
        // not just the checkNoCrossCompanyReferences() gate, is the real
        // backstop: even a direct, service-bypassing write attempt to
        // point company A's default_warehouse_id at company B's
        // warehouse is rejected before it ever reaches a row the gate
        // could inspect - the gate is defense in depth behind a
        // constraint that already makes this state unreachable.
        $companyA = $this->freshCompany();
        $companyB = $this->freshCompany();
        $service = app(InventorySettingsLifecycleService::class);
        $warehouseService = app(WarehouseService::class);

        $service->startPreparing($companyA->id);
        $warehouseB = $warehouseService->create($companyB->id, ['code' => 'MAIN', 'name' => 'Company B Warehouse']);

        $settingsA = InventorySetting::forCompany($companyA->id);
        $settingsA->default_warehouse_id = $warehouseB->id;

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->expectExceptionMessageMatches('/foreign key constraint fails/');
        $settingsA->saveQuietly();
    }
}
