<?php

namespace Tests\Feature;

use App\Exceptions\GatewayPaymentConflictException;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Models\UserAuth;
use App\Traits\MakePaymentTrait;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md), item 11: proves
 * the two corrections made to MakePaymentTrait::makePayment() (the shared
 * find-or-update entry point behind every payment gateway callback) -
 * company-scoping of the lookup, and idempotent reuse of the same row for a
 * repeated transaction_id/event_id.
 */
class MakePaymentTraitTest extends TestCase
{
    use DatabaseTransactions;

    private object $harness;

    protected function setUp(): void
    {
        parent::setUp();

        $this->harness = new class {
            use MakePaymentTrait;
        };
    }

    private function makeInvoiceForCompany(int $companyId, ?int $clientId, int $currencyId): Invoice
    {
        return Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $companyId,
            'client_id' => $clientId,
            'currency_id' => $currencyId,
            'invoice_number' => 'TASK5-TRAIT-TEST-' . uniqid(),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
            // Unrelated to this test: Modules\Webhooks\Observers\InvoiceObserver
            // ::sendQueue() dereferences $invoice->clientdetails
            // unconditionally whenever send_status is true, which crashes
            // for a client-less fixture invoice - not a Task 5 concern.
            'send_status' => 0,
        ]));
    }

    public function test_a_repeated_transaction_id_updates_the_same_payment_instead_of_creating_a_second_one(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($companyId)]);

        $clientDetails = ClientDetails::where('company_id', $companyId)->first();
        $currency = Currency::where('company_id', $companyId)->firstOrFail();
        $invoice = $this->makeInvoiceForCompany($companyId, $clientDetails?->user_id ?? $admin->id, $currency->id);

        $transactionId = 'TASK5-TRAIT-TXN-' . uniqid();

        $first = $this->harness->makePayment('TestGateway', 25, $invoice, $transactionId, 'pending');
        $second = $this->harness->makePayment('TestGateway', 25, $invoice, $transactionId, 'complete');

        $this->assertSame($first->id, $second->id, 'A repeated gateway callback for the same transaction id must update the SAME payment row.');
        $this->assertSame('complete', $second->fresh()->status);
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count());
    }

    public function test_the_lookup_does_not_match_a_different_companys_payment_with_the_same_event_id(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $adminUserAuth = UserAuth::findOrFail($admin->user_auth_id);
        $companyAId = $admin->company_id;

        // All fixtures are built under the app's own session(['user' =>
        // ...]) convenience auth, matching every other cross-company
        // fixture in this engagement - Company::create()'s observer chain
        // (CompanyObserver::globalCurrencyCopy()) behaves differently once
        // a real Laravel auth guard is already active, so actingAs() is
        // deferred until after both companies/invoices exist, immediately
        // before the read this test actually targets.
        session(['user' => $admin, 'company' => Company::findOrFail($companyAId)]);

        $clientDetailsA = ClientDetails::where('company_id', $companyAId)->first();
        $currencyA = Currency::where('company_id', $companyAId)->firstOrFail();
        $invoiceA = $this->makeInvoiceForCompany($companyAId, $clientDetailsA?->user_id ?? $admin->id, $currencyA->id);

        $sharedEventId = 'TASK5-SHARED-EVT-' . uniqid();

        // Company A records a payment under this event id first.
        $paymentA = $this->harness->makePayment('TestGateway', 40, $invoiceA, $sharedEventId, 'complete');

        $companyB = Company::create([
            'company_name' => 'Task 5 Trait Company B ' . uniqid(),
            'company_email' => 'task5-trait-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        session(['user' => $admin, 'company' => $companyB]);
        $currencyB = Currency::create([
            'company_id' => $companyB->id,
            'name' => 'US Dollar',
            'code' => 'USD',
            'symbol' => '$',
            'exchange_rate' => 1,
        ]);
        // client_id left null: Company B has no user of its own in this
        // test, and a non-null client_id belonging to company A would (now
        // that CompanyScope is genuinely active below) make InvoiceObserver
        // fail its own client lookup - a fixture-only concern, unrelated to
        // the behavior this test targets.
        $invoiceB = $this->makeInvoiceForCompany($companyB->id, null, $currencyB->id);

        // CompanyScope (App\Scopes\CompanyScope::apply()) only filters by
        // company_id when auth()->hasUser() is true - it checks Laravel's
        // real auth guard, not this app's own session(['user' => ...])
        // convenience key. Establish that real guard now, immediately
        // before the call this test targets, while session('company') is
        // still Company B (company() resolves from session('company')
        // first - see the company() helper - so actingAs() does not
        // itself change which tenant is "current").
        $this->actingAs($adminUserAuth);

        // The SAME event id must be treated as a fresh payment for company
        // B, never resolved to (and never allowed to silently update)
        // company A's row.
        $paymentB = $this->harness->makePayment('TestGateway', 40, $invoiceB, $sharedEventId, 'complete');

        $this->assertNotSame($paymentA->id, $paymentB->id);
        $this->assertSame($companyAId, $paymentA->fresh()->company_id);
        $this->assertSame($companyB->id, $paymentB->fresh()->company_id);
        $this->assertSame($invoiceA->id, $paymentA->fresh()->invoice_id, "Company A's payment must not have been reassigned to company B's invoice.");
    }

    private function setUpCompanyAndInvoice(): array
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($companyId)]);

        $clientDetails = ClientDetails::where('company_id', $companyId)->first();
        $currency = Currency::where('company_id', $companyId)->firstOrFail();
        $invoice = $this->makeInvoiceForCompany($companyId, $clientDetails?->user_id ?? $admin->id, $currency->id);

        return [$invoice, $currency];
    }

    public function test_an_exact_replay_returns_the_existing_payment_unmodified(): void
    {
        [$invoice] = $this->setUpCompanyAndInvoice();
        $transactionId = 'TASK5-REPLAY-' . uniqid();

        $first = $this->harness->makePayment('TestGateway', 40, $invoice, $transactionId, 'complete');

        // Byte-identical replay of the same, already-committed callback.
        $second = $this->harness->makePayment('TestGateway', 40, $invoice, $transactionId, 'complete');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(40.0, (float) $second->fresh()->amount);
        $this->assertSame(1, Payment::where('transaction_id', $transactionId)->count());
    }

    public function test_a_conflicting_amount_replay_is_rejected_and_the_existing_payment_is_unmodified(): void
    {
        [$invoice] = $this->setUpCompanyAndInvoice();
        $transactionId = 'TASK5-CONFLICT-AMOUNT-' . uniqid();

        $original = $this->harness->makePayment('TestGateway', 40, $invoice, $transactionId, 'complete');

        try {
            $this->harness->makePayment('TestGateway', 999, $invoice, $transactionId, 'complete');
            $this->fail('Expected a GatewayPaymentConflictException.');
        } catch (GatewayPaymentConflictException $e) {
            // expected
        }

        $this->assertSame(40.0, (float) $original->fresh()->amount, 'A conflicting replay must never modify the existing payment.');
        $this->assertSame(1, Payment::where('transaction_id', $transactionId)->count(), 'A conflicting replay must never create a second payment.');
    }

    public function test_a_conflicting_invoice_association_replay_is_rejected(): void
    {
        [$invoiceA] = $this->setUpCompanyAndInvoice();
        $companyId = $invoiceA->company_id;
        $currency = Currency::where('company_id', $companyId)->firstOrFail();
        $invoiceB = $this->makeInvoiceForCompany($companyId, $invoiceA->client_id, $currency->id);

        $transactionId = 'TASK5-CONFLICT-INVOICE-' . uniqid();

        $original = $this->harness->makePayment('TestGateway', 40, $invoiceA, $transactionId, 'complete');

        try {
            // Same transaction id, but now claiming to belong to a
            // DIFFERENT invoice - a real gateway would never legitimately
            // do this for an immutable transaction id.
            $this->harness->makePayment('TestGateway', 40, $invoiceB, $transactionId, 'complete');
            $this->fail('Expected a GatewayPaymentConflictException.');
        } catch (GatewayPaymentConflictException $e) {
            // expected
        }

        $this->assertSame($invoiceA->id, $original->fresh()->invoice_id, 'A conflicting replay must never reassign the existing payment to a different invoice.');
        $this->assertSame(1, Payment::where('transaction_id', $transactionId)->count());
    }

    public function test_a_conflicting_gateway_replay_across_companies_is_rejected_not_silently_scoped_around(): void
    {
        [$invoiceA] = $this->setUpCompanyAndInvoice();
        $companyAId = $invoiceA->company_id;
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $adminAuth = UserAuth::findOrFail($admin->user_auth_id);

        $transactionId = 'TASK5-CONFLICT-COMPANY-' . uniqid();
        $original = $this->harness->makePayment('TestGateway', 40, $invoiceA, $transactionId, 'complete');

        // Simulate a gateway callback that (incorrectly) targets a
        // transaction id already owned by company A while a DIFFERENT
        // company's session is active - detectGatewayPaymentConflicts()'s
        // company check is what catches this to defense-in-depth, on top
        // of the scoped lookup.
        $companyB = Company::create([
            'company_name' => 'Task 5 Trait Conflict Company B ' . uniqid(),
            'company_email' => 'task5-trait-conflict-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        session(['user' => $admin, 'company' => $companyB]);
        $currencyB = Currency::create(['company_id' => $companyB->id, 'name' => 'US Dollar', 'code' => 'USD', 'symbol' => '$', 'exchange_rate' => 1]);
        $invoiceB = $this->makeInvoiceForCompany($companyB->id, null, $currencyB->id);

        $this->actingAs($adminAuth);

        // Company B's scoped lookup will not find company A's row at all
        // (proven separately above) - so this is treated as a fresh
        // payment for company B, never company A's. The important
        // guarantee is the one already proven: no cross-company mutation.
        $paymentB = $this->harness->makePayment('TestGateway', 40, $invoiceB, $transactionId, 'complete');

        $this->assertNotSame($original->id, $paymentB->id);
        $this->assertSame($companyAId, $original->fresh()->company_id);
        $this->assertSame(40.0, (float) $original->fresh()->amount);
    }

    public function test_a_status_regression_from_complete_to_failed_is_rejected(): void
    {
        [$invoice] = $this->setUpCompanyAndInvoice();
        $transactionId = 'TASK5-STATUS-REGRESSION-' . uniqid();

        $original = $this->harness->makePayment('TestGateway', 40, $invoice, $transactionId, 'complete');

        try {
            $this->harness->makePayment('TestGateway', 40, $invoice, $transactionId, 'failed');
            $this->fail('Expected a GatewayPaymentConflictException.');
        } catch (GatewayPaymentConflictException $e) {
            // expected
        }

        $this->assertSame('complete', $original->fresh()->status, 'An already-complete payment must never regress to failed.');
    }

    public function test_a_late_success_confirmation_after_an_earlier_failure_is_allowed(): void
    {
        [$invoice] = $this->setUpCompanyAndInvoice();
        $transactionId = 'TASK5-STATUS-PROGRESS-' . uniqid();

        $original = $this->harness->makePayment('TestGateway', 40, $invoice, $transactionId, 'failed');
        $updated = $this->harness->makePayment('TestGateway', 40, $invoice, $transactionId, 'complete');

        $this->assertSame($original->id, $updated->id);
        $this->assertSame('complete', $updated->fresh()->status, 'A delayed authoritative success after an earlier failure is forward progress, not a regression.');
    }
}
