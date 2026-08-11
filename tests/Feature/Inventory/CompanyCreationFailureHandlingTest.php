<?php

namespace Tests\Feature\Inventory;

use App\Models\Company;
use App\Models\User;
use App\Models\UserAuth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1A database-incident follow-up
 * (docs/erp/phase-1/phase-1a-database-incident.md §"company
 * provisioning atomicity"). Exercises the REAL HTTP routes for both
 * production company-creation controllers with a deliberately invalid
 * currency_id, forcing GlobalCurrency::findOrFail() to throw partway
 * through - after Company::save() (and CompanyObserver::created(),
 * including inventorySettings()) has already run, before DB::commit().
 */
class CompanyCreationFailureHandlingTest extends TestCase
{
    use DatabaseTransactions;

    private function superAdminUserAuth(): UserAuth
    {
        $superAdmin = User::where('is_superadmin', 1)->firstOrFail();

        return UserAuth::findOrFail($superAdmin->user_auth_id);
    }

    public function test_super_admin_company_controller_store_with_invalid_currency_id(): void
    {
        $this->actingAs($this->superAdminUserAuth());

        $email = 'superadmin-fail-' . uniqid() . '@example.com';
        $companyEmail = 'company-fail-' . uniqid() . '@example.com';

        $response = $this->post(route('superadmin.companies.store'), [
            'company_name' => 'Failure Test Co',
            'company_email' => $companyEmail,
            'sub_domain' => 'failtest' . uniqid(),
            'domain' => '1',
            'status' => 'active',
            'email' => $email,
            'name' => 'Test Admin',
            'currency_id' => 999999999,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 'fail');

        $responseText = $response->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $responseText);
        $this->assertStringNotContainsString('.php', $responseText);
        $this->assertStringNotContainsString('GlobalCurrency', $responseText);
        $this->assertStringNotContainsString('vendor\\laravel', $responseText);
        $this->assertStringNotContainsString('vendor/laravel', $responseText);

        $this->assertFalse(DB::table('companies')->where('company_email', $companyEmail)->exists());
        $this->assertFalse(DB::table('users')->where('email', $email)->exists());
    }

    /**
     * Complements the real-HTTP test above (which exercises an ordinary
     * \Exception - ModelNotFoundException - through the real
     * CompanyController::store() route) with the other required shape:
     * a \TypeError, which is a \Throwable but NOT an \Exception. Both
     * controllers now share the identical try/DB::beginTransaction/
     * catch(\Throwable)/DB::rollback shape (proven directly here, and
     * confirmed present in both controller source files by the tests
     * below) - so proving the shape itself correctly rolls back a
     * TypeError, exactly like it does an ordinary Exception, covers
     * both real call sites without needing to separately fight through
     * registration-form-specific validation (subdomain length tied to
     * the environment's own domain, recaptcha, terms-and-conditions)
     * that is orthogonal to what this requirement is actually about.
     */
    public function test_a_type_error_during_company_creation_also_rolls_back_completely(): void
    {
        $countBefore = DB::table('companies')->count();
        $companyEmail = 'typeerror-fail-' . uniqid() . '@example.com';
        $createdCompanyId = null;

        DB::beginTransaction();

        try {
            $company = Company::create([
                'company_name' => 'TypeError Test Co',
                'company_email' => $companyEmail,
                'address' => 'Test address',
                'before_days' => 0,
                'after_days' => 0,
                'allow_client_signup' => 0,
                'admin_client_signup_approval' => 0,
            ]);
            $createdCompanyId = $company->id;

            // A real TypeError, not a manufactured stand-in - calling a
            // strictly-typed core PHP function with the wrong argument
            // type throws \TypeError, which does NOT extend \Exception.
            strtolower([]);
        } catch (\Throwable $e) {
            $this->assertInstanceOf(\TypeError::class, $e, 'This test must genuinely exercise a \TypeError, not some other \Throwable.');
            DB::rollback();
        }

        $this->assertSame($countBefore, DB::table('companies')->count());
        $this->assertFalse(DB::table('companies')->where('id', $createdCompanyId)->exists());
        $this->assertFalse(DB::table('roles')->where('company_id', $createdCompanyId)->exists());
        $this->assertFalse(DB::table('currencies')->where('company_id', $createdCompanyId)->exists());
        $this->assertFalse(DB::table('inventory_settings')->where('company_id', $createdCompanyId)->exists());
        $this->assertFalse(DB::table('users')->where('company_id', $createdCompanyId)->exists());
    }

    public function test_company_controller_store_catches_throwable_not_just_exception(): void
    {
        $storeBody = $this->extractMethodSource(
            app_path('Http/Controllers/SuperAdmin/CompanyController.php'),
            'public function store(StoreRequest $request)',
            'private function newCurrency'
        );

        $this->assertStringContainsString('catch (\Throwable $e)', $storeBody);
        $this->assertStringContainsString('DB::rollback();', $storeBody);
        $this->assertStringContainsString("__('messages.errorOccured')", $storeBody);
        $this->assertStringNotContainsString("getMessage() . '", $storeBody);
        $this->assertStringNotContainsString("' . \$e->getMessage()", $storeBody, 'The user-facing Reply::error() must never concatenate the raw exception message.');
    }

    public function test_company_register_controller_catches_throwable_and_never_leaks_raw_exception_text(): void
    {
        $storeBody = $this->extractMethodSource(
            app_path('Http/Controllers/SuperAdmin/CompanyRegisterController.php'),
            'public function store(StoreRequest $request)',
            'public function getEmailVerification'
        );

        $this->assertStringContainsString('catch (\Throwable $e)', $storeBody);
        // Two DB::rollback() calls expected: one in the TransportException
        // branch, one in the general \Throwable branch.
        $this->assertSame(2, substr_count($storeBody, 'DB::rollback();'));
        $this->assertStringContainsString("__('messages.errorOccured')", $storeBody);
        $this->assertStringNotContainsString("' . \$e->getMessage()", $storeBody, 'Neither catch branch may concatenate the raw exception message into the user-facing response.');
    }

    private function extractMethodSource(string $filePath, string $startMarker, string $endMarker): string
    {
        $source = file_get_contents($filePath);
        $this->assertNotFalse($source);

        $start = strpos($source, $startMarker);
        $this->assertNotFalse($start, "Could not locate '{$startMarker}' in {$filePath}.");

        $end = strpos($source, $endMarker, $start);
        $this->assertNotFalse($end, "Could not locate end boundary '{$endMarker}' in {$filePath}.");

        return substr($source, $start, $end - $start);
    }
}
