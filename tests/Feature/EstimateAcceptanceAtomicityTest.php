<?php

namespace Tests\Feature;

use App\Exceptions\EstimateAlreadyAcceptedException;
use App\Http\Controllers\EstimateController;
use App\Http\Controllers\PublicUrlController;
use App\Http\Requests\EstimateAcceptRequest;
use App\Models\AcceptEstimate;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase A Task 4 item 7 (docs/erp/phase-a/posting-audit.md): proves
 * PublicUrlController::estimateAccept() and EstimateController::accept() -
 * both previously DB::beginTransaction()/DB::commit() with no rollback path
 * at all - now use closure-form DB::transaction(), roll back cleanly on
 * failure, and cannot create more than one AcceptEstimate/Invoice for the
 * same estimate even under a double-submit. Real multi-process concurrency
 * proof for the higher-risk public path is
 * tests/Feature/EstimateAcceptanceConcurrencyTest.php.
 */
class EstimateAcceptanceAtomicityTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $this->admin->company_id;
        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyId)]);

        if (!ClientDetails::where('user_id', $this->admin->id)->exists()) {
            ClientDetails::create(['user_id' => $this->admin->id]);
        }

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }
    }

    private function makeEstimate(): Estimate
    {
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $estimate = Estimate::create([
            'company_id' => $this->companyId,
            'client_id' => $this->admin->id,
            'estimate_number' => 'EST-TEST-' . uniqid(),
            'valid_till' => now()->addDays(30)->toDateString(),
            'sub_total' => 100,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 100,
            'currency_id' => $currencyId,
            'status' => 'sent',
        ]);

        EstimateItem::create([
            'estimate_id' => $estimate->id,
            'item_name' => 'Test Item',
            'type' => 'item',
            'quantity' => 1,
            'unit_price' => 100,
            'amount' => 100,
        ]);

        return $estimate->fresh(['items']);
    }

    private function acceptRequest(int $estimateId): EstimateAcceptRequest
    {
        $request = EstimateAcceptRequest::create('/estimates/accept/' . $estimateId, 'POST', [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane.doe@example.com',
            'signature_type' => 'signature',
            'signature' => 'data:image/png;base64,' . base64_encode('fake-image-bytes'),
        ]);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        app()->instance('request', $request);
        $request->validateResolved();

        return $request;
    }

    // --- PublicUrlController::estimateAccept() ---

    public function test_public_acceptance_creates_accept_row_and_invoice_atomically(): void
    {
        $estimate = $this->makeEstimate();

        $result = (new PublicUrlController())->estimateAccept($this->acceptRequest($estimate->id), $estimate->id);

        $this->assertSame('success', $result['status']);
        $this->assertSame(1, AcceptEstimate::where('estimate_id', $estimate->id)->count());
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('estimate_id', $estimate->id)->count());

        $estimate->refresh();
        $this->assertSame('accepted', $estimate->status);
    }

    public function test_public_double_submission_resolves_to_the_existing_result_and_creates_only_one_invoice(): void
    {
        // Phase A Task 5: a duplicate submission resolves to the existing
        // (success) result rather than erroring - see
        // PublicUrlController::estimateAccept()'s docblock.
        $estimate = $this->makeEstimate();
        $controller = new PublicUrlController();

        $first = $controller->estimateAccept($this->acceptRequest($estimate->id), $estimate->id);
        $this->assertSame('success', $first['status']);

        $second = $controller->estimateAccept($this->acceptRequest($estimate->id), $estimate->id);
        $this->assertSame('success', $second['status'], 'A duplicate submission must resolve to the existing success result, not an error.');

        $this->assertSame(1, AcceptEstimate::where('estimate_id', $estimate->id)->count());
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('estimate_id', $estimate->id)->count());
    }

    public function test_public_acceptance_transaction_rolls_back_cleanly_on_failure(): void
    {
        $estimate = $this->makeEstimate();

        // Deleting invoice_settings mid-flight forces a hard failure inside
        // the transaction ($company->invoiceSetting->due_after dereferences
        // a null relation while building the invoice) - proves the whole
        // thing rolls back, not just the part before the failure (the
        // original DB::beginTransaction()/DB::commit() had no rollback path
        // at all for this kind of mid-transaction error).
        $setting = InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->first();
        $settingAttributes = $setting->getAttributes();
        $setting->delete();

        try {
            (new PublicUrlController())->estimateAccept($this->acceptRequest($estimate->id), $estimate->id);
            $this->fail('Expected a failure building the invoice with no invoice_settings row.');
        } catch (\Throwable $e) {
            // expected - any throwable proves the closure aborted
        } finally {
            unset($settingAttributes['id']);
            InvoiceSetting::withoutGlobalScopes()->insert($settingAttributes);
        }

        $this->assertSame(0, AcceptEstimate::where('estimate_id', $estimate->id)->count(), 'A mid-transaction failure must not leave a committed AcceptEstimate row.');
        $this->assertSame(0, Invoice::withoutGlobalScopes()->where('estimate_id', $estimate->id)->count());

        $estimate->refresh();
        $this->assertNotSame('accepted', $estimate->status, 'The estimate status change must have rolled back too.');
    }

    // --- EstimateController::accept() ---

    private function estimateController(): EstimateController
    {
        $controller = new EstimateController();
        $controller->company = Company::findOrFail($this->companyId);

        return $controller;
    }

    public function test_authenticated_acceptance_creates_accept_row_and_invoice_atomically(): void
    {
        $estimate = $this->makeEstimate();

        $this->estimateController()->accept($this->acceptRequest($estimate->id), $estimate->id);

        $this->assertSame(1, AcceptEstimate::where('estimate_id', $estimate->id)->count());
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('estimate_id', $estimate->id)->count());
    }

    public function test_authenticated_double_submission_resolves_to_the_existing_result_and_creates_only_one_invoice(): void
    {
        // Phase A Task 5: a duplicate submission resolves to the existing
        // (success) result rather than erroring.
        $estimate = $this->makeEstimate();
        $controller = $this->estimateController();

        $controller->accept($this->acceptRequest($estimate->id), $estimate->id);
        $second = $controller->accept($this->acceptRequest($estimate->id), $estimate->id);

        $this->assertSame('success', $second['status'], 'A duplicate submission must resolve to the existing success result, not an error.');
        $this->assertSame(1, AcceptEstimate::where('estimate_id', $estimate->id)->count());
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('estimate_id', $estimate->id)->count());
    }

    public function test_accept_estimates_estimate_id_unique_constraint_rejects_a_direct_duplicate_insert(): void
    {
        $estimate = $this->makeEstimate();

        AcceptEstimate::create([
            'company_id' => $this->companyId,
            'estimate_id' => $estimate->id,
            'full_name' => 'First Signer',
            'email' => 'first@example.com',
            'signature' => 'sig-one.jpg',
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('accept_estimates')->insert([
            'company_id' => $this->companyId,
            'estimate_id' => $estimate->id,
            'full_name' => 'Second Signer',
            'email' => 'second@example.com',
            'signature' => 'sig-two.jpg',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_invoices_estimate_id_unique_constraint_rejects_a_direct_duplicate_insert(): void
    {
        $estimate = $this->makeEstimate();

        Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $this->companyId,
            'client_id' => $this->admin->id,
            'estimate_id' => $estimate->id,
            'invoice_number' => 'EST-INV-TEST-' . uniqid(),
            'original_invoice_number' => (string) random_int(100000, 999999),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('invoices')->insert([
            'company_id' => $this->companyId,
            'client_id' => $this->admin->id,
            'estimate_id' => $estimate->id,
            'invoice_number' => 'EST-INV-TEST-DUP-' . uniqid(),
            'original_invoice_number' => (string) random_int(100000, 999999),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
