<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\DocumentSequence;
use App\Models\Estimate;
use App\Models\InvoiceSetting;
use App\Models\User;
use App\Services\DocumentNumberService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Modules\RestAPI\Entities\UserAuth;
use Tests\TestCase;

/**
 * Phase A.1 (docs/erp/phase-a1/estimate-numbering-audit.md, final-report.md
 * "REST API scope decision"): proves the REST API estimate-creation path
 * (Modules\RestAPI\Http\Controllers\EstimateController::store()/storing())
 * - omitted estimate_number allocates automatically, an explicit one remains
 * manual, company identity is never client-influenceable, and duplicate/
 * concurrent submissions get controlled responses.
 *
 * Every request below goes through the real, unmodified, routed
 * ['auth:sanctum', 'api.auth'] middleware group - no withoutMiddleware(),
 * reflection, or guard mutation anywhere in this file. This was blocked
 * until docs/erp/phase-a1/known-issues.md's AuthMiddleware defect was
 * fixed (App\Models\User now declares Illuminate\Contracts\Auth\
 * Authenticatable - see that document's "Resolution" section); before the
 * fix, api.auth crashed with a TypeError on every real request. See
 * RestApiAuthenticationTest for the dedicated authentication-layer proof
 * (valid/inactive/unauthenticated tokens, tenant isolation, no state
 * leakage, the response contract, and that existing non-estimate REST API
 * auth still works) - this file focuses on the numbering behavior itself.
 *
 * Sanctum::actingAs() is called explicitly inside each test method, not in
 * setUp(): it makes auth()->hasUser() true immediately (matching a real
 * incoming request), and one test below creates a second, unrelated
 * company - CompanyObserver's own internal currency-seeding queries are
 * HasCompany-scoped, so doing that while already "authenticated" as the
 * first company would incorrectly filter those internal queries to it.
 * Calling actingAs() only once the authenticated context is actually
 * needed (after any such setup) avoids that with no bypass of anything.
 */
class EstimateApiNumberingTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private User $admin;
    private UserAuth $userAuth;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $this->admin->company_id;

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $this->userAuth = UserAuth::findOrFail($this->admin->user_auth_id);
    }

    private function payload(array $overrides = []): array
    {
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        return array_merge([
            'client_id' => $this->admin->id,
            'valid_till' => now()->addDays(30)->format('Y-m-d'),
            'currency_id' => $currencyId,
            'sub_total' => 100,
            'total' => 100,
        ], $overrides);
    }

    // --- omitted API number allocates automatically ---

    public function test_omitting_estimate_number_allocates_automatically(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);

        $response = $this->postJson(route('estimate.store.v1'), $this->payload());

        $response->assertStatus(200);
        $estimate = Estimate::findOrFail($response->json('data.id'));

        $this->assertNotNull($estimate->estimate_number, 'Omitting estimate_number must no longer produce a numberless estimate - the pre-existing, documented gap this phase closed.');
        $this->assertNotNull($estimate->original_estimate_number);
        $this->assertSame($this->companyId, $estimate->company_id);
    }

    public function test_two_omitted_number_requests_receive_distinct_automatic_numbers(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);

        $first = $this->postJson(route('estimate.store.v1'), $this->payload());
        $second = $this->postJson(route('estimate.store.v1'), $this->payload());

        $first->assertStatus(200);
        $second->assertStatus(200);

        $firstEstimate = Estimate::findOrFail($first->json('data.id'));
        $secondEstimate = Estimate::findOrFail($second->json('data.id'));

        $this->assertNotSame($firstEstimate->estimate_number, $secondEstimate->estimate_number);
    }

    // --- explicit API number remains manual ---

    public function test_explicit_estimate_number_remains_manual(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);
        $manualNumber = 'API-MANUAL-' . uniqid();

        $response = $this->postJson(route('estimate.store.v1'), $this->payload(['estimate_number' => $manualNumber]));

        $response->assertStatus(200);
        $estimate = Estimate::findOrFail($response->json('data.id'));

        $this->assertSame($manualNumber, $estimate->estimate_number, 'An explicitly supplied estimate_number must be preserved verbatim, exactly as the web manual-mode path does.');
        $this->assertSame($manualNumber, $estimate->original_estimate_number);
    }

    public function test_explicit_numeric_api_number_is_preserved_not_reformatted(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);

        $response = $this->postJson(route('estimate.store.v1'), $this->payload(['estimate_number' => '321']));

        $response->assertStatus(200);
        $estimate = Estimate::findOrFail($response->json('data.id'));

        $this->assertSame('321', $estimate->estimate_number, 'The API path has no "automatic mode" concept comparable to the web toggle - a supplied value, numeric or not, is always the manual/explicit case and is never reformatted with the company prefix.');
    }

    // --- tenant identity cannot be overridden ---

    public function test_a_submitted_company_id_can_never_override_the_authenticated_tenant(): void
    {
        // Created before actingAs() - see class docblock.
        $companyB = Company::create([
            'company_name' => 'Phase A.1 API Tenant Test Co ' . uniqid(),
            'company_email' => 'phase-a1-api-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        Sanctum::actingAs($this->userAuth, ['*']);

        $response = $this->postJson(route('estimate.store.v1'), $this->payload(['company_id' => $companyB->id]));

        $response->assertStatus(200);
        $estimate = Estimate::withoutGlobalScopes()->findOrFail($response->json('data.id'));

        $this->assertSame($this->admin->company_id, $estimate->company_id, 'The authenticated user\'s own company must always win - a submitted company_id must never be able to attribute a record to a different tenant.');
        $this->assertNotSame($companyB->id, $estimate->company_id);

        $companyB->delete();
    }

    // --- duplicate manual number -> controlled response ---

    public function test_duplicate_manual_api_number_returns_a_controlled_response(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);
        $manualNumber = 'API-DUP-' . uniqid();

        $first = $this->postJson(route('estimate.store.v1'), $this->payload(['estimate_number' => $manualNumber]));
        $first->assertStatus(200);

        $second = $this->postJson(route('estimate.store.v1'), $this->payload(['estimate_number' => $manualNumber]));

        // Froiden\RestAPI\Exceptions\ValidationException (thrown by
        // storing()'s pre-check) renders using the exception's own
        // getStatusCode() (422, "Unprocessable Entity" - the semantically
        // correct code for a validation-style failure) - confirmed by
        // reading the actual response body, never an uncaught 500.
        $second->assertStatus(422);
        $second->assertJsonPath('error.details.estimate_number.0', 'The estimate number has already been taken.');
        $this->assertSame(1, Estimate::withoutGlobalScopes()->where('company_id', $this->companyId)->where('estimate_number', $manualNumber)->count());
    }

    // --- rollback: an invalid request never leaves a partial allocation ---

    public function test_a_failed_submission_does_not_consume_a_sequence_number(): void
    {
        Sanctum::actingAs($this->userAuth, ['*']);

        $before = DocumentSequence::withoutGlobalScopes()->where([
            'company_id' => $this->companyId,
            'document_type' => DocumentNumberService::TYPE_ESTIMATE,
        ])->value('next_number');

        // Missing required fields (client_id, valid_till, etc.) -> validation
        // failure before storing() (and therefore allocation) ever runs.
        $response = $this->postJson(route('estimate.store.v1'), []);

        $response->assertStatus(422);

        $after = DocumentSequence::withoutGlobalScopes()->where([
            'company_id' => $this->companyId,
            'document_type' => DocumentNumberService::TYPE_ESTIMATE,
        ])->value('next_number');

        $this->assertSame($before, $after);
    }
}
