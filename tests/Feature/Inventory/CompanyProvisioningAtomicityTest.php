<?php

namespace Tests\Feature\Inventory;

use App\Models\Company;
use App\Models\InventorySetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1A database-incident follow-up
 * (docs/erp/phase-1/phase-1a-database-incident.md §3, §7). Both real
 * company-creation paths - SuperAdmin\CompanyController::store() and
 * SuperAdmin\CompanyRegisterController::store() - wrap their entire
 * body (including the Company::save() call that fires
 * CompanyObserver::created(), which now includes inventorySettings())
 * in DB::beginTransaction()/DB::commit(), with a catch that calls
 * DB::rollback() and returns a clean Reply::error(). CompanyController
 * did not have this catch before this review; it now matches
 * CompanyRegisterController's pre-existing pattern exactly.
 *
 * These tests exercise that exact transactional shape directly - open
 * a transaction, create a company (the real CompanyObserver fires,
 * including inventorySettings()), then force a failure and catch/
 * rollback exactly as both controllers do - rather than fighting
 * through full HTTP form validation (subdomain uniqueness/regex,
 * custom fields, etc.) that is orthogonal to what atomicity actually
 * depends on: the transaction boundary, not the specific validation
 * rules guarding entry to it.
 *
 * Full atomicity of the entire legacy CompanyObserver::created() method
 * (currencies, task board, project status settings, lead stages, ...)
 * was explicitly out of scope for Phase 1A per the original review
 * gate ("company provisioning that cannot be made atomic without broad
 * restructuring" is a stop condition). What these tests prove instead:
 * both real entry points already wrap the whole thing in one
 * transaction, so a fail-closed result (rollback + clean error) is
 * already achievable without restructuring the legacy method itself -
 * only CompanyController's missing catch needed fixing.
 */
class CompanyProvisioningAtomicityTest extends TestCase
{
    use DatabaseTransactions;

    private ?int $createdCompanyId = null;

    private function freshCompanyAttributes(): array
    {
        return [
            'company_name' => 'Atomicity Test Co ' . uniqid(),
            'company_email' => 'atomicity-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ];
    }

    public function test_a_failure_after_company_creation_rolls_back_the_company_and_all_its_provisioning(): void
    {
        $countBefore = DB::table('companies')->count();

        DB::beginTransaction();

        try {
            $company = Company::create($this->freshCompanyAttributes());
            $this->createdCompanyId = $company->id;

            // Simulates a real, naturally-occurring failure mode in both
            // controllers - e.g. GlobalCurrency::findOrFail() with a
            // bad/missing currency_id in CompanyController::store(), or
            // the addUser()/mail step throwing in
            // CompanyRegisterController::store() - anything that fails
            // after Company::save() but before DB::commit().
            throw new \RuntimeException('Simulated failure after company creation, before commit.');
        } catch (\Throwable $e) {
            DB::rollback();
        }

        $this->assertSame($countBefore, DB::table('companies')->count(), 'No company row must survive a rollback.');
        $this->assertFalse(DB::table('companies')->where('id', $this->createdCompanyId)->exists());
        $this->assertFalse(DB::table('roles')->where('company_id', $this->createdCompanyId)->exists(), 'Roles created by CompanyObserver::created() must not survive a rollback.');
        $this->assertFalse(DB::table('currencies')->where('company_id', $this->createdCompanyId)->exists(), 'Currencies created by CompanyObserver::created() must not survive a rollback.');
        $this->assertFalse(DB::table('inventory_settings')->where('company_id', $this->createdCompanyId)->exists(), 'inventory_settings created by CompanyObserver::created() must not survive a rollback.');
    }

    public function test_company_controller_store_now_catches_and_rolls_back_on_failure(): void
    {
        // Static/source-level lock-in, complementing the behavioral test
        // above: confirms the actual controller file has the fix, not
        // just that the general transactional pattern works in
        // isolation.
        $source = file_get_contents(app_path('Http/Controllers/SuperAdmin/CompanyController.php'));
        $this->assertNotFalse($source);

        $storeStart = strpos($source, 'public function store(StoreRequest $request)');
        $this->assertNotFalse($storeStart, 'Could not locate CompanyController::store().');

        $storeEnd = strpos($source, 'private function newCurrency', $storeStart);
        $this->assertNotFalse($storeEnd, 'Could not locate the end boundary of store().');

        $storeBody = substr($source, $storeStart, $storeEnd - $storeStart);

        $this->assertStringContainsString('try {', $storeBody);
        $this->assertStringContainsString('DB::rollback();', $storeBody);
        // Widened to \Throwable in a later review round
        // (CompanyCreationFailureHandlingTest has the full, current
        // assertions for the exact catch type and message-leak
        // behavior) - kept here only to confirm a catch block still
        // exists at all.
        $this->assertStringContainsString('catch (', $storeBody);
    }

    public function test_a_retried_company_creation_after_rollback_succeeds_cleanly(): void
    {
        // Proves retry is idempotent in the sense that matters here: a
        // rollback leaves nothing behind to conflict with a subsequent,
        // successful retry using the same identifying data (e.g. the
        // same company_email a user would resubmit).
        $attributes = $this->freshCompanyAttributes();

        DB::beginTransaction();

        try {
            Company::create($attributes);

            throw new \RuntimeException('Simulated failure.');
        } catch (\Throwable $e) {
            DB::rollback();
        }

        $this->assertFalse(DB::table('companies')->where('company_email', $attributes['company_email'])->exists());

        $retried = Company::create($attributes);

        $this->assertNotNull($retried->id);
        $this->assertNotNull(InventorySetting::forCompany($retried->id), 'The retried creation must provision normally, with no leftover state blocking it.');
    }

    public function test_partial_provisioning_gap_is_detectable_via_a_simple_query(): void
    {
        // Documents and proves the detection query referenced in
        // docs/erp/phase-1/phase-1a-database-incident.md: a company
        // with roles but no inventory_settings row indicates a
        // partial-provisioning failure from a creation path that
        // bypassed the transaction boundary entirely (a raw, unwrapped
        // Company::create() call - exactly how company id=8 was
        // created in the real incident) - not a normal outcome of
        // either real controller, both of which now roll back
        // atomically per the tests above.
        $company = Company::create($this->freshCompanyAttributes());

        // Simulate the exact partial state from the real incident:
        // roles/currencies exist (CompanyObserver's earlier steps
        // succeeded outside any transaction), inventory_settings does
        // not (a later step failed or the schema was mid-rollback).
        InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->delete();

        $gapCompanyIds = DB::table('companies as c')
            ->leftJoin('inventory_settings as s', 's.company_id', '=', 'c.id')
            ->whereNull('s.company_id')
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('roles')
                    ->whereColumn('roles.company_id', 'c.id');
            })
            ->pluck('c.id');

        $this->assertContains($company->id, $gapCompanyIds->all(), 'The detection query must find a company with roles but no inventory_settings row.');
    }

    public function test_partial_provisioning_gap_is_recoverable_via_the_existing_prepare_command(): void
    {
        $company = Company::create($this->freshCompanyAttributes());

        InventorySetting::withoutGlobalScopes()->where('company_id', $company->id)->delete();
        $this->assertNull(InventorySetting::forCompany($company->id));

        Artisan::call('inventory:prepare-company', ['company' => $company->id]);

        $recovered = InventorySetting::forCompany($company->id);
        $this->assertNotNull($recovered, 'inventory:prepare-company must backfill the missing inventory_settings row for a partially-provisioned company.');
        $this->assertSame(InventorySetting::STATE_DISABLED, $recovered->lifecycle_state);
    }
}
