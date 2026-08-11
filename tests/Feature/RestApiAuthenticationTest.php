<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Estimate;
use App\Models\InvoiceSetting;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Modules\RestAPI\Entities\UserAuth;
use Tests\TestCase;

/**
 * Phase A.1 correction (docs/erp/phase-a1/known-issues.md, now resolved):
 * proves Modules\RestAPI\Http\Middleware\AuthMiddleware works correctly
 * through the REAL, unmodified middleware stack now that App\Models\User
 * declares Illuminate\Contracts\Auth\Authenticatable - no
 * withoutMiddleware(), reflection, or direct guard mutation anywhere in
 * this file. Every request below goes through the actual routed
 * ['auth:sanctum', 'api.auth'] middleware group exactly as a real client
 * would hit it; Sanctum::actingAs() only seeds the incoming token's
 * identity (Laravel's own documented mechanism for simulating a Sanctum-
 * authenticated request - not a bypass of anything downstream), the same
 * way $this->actingAs() seeds a session-authenticated request without
 * skipping session middleware.
 */
class RestApiAuthenticationTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private UserAuth $userAuth;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();

        // Deliberately NOT session(['user' => ..., 'company' => ...]) here,
        // unlike this phase's other test files: those test web/session-
        // authenticated controllers, where seeding that session is correct.
        // This file goes through the real, routed REST API + its real
        // token-based middleware stack, where a genuine client sends no
        // session at all - app\Helper\start.php's user()/company() fall
        // through to auth()->id(), now correctly populated per-request by
        // the fixed AuthMiddleware. Seeding a fixed session here would
        // pin user()/company() to this one admin for the whole test,
        // silently corrupting any test that authenticates as a second,
        // different tenant mid-test (found empirically: it made
        // CreateRequest::authorize()'s $user->modules - which itself
        // resolves via the global user() helper, not the resolved $user
        // instance - evaluate against the wrong company).
        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->admin->company_id)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $this->userAuth = UserAuth::findOrFail($this->admin->user_auth_id);
    }

    /**
     * Mirrors database/seeders/UsersTableSeeder.php's own production
     * pattern for provisioning a company admin (User + UserAuth + admin
     * role attach), used only for the tenant-isolation/no-leak tests
     * below that genuinely need a second, independent tenant. Company::
     * create() itself auto-provisions the admin/employee/client roles,
     * an InvoiceSetting row, and currencies via CompanyObserver::created()
     * - no manual setup needed for those.
     */
    private function createCompanyWithAdmin(string $label): array
    {
        $company = Company::create([
            'company_name' => 'RestApiAuthenticationTest ' . $label . ' ' . uniqid(),
            'company_email' => 'rest-api-auth-' . strtolower($label) . '-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        $adminRole = Role::withoutGlobalScopes()->where('name', 'admin')->where('company_id', $company->id)->firstOrFail();

        $admin = new User();
        $admin->name = 'Admin ' . $label;
        $admin->company_id = $company->id;
        $admin->email = 'admin-' . strtolower($label) . '-' . uniqid() . '@example.com';
        $admin->gender = 'male';
        $admin->save();

        $userAuth = UserAuth::create(['email' => $admin->email, 'password' => bcrypt('123456')]);
        $admin->user_auth_id = $userAuth->id;
        $admin->saveQuietly();
        $admin->roles()->attach($adminRole->id);

        $apiUser = \Modules\RestAPI\Entities\User::where('user_auth_id', $userAuth->id)->where('status', 'active')->firstOrFail();

        return compact('company', 'admin', 'userAuth', 'apiUser');
    }

    /**
     * app\Helper\start.php's company() helper caches its resolution into
     * session('company') as a side effect the first time it runs for a
     * request. Laravel's array-driver test session persists across
     * postJson()/getJson() calls within one test method, so - found
     * empirically - a second request authenticated as a genuinely
     * different tenant would otherwise see the FIRST request's cached
     * company via that stale session entry. A real second HTTP request
     * from an independent, stateless REST client would never share that
     * session at all, so clearing it between identities here reproduces
     * that real-world independence rather than working around anything
     * broken in the fix itself.
     */
    private function switchIdentity(UserAuth $userAuth): void
    {
        session()->flush();
        Sanctum::actingAs($userAuth, ['*']);
    }

    private function payloadFor(User $client, int $companyId, array $overrides = []): array
    {
        $currencyId = Currency::where('company_id', $companyId)->value('id') ?? Currency::first()->id;

        return array_merge([
            'client_id' => $client->id,
            'valid_till' => now()->addDays(30)->format('Y-m-d'),
            'currency_id' => $currencyId,
            'sub_total' => 100,
            'total' => 100,
        ], $overrides);
    }

    // --- 1. a valid active UserAuth token reaches the estimate endpoint ---

    public function test_a_valid_active_user_auth_token_reaches_the_estimate_endpoint(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);

        $response = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id));

        $response->assertStatus(200);
    }

    // --- 2. middleware translates the token to the correct company user ---

    public function test_middleware_translates_the_token_to_the_correct_company_user(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);

        $response = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id));

        $response->assertStatus(200);
        $estimate = Estimate::findOrFail($response->json('data.id'));

        $this->assertSame($this->admin->company_id, $estimate->company_id, 'AuthMiddleware must translate the Sanctum-authenticated UserAuth to the Modules\\RestAPI\\Entities\\User whose company_id matches the token owner - proving the translation, not just that some request succeeded.');
    }

    // --- 3/4. numbering behavior through the real stack ---

    public function test_omitting_estimate_number_allocates_automatically_through_the_real_stack(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);

        $response = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id));

        $response->assertStatus(200);
        $estimate = Estimate::findOrFail($response->json('data.id'));

        $this->assertNotNull($estimate->estimate_number);
        $this->assertNotNull($estimate->original_estimate_number);
    }

    public function test_explicit_estimate_number_remains_manual_through_the_real_stack(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);
        $manualNumber = 'REALSTACK-' . uniqid();

        $response = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id, ['estimate_number' => $manualNumber]));

        $response->assertStatus(200);
        $estimate = Estimate::findOrFail($response->json('data.id'));

        $this->assertSame($manualNumber, $estimate->estimate_number);
    }

    // --- 5. submitted company_id cannot override the authenticated company ---

    public function test_a_submitted_company_id_cannot_override_the_authenticated_company_through_the_real_stack(): void
    {
        ['company' => $companyB] = $this->createCompanyWithAdmin('CidOverride');

        Sanctum::actingAs($this->userAuth, ['*']);

        $response = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id, ['company_id' => $companyB->id]));

        $response->assertStatus(200);
        $estimate = Estimate::withoutGlobalScopes()->findOrFail($response->json('data.id'));

        $this->assertSame($this->admin->company_id, $estimate->company_id);
        $this->assertNotSame($companyB->id, $estimate->company_id);
    }

    // --- 6. inactive users are rejected ---

    public function test_inactive_users_are_rejected(): void
    {
        $apiUser = \Modules\RestAPI\Entities\User::where('user_auth_id', $this->userAuth->id)->firstOrFail();
        $originalStatus = $apiUser->status;
        $apiUser->status = 'inactive';
        $apiUser->saveQuietly();

        try {
            Sanctum::actingAs($this->userAuth, ['*']);

            $response = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id));

            // AuthMiddleware::handle(): $user->status == 'inactive' throws
            // UnauthorizedException('User account disabled', ..., 403, ...)
            // - a controlled rejection, never a raw 500.
            $response->assertStatus(403);
        } finally {
            $apiUser->status = $originalStatus;
            $apiUser->saveQuietly();
        }
    }

    // --- 7. unauthenticated requests are rejected ---

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $before = Estimate::withoutGlobalScopes()->where('company_id', $this->admin->company_id)->count();

        // No Sanctum::actingAs() - no token at all.
        $response = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id));

        $response->assertStatus(401);
        $this->assertSame($before, Estimate::withoutGlobalScopes()->where('company_id', $this->admin->company_id)->count(), 'An unauthenticated request must never create an estimate.');
    }

    // --- 8. one tenant cannot create or inspect an estimate under another tenant ---

    public function test_one_tenant_cannot_create_or_inspect_an_estimate_under_another_tenant(): void
    {
        ['admin' => $adminB, 'userAuth' => $userAuthB] = $this->createCompanyWithAdmin('TenantIsolation');

        // Company A creates an estimate.
        Sanctum::actingAs($this->userAuth, ['*']);
        $createA = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id));
        $createA->assertStatus(200);
        $estimateAId = $createA->json('data.id');

        // Company B's authenticated user cannot see company A's estimate.
        $this->switchIdentity($userAuthB);
        $showAttempt = $this->getJson(route('estimate.show.v1', ['estimate' => $estimateAId]));
        // ShowRequest::authorize() looks the estimate up via the
        // company-scoped Modules\RestAPI\Entities\Estimate::find() first -
        // for a different tenant this returns null, which authorize()
        // treats as a plain unauthorized (400, "This action is
        // unauthorized"), same family as an explicit 403/404 - never a
        // leak of another tenant's data.
        $this->assertContains($showAttempt->getStatusCode(), [400, 403, 404], 'Company B must never be able to read company A\'s estimate by id.');

        $indexAttempt = $this->getJson(route('estimate.index.v1'));
        $indexAttempt->assertStatus(200);
        $indexIds = collect($indexAttempt->json('data'))->pluck('id')->all();
        $this->assertNotContains($estimateAId, $indexIds, 'Company B\'s estimate listing must never include company A\'s estimate.');

        // Company B can create its own estimate, attributed to company B.
        $createB = $this->postJson(route('estimate.store.v1'), $this->payloadFor($adminB, $adminB->company_id));
        $createB->assertStatus(200);
        $estimateB = Estimate::withoutGlobalScopes()->findOrFail($createB->json('data.id'));
        $this->assertSame($adminB->company_id, $estimateB->company_id);
    }

    // --- 9. the API response contract remains unchanged ---

    public function test_the_api_response_contract_remains_unchanged(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);

        $response = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id));

        $response->assertStatus(200);
        $response->assertJsonStructure(['message', 'data' => ['id'], 'meta']);
        $this->assertSame('Resource created successfully', $response->json('message'));
    }

    // --- 10. no authentication state leaks between requests ---

    public function test_no_authentication_state_leaks_between_requests(): void
    {
        ['admin' => $adminB, 'userAuth' => $userAuthB] = $this->createCompanyWithAdmin('NoLeak');

        Sanctum::actingAs($this->userAuth, ['*']);
        $responseA = $this->postJson(route('estimate.store.v1'), $this->payloadFor($this->admin, $this->admin->company_id));
        $responseA->assertStatus(200);
        $estimateA = Estimate::withoutGlobalScopes()->findOrFail($responseA->json('data.id'));
        $this->assertSame($this->admin->company_id, $estimateA->company_id);

        $this->switchIdentity($userAuthB);
        $responseB = $this->postJson(route('estimate.store.v1'), $this->payloadFor($adminB, $adminB->company_id));
        $responseB->assertStatus(200);
        $estimateB = Estimate::withoutGlobalScopes()->findOrFail($responseB->json('data.id'));
        $this->assertSame($adminB->company_id, $estimateB->company_id, 'The second request, authenticated as a different tenant, must resolve its own company - not a stale value carried over from the first request.');

        // Re-fetching estimateA's own record must still show company A -
        // proves the first request's result was never retroactively
        // altered by the second request's auth context either.
        $estimateA->refresh();
        $this->assertSame($this->admin->company_id, $estimateA->company_id);
    }

    // --- 11. existing non-estimate REST API authentication still works ---

    public function test_existing_non_estimate_rest_api_authentication_still_works(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);

        $response = $this->getJson(route('api.auth.me.v1'));

        $response->assertStatus(200);
        $this->assertSame($this->admin->id, $response->json('data.data.id'));
    }
}
