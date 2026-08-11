<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Http\Requests\Invoices\StoreInvoice;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
 * proves normal invoice creation (InvoiceController::store()) - which has
 * no natural source document to dedupe against, unlike order/estimate
 * conversion - is protected by an explicit, client-supplied idempotency
 * token (never a value derived from the invoice's own content): a
 * resubmission carrying the SAME token resolves to the original invoice
 * rather than creating a second one; a submission with a DIFFERENT token -
 * even with byte-identical content, even the same second - always creates
 * its own, independent invoice; the same token reused with materially
 * different content is rejected as a conflict.
 */
class InvoiceCreationIdempotencyTest extends TestCase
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

    private function controller(): InvoiceController
    {
        $controller = new InvoiceController();
        $controller->company = Company::findOrFail($this->companyId);

        return $controller;
    }

    private function request(array $overrides = [], ?string $idempotencyToken = null): StoreInvoice
    {
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $data = array_merge([
            // A fresh, unique placeholder each call - satisfies StoreInvoice's
            // own invoice_number uniqueness validation independently of
            // idempotency (which does not consider invoice_number part of
            // the fingerprint - the whole point is that a duplicate
            // submission of the SAME logical invoice can arrive with a
            // stale/different suggested number and still be recognized as
            // a duplicate).
            'invoice_number' => 'IDEMPOTENCY-TEST-' . uniqid(),
            'client_id' => $this->admin->id,
            'issue_date' => now()->format('d-m-Y'),
            'due_date' => now()->addDays(7)->format('d-m-Y'),
            'sub_total' => 100,
            'discount_value' => 0,
            'discount_type' => 'fixed',
            'total' => 100,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'item_name' => ['Test Item'],
            'item_summary' => [''],
            'cost_per_item' => [100],
            'quantity' => [1],
            'amount' => [100],
            'redirect_url' => '',
            // Mints its own fresh token by default (mirroring a real
            // reload of the create form) - a test proving "same token"
            // behavior must pass one explicitly.
            'idempotency_token' => $idempotencyToken ?? (string) \Illuminate\Support\Str::uuid(),
        ], $overrides);

        $request = StoreInvoice::create('/invoices', 'POST', $data);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        app()->instance('request', $request);
        $request->validateResolved();

        return $request;
    }

    public function test_a_sequential_duplicate_submission_resolves_to_the_existing_invoice(): void
    {
        $controller = $this->controller();
        $token = (string) \Illuminate\Support\Str::uuid();

        $first = $controller->store($this->request([], $token));
        $this->assertSame('success', $first['status']);

        // Same token - a real browser retry of the same submission.
        $second = $controller->store($this->request([], $token));
        $this->assertSame('success', $second['status']);
        $this->assertSame($first['invoiceID'], $second['invoiceID'], 'A duplicate submission (same token) must resolve to the same invoice, not create a second one.');

        $this->assertSame(
            1,
            Invoice::withoutGlobalScopes()->where('id', $first['invoiceID'])->count()
        );
    }

    public function test_a_materially_different_submission_with_a_different_token_creates_its_own_independent_invoice(): void
    {
        $controller = $this->controller();

        $first = $controller->store($this->request());
        $second = $controller->store($this->request(['total' => 250, 'sub_total' => 250, 'amount' => [250]]));

        $this->assertNotSame($first['invoiceID'], $second['invoiceID'], 'A genuinely different invoice (different total, different token) must not be treated as a duplicate.');
        $this->assertSame(2, Invoice::withoutGlobalScopes()->whereIn('id', [$first['invoiceID'], $second['invoiceID']])->count());
    }

    /**
     * The specific behavior this remediation exists to guarantee: two
     * intentionally separate, byte-identical submissions (e.g. two genuine
     * repeat-purchase invoices for the same client/amount/date) must both
     * succeed as long as each carries its own token - content similarity
     * alone must never merge them, no matter how close together in time.
     */
    public function test_two_intentionally_separate_identical_submissions_succeed_with_different_tokens(): void
    {
        $controller = $this->controller();
        $identicalOverrides = ['total' => 500, 'sub_total' => 500, 'amount' => [500]];

        $first = $controller->store($this->request($identicalOverrides, (string) \Illuminate\Support\Str::uuid()));
        $second = $controller->store($this->request($identicalOverrides, (string) \Illuminate\Support\Str::uuid()));

        $this->assertSame('success', $first['status']);
        $this->assertSame('success', $second['status']);
        $this->assertNotSame($first['invoiceID'], $second['invoiceID'], 'Two different tokens must always produce two independent invoices, even with identical content.');
        $this->assertSame(2, Invoice::withoutGlobalScopes()->whereIn('id', [$first['invoiceID'], $second['invoiceID']])->count());
    }

    public function test_the_same_token_with_a_materially_different_payload_is_rejected(): void
    {
        $controller = $this->controller();
        $token = (string) \Illuminate\Support\Str::uuid();

        $first = $controller->store($this->request(['total' => 100, 'sub_total' => 100, 'amount' => [100]], $token));
        $this->assertSame('success', $first['status']);

        $second = $controller->store($this->request(['total' => 999, 'sub_total' => 999, 'amount' => [999]], $token));
        $this->assertSame('fail', $second['status'], 'Reusing a token with materially different content must be rejected, not silently applied.');

        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('id', $first['invoiceID'])->count());
    }

    public function test_rollback_is_followed_by_a_safe_retry(): void
    {
        $controller = $this->controller();
        $token = (string) \Illuminate\Support\Str::uuid();

        // due_after is null on the seeded invoice_settings would normally
        // force a failure elsewhere - instead, force a failure by using an
        // invalid currency_id (violates the invoices.currency_id foreign
        // key), deliberately, to prove the create()-time failure rolls
        // back cleanly and a genuinely-retried submission (same token, a
        // real browser retry after fixing the transient error) afterward
        // succeeds.
        $failingRequest = $this->request(['currency_id' => 999999], $token);

        try {
            $controller->store($failingRequest);
            $this->fail('Expected the invalid currency_id to trigger a failure.');
        } catch (\Throwable $e) {
            // expected
        }

        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('idempotency_keys')->where('scope', 'invoice.store')->count(), 'A failed attempt must leave no idempotency row behind.');

        // A safe retry with the SAME token and valid data succeeds normally.
        $retry = $controller->store($this->request([], $token));
        $this->assertSame('success', $retry['status']);
    }
}
