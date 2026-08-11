<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Modules\Purchase\Entities\PurchaseBill;
use Modules\Purchase\Entities\PurchasePaymentBill;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Entities\PurchaseVendorCredit;
use Modules\Purchase\Http\Controllers\VendorCreditController;
use Tests\TestCase;

/**
 * Phase A Task 4 item 1 (docs/erp/phase-a/posting-audit.md): proves
 * VendorCreditController::applyBillCredit() is now atomic, rejects
 * over-application server-side (never trusting the client-submitted
 * remaining/value amounts), and cannot silently double-apply the same
 * credit on a naive resubmission. Real multi-process concurrency proof is in
 * VendorCreditApplicationConcurrencyTest.php.
 */
class VendorCreditApplicationTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private PurchaseVendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        // This app resolves the current user/company via session('user')/
        // session('company') (App\Helper\start.php's user()/company()
        // helpers), not Laravel's Auth guard - App\Models\User does not
        // implement Authenticatable, so Auth::login() cannot be used here.
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);

        // Modules\Purchase\Notifications\VendorCreditPaymentMade::toMail()
        // looks up Currency::where('id', $vendor->currency_id)->where(
        // 'company_id', company()->id) - the vendor's currency must be a
        // real, company-scoped row for that notification (which now
        // correctly fires via DB::afterCommit()) to render.
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $this->vendor = PurchaseVendor::create([
            'company_id' => $this->companyId,
            'primary_name' => 'Task 4 Test Vendor ' . uniqid(),
            'currency_id' => $currencyId,
        ]);
    }

    private function makeCredit(float $total): PurchaseVendorCredit
    {
        return PurchaseVendorCredit::create([
            'company_id' => $this->companyId,
            'vendor_id' => $this->vendor->id,
            'currency_id' => Currency::first()->id,
            'sub_total' => $total,
            'total' => $total,
            'status' => 'open',
        ]);
    }

    private function makeBill(float $total): PurchaseBill
    {
        // A bill with no purchase_order_id at all currently crashes
        // Modules\Purchase\Observers\PurchaseBillObserver::created() (it
        // unconditionally dereferences PurchaseOrder::find($bill->
        // purchase_order_id)->purchase_order_number with no null check) -
        // a genuine, pre-existing bug, out of scope for Task 4 item 1 (not
        // one of the audited items). Linking a minimal order here is a test
        // workaround for that unrelated bug, not part of what this fix
        // changes.
        $order = \Modules\Purchase\Entities\PurchaseOrder::create([
            'company_id' => $this->companyId,
            'vendor_id' => $this->vendor->id,
        ]);

        return PurchaseBill::create([
            'company_id' => $this->companyId,
            'purchase_bill_number' => random_int(100000, 999999),
            'purchase_vendor_id' => $this->vendor->id,
            'purchase_order_id' => $order->id,
            'total' => $total,
            'status' => 'open',
            'due_amount' => $total,
        ]);
    }

    public function test_applying_credit_within_available_balance_updates_bill_and_credit_atomically(): void
    {
        $credit = $this->makeCredit(100.00);
        $bill = $this->makeBill(60.00);

        $request = new Request(['invoices' => [['invoiceId' => (string) $bill->id, 'value' => '60']], 'idempotency_token' => (string) \Illuminate\Support\Str::uuid()]);

        $response = app(VendorCreditController::class)->applyBillCredit($request, $credit->id);

        $bill->refresh();
        $credit->refresh();

        $this->assertSame('paid', $bill->status);
        $this->assertSame(0.0, (float) $bill->due_amount);
        $this->assertSame(40.0, $credit->creditAmountRemaining());
        $this->assertSame('open', $credit->status, 'Credit note must stay open - it still has 40 remaining.');
        $this->assertDatabaseHas('purchase_payment_bills', [
            'purchase_bill_id' => $bill->id,
            'purchase_vendor_credits_id' => $credit->id,
            'total_paid' => 60,
        ]);
    }

    public function test_applying_the_full_remaining_credit_closes_the_credit_note(): void
    {
        $credit = $this->makeCredit(50.00);
        $bill = $this->makeBill(50.00);

        $request = new Request(['invoices' => [['invoiceId' => (string) $bill->id, 'value' => '50']], 'idempotency_token' => (string) \Illuminate\Support\Str::uuid()]);
        app(VendorCreditController::class)->applyBillCredit($request, $credit->id);

        $credit->refresh();
        $this->assertSame('closed', $credit->status);
    }

    public function test_over_application_against_credit_total_is_rejected_and_nothing_is_written(): void
    {
        $credit = $this->makeCredit(50.00);
        $billA = $this->makeBill(40.00);
        $billB = $this->makeBill(40.00);

        // Requests 80 total against a credit note that only has 50.
        $request = new Request(['invoices' => [
            ['invoiceId' => (string) $billA->id, 'value' => '40'],
            ['invoiceId' => (string) $billB->id, 'value' => '40'],
        ], 'idempotency_token' => (string) \Illuminate\Support\Str::uuid()]);

        $response = app(VendorCreditController::class)->applyBillCredit($request, $credit->id);

        $this->assertSame(50.0, $credit->fresh()->creditAmountRemaining(), 'Rejected application must leave the credit balance untouched.');
        $this->assertSame(40.0, (float) $billA->fresh()->due_amount, 'Rejected application must leave bill A untouched.');
        $this->assertSame(40.0, (float) $billB->fresh()->due_amount, 'Rejected application must leave bill B untouched.');
        $this->assertSame(0, PurchasePaymentBill::where('purchase_vendor_credits_id', $credit->id)->count(), 'No payment-bill row may be created when the overall application is rejected - proves the transaction rolled back, not just that the last write failed.');
    }

    public function test_over_application_against_a_single_bills_own_due_amount_is_rejected(): void
    {
        $credit = $this->makeCredit(100.00);
        $bill = $this->makeBill(30.00);

        // Credit note has 100 available, but this bill only owes 30 - the
        // per-bill check must reject this even though the credit-note-level
        // total would technically allow it.
        $request = new Request(['invoices' => [['invoiceId' => (string) $bill->id, 'value' => '90']], 'idempotency_token' => (string) \Illuminate\Support\Str::uuid()]);

        app(VendorCreditController::class)->applyBillCredit($request, $credit->id);

        $this->assertSame(100.0, $credit->fresh()->creditAmountRemaining());
        $this->assertSame(30.0, (float) $bill->fresh()->due_amount);
    }

    public function test_resubmitting_the_same_application_after_it_already_consumed_the_credit_is_rejected(): void
    {
        $credit = $this->makeCredit(50.00);
        $bill = $this->makeBill(100.00);

        // Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
        // the SAME explicit idempotency_token on both requests is what
        // makes this a "resubmission" - a real browser retry carries the
        // token minted when the apply-credit form was rendered, unchanged.
        $token = (string) \Illuminate\Support\Str::uuid();
        $request = new Request(['invoices' => [['invoiceId' => (string) $bill->id, 'value' => '50']], 'idempotency_token' => $token]);
        $controller = app(VendorCreditController::class);

        // First submission - succeeds, consumes the entire credit.
        $controller->applyBillCredit($request, $credit->id);
        $this->assertSame(0.0, $credit->fresh()->creditAmountRemaining());
        $this->assertSame(50.0, (float) $bill->fresh()->due_amount);

        // Naive resubmission of the identical request, same token (e.g. a
        // double-click or browser retry) - must not apply a second time.
        // IdempotencyService recognizes this as the SAME request (same
        // token, same fingerprint) and resolves it to the original cached
        // success response without re-running the posting logic at all - a
        // stricter, earlier-firing guarantee than the over-application
        // check this test originally exercised, but the same observable
        // outcome: no second application, ever.
        $second = $controller->applyBillCredit($request, $credit->id);
        $this->assertSame('success', $second['status'], 'A resubmission of the identical application (same token) must resolve to the original success, not an error.');

        $this->assertSame(0.0, $credit->fresh()->creditAmountRemaining(), 'A resubmitted application must not push the remaining credit negative.');
        $this->assertSame(50.0, (float) $bill->fresh()->due_amount, 'The bill must not receive a second application of credit it was never owed.');
        $this->assertSame(1, PurchasePaymentBill::where('purchase_vendor_credits_id', $credit->id)->count(), 'Exactly one payment-bill row must exist - the resubmission must not create a second.');
    }
}
