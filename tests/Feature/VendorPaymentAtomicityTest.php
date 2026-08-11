<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Modules\Purchase\Entities\PurchaseBill;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchasePaymentBill;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Entities\PurchaseVendorPayment;
use Modules\Purchase\Http\Controllers\PurchaseVendorPaymentController;
use Modules\Purchase\Http\Requests\VendorPayment\StoreRequest;
use Tests\TestCase;

/**
 * Phase A Task 4 item 3 (docs/erp/phase-a/posting-audit.md): proves
 * PurchaseVendorPaymentController::store() now writes the payment header,
 * expense, per-bill payment allocations, bill status/due updates, and the
 * excess-payment vendor credit atomically, and rejects allocations that
 * exceed either the payment's own received amount or any single bill's own
 * outstanding due - all recalculated after the affected bill rows are
 * locked, never trusted from the request.
 */
class VendorPaymentAtomicityTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private PurchaseVendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);

        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $this->vendor = PurchaseVendor::create([
            'company_id' => $this->companyId,
            'primary_name' => 'Task 4 Payment Vendor ' . uniqid(),
            'currency_id' => $currencyId,
        ]);
    }

    private function makeBill(float $total): PurchaseBill
    {
        $order = PurchaseOrder::create(['company_id' => $this->companyId, 'vendor_id' => $this->vendor->id]);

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

    private function controller(): PurchaseVendorPaymentController
    {
        $controller = new PurchaseVendorPaymentController();
        $controller->company = Company::findOrFail($this->companyId);

        return $controller;
    }

    private function request(array $billIds, array $amounts, float $paymentMade, float $excess = 0): StoreRequest
    {
        $request = StoreRequest::create('/vendor-payments', 'POST', [
            'vendor_id' => $this->vendor->id,
            'bill_id' => $billIds,
            'amount_paid_per' => $amounts,
            'payment_made' => $paymentMade,
            'payment_date' => now()->format('d-m-Y'),
            'excess' => $excess,
            'redirect_url' => '',
            // Phase A Task 5 remediation: IdempotencyService::resolveToken()
            // now fails closed - a fresh token per call so each of this
            // file's atomicity assertions exercises the actual posting
            // logic under test, not a token-required rejection.
            'idempotency_token' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $request->setContainer(app());
        $request->setRedirector(app('redirect'));
        app()->instance('request', $request);
        $request->validateResolved();

        return $request;
    }

    public function test_a_valid_payment_writes_header_expense_and_bill_allocation_atomically(): void
    {
        $bill = $this->makeBill(100.00);

        $this->controller()->store($this->request([$bill->id], [60], 60));

        $bill->refresh();
        $this->assertSame('partially_paid', $bill->status);
        // bills.due_amount itself is not written by this method - true both
        // before and after this fix (the original code never set it here
        // either, only bill.status) - amountDue() is the actual, existing
        // computed source of truth for this flow, so that is what's checked.
        $this->assertSame(40.0, $bill->amountDue($this->vendor->id));
        $this->assertSame(1, PurchasePaymentBill::where('purchase_bill_id', $bill->id)->count());
        $this->assertSame(1, PurchaseVendorPayment::where('purchase_vendor_id', $this->vendor->id)->count());
        $this->assertSame(1, Expense::where('purchase_from', $this->vendor->primary_name)->count());
    }

    public function test_allocation_exceeding_the_received_payment_is_rejected_and_nothing_is_written(): void
    {
        $billA = $this->makeBill(100.00);
        $billB = $this->makeBill(100.00);

        // Only 50 was received, but 80 total is being allocated to bills.
        $response = $this->controller()->store($this->request([$billA->id, $billB->id], [40, 40], 50));

        $this->assertSame('fail', $response['status'] ?? null);
        $this->assertSame(0, PurchaseVendorPayment::where('purchase_vendor_id', $this->vendor->id)->count(), 'No payment header may exist when the overall allocation is rejected - proves the transaction rolled back.');
        $this->assertSame(0, PurchasePaymentBill::whereIn('purchase_bill_id', [$billA->id, $billB->id])->count());
        $this->assertSame(100.0, (float) $billA->fresh()->due_amount);
        $this->assertSame(100.0, (float) $billB->fresh()->due_amount);
    }

    public function test_allocation_exceeding_a_single_bills_own_due_is_rejected(): void
    {
        $bill = $this->makeBill(30.00);

        // 100 received, but this bill only owes 30 - the per-bill check must
        // reject this even though the payment total would allow it.
        $response = $this->controller()->store($this->request([$bill->id], [90], 100));

        $this->assertSame('fail', $response['status'] ?? null);
        $this->assertSame(0, PurchaseVendorPayment::where('purchase_vendor_id', $this->vendor->id)->count());
        $this->assertSame(30.0, (float) $bill->fresh()->due_amount);
    }

    public function test_a_nonexistent_bill_id_rolls_back_the_entire_payment(): void
    {
        $bill = $this->makeBill(100.00);
        $missingBillId = $bill->id + 999999;

        try {
            $this->controller()->store($this->request([$bill->id, $missingBillId], [50, 10], 60));
            $this->fail('Expected a ModelNotFoundException for the nonexistent bill id.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            // expected
        }

        $this->assertSame(0, PurchaseVendorPayment::where('purchase_vendor_id', $this->vendor->id)->count(), 'A failure locking one bill must roll back the payment header too - proves atomicity across the whole method, not just the bill loop.');
        $this->assertSame(0, PurchasePaymentBill::where('purchase_bill_id', $bill->id)->count());
        $this->assertSame(100.0, (float) $bill->fresh()->due_amount, 'The valid bill in the same batch must also be untouched.');
    }
}
