<?php

namespace Tests\Feature;

use App\Http\Controllers\PaymentController;
use App\Http\Requests\Payments\StorePayment;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md), item 11: manual
 * payment entry (PaymentController::store()) previously had no transaction
 * or idempotency protection at all - a double-click/double-submit could
 * record two payments for the same invoice.
 */
class PaymentIdempotencyTest extends TestCase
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
    }

    private function makeInvoice(float $total): Invoice
    {
        $clientDetails = ClientDetails::where('company_id', $this->companyId)->first();
        $currency = Currency::where('company_id', $this->companyId)->firstOrFail();

        return Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $this->companyId,
            'client_id' => $clientDetails?->user_id ?? $this->admin->id,
            'currency_id' => $currency->id,
            'invoice_number' => 'TASK5-PAY-TEST-' . uniqid(),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => $total,
            'total' => $total,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));
    }

    private function controller(): PaymentController
    {
        $controller = new PaymentController();
        $controller->company = Company::findOrFail($this->companyId);

        return $controller;
    }

    private function request(int $invoiceId, float $amount, ?string $idempotencyToken = null): StorePayment
    {
        $request = StorePayment::create('/payments', 'POST', [
            'invoice_id' => $invoiceId,
            'amount' => $amount,
            'paid_on' => now()->format('d-m-Y'),
            'gateway' => 'Manual',
            'exchange_rate' => 1,
            'redirect_url' => '',
            'idempotency_token' => $idempotencyToken ?? (string) \Illuminate\Support\Str::uuid(),
        ]);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        app()->instance('request', $request);
        $request->validateResolved();

        return $request;
    }

    public function test_a_sequential_duplicate_submission_resolves_to_the_existing_payment(): void
    {
        $invoice = $this->makeInvoice(200.00);
        $controller = $this->controller();
        $token = (string) \Illuminate\Support\Str::uuid();

        $first = $controller->store($this->request($invoice->id, 60, $token));
        $this->assertSame('success', $first['status']);
        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count());

        // Same token - a real browser retry of the same submission.
        $second = $controller->store($this->request($invoice->id, 60, $token));
        $this->assertSame('success', $second['status']);

        $this->assertSame(
            1,
            Payment::where('invoice_id', $invoice->id)->count(),
            'A duplicate submission must not record a second payment for the same invoice.'
        );
    }

    public function test_a_materially_different_payment_is_recorded_independently(): void
    {
        $invoice = $this->makeInvoice(200.00);
        $controller = $this->controller();

        // Two genuinely separate real payments against the same invoice
        // (e.g. two partial payments) - not a duplicate.
        $first = $controller->store($this->request($invoice->id, 60));
        $second = $controller->store($this->request($invoice->id, 70));

        $this->assertSame('success', $first['status']);
        $this->assertSame('success', $second['status']);
        $this->assertSame(2, Payment::where('invoice_id', $invoice->id)->count());
    }

    public function test_two_companies_can_record_a_matching_manual_payment_without_collision(): void
    {
        $invoiceA = $this->makeInvoice(100.00);
        $controllerA = $this->controller();
        $controllerA->store($this->request($invoiceA->id, 50));

        $companyB = Company::create([
            'company_name' => 'Task 5 Payment Company B ' . uniqid(),
            'company_email' => 'task5-payment-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
            'date_format' => 'd-m-Y',
        ]);

        session(['user' => $this->admin, 'company' => $companyB]);
        $currencyB = Currency::create([
            'company_id' => $companyB->id,
            'name' => 'US Dollar',
            'code' => 'USD',
            'symbol' => '$',
            'exchange_rate' => 1,
        ]);

        $invoiceB = Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $companyB->id,
            'client_id' => $this->admin->id,
            'currency_id' => $currencyB->id,
            'invoice_number' => 'TASK5-PAY-TEST-B-' . uniqid(),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));

        $controllerB = new PaymentController();
        $controllerB->company = $companyB;

        // Must NOT throw or collide - company B recording the SAME 50
        // amount, same day, is an independent tenant's payment, not a
        // duplicate of company A's.
        $second = $controllerB->store($this->request($invoiceB->id, 50));

        $this->assertSame('success', $second['status']);
        $this->assertSame(1, Payment::withoutGlobalScopes()->where('company_id', $this->companyId)->where('invoice_id', $invoiceA->id)->count());
        $this->assertSame(1, Payment::withoutGlobalScopes()->where('company_id', $companyB->id)->where('invoice_id', $invoiceB->id)->count());
    }
}
