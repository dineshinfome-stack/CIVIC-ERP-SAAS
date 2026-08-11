<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Purchase\Entities\PurchaseBill;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Entities\PurchaseVendorPayment;
use Modules\Purchase\Http\Controllers\PurchaseVendorPaymentController;
use Modules\Purchase\Http\Requests\VendorPayment\StoreRequest;
use Tests\TestCase;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md): dedicated
 * idempotency-boundary tests for PurchaseVendorPaymentController::store(),
 * on top of Task 4's own atomicity tests (VendorPaymentAtomicityTest.php).
 */
class VendorPaymentIdempotencyTest extends TestCase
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
            'primary_name' => 'Task 5 Payment Vendor ' . uniqid(),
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

    private function request(array $billIds, array $amounts, float $paymentMade, ?string $idempotencyToken = null): StoreRequest
    {
        $request = StoreRequest::create('/vendor-payments', 'POST', [
            'vendor_id' => $this->vendor->id,
            'bill_id' => $billIds,
            'amount_paid_per' => $amounts,
            'payment_made' => $paymentMade,
            'payment_date' => now()->format('d-m-Y'),
            'excess' => 0,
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
        $bill = $this->makeBill(100.00);
        $controller = $this->controller();
        $token = (string) \Illuminate\Support\Str::uuid();

        $first = $controller->store($this->request([$bill->id], [60], 60, $token));
        $this->assertSame('success', $first['status']);
        $this->assertSame(1, PurchaseVendorPayment::where('purchase_vendor_id', $this->vendor->id)->count());

        // Same token - a real browser retry of the same submission.
        $second = $controller->store($this->request([$bill->id], [60], 60, $token));
        $this->assertSame('success', $second['status']);

        $this->assertSame(
            1,
            PurchaseVendorPayment::where('purchase_vendor_id', $this->vendor->id)->count(),
            'A duplicate submission must not record a second payment.'
        );
        $this->assertSame(40.0, $bill->fresh()->amountDue($this->vendor->id), 'The bill must reflect exactly one 60 payment, not two.');
    }

    public function test_a_materially_different_payment_is_recorded_independently(): void
    {
        $bill = $this->makeBill(200.00);
        $controller = $this->controller();

        // Two genuinely separate real payments to the same vendor/bill on
        // the same day - not a duplicate.
        $first = $controller->store($this->request([$bill->id], [60], 60));
        $second = $controller->store($this->request([$bill->id], [70], 70));

        $this->assertSame('success', $first['status']);
        $this->assertSame('success', $second['status']);
        $this->assertSame(2, PurchaseVendorPayment::where('purchase_vendor_id', $this->vendor->id)->count());
        $this->assertSame(70.0, $bill->fresh()->amountDue($this->vendor->id), 'Both payments (60 + 70 = 130) must be reflected against the 200 total.');
    }

    public function test_two_companies_can_record_a_matching_vendor_payment_without_collision(): void
    {
        $billA = $this->makeBill(100.00);
        $controllerA = $this->controller();
        $firstA = $controllerA->store($this->request([$billA->id], [60], 60));
        $this->assertSame('success', $firstA['status']);

        $companyB = Company::create([
            'company_name' => 'Task 5 Payment Company B ' . uniqid(),
            'company_email' => 'task5-vendor-payment-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
            'date_format' => 'd-m-Y',
        ]);

        session(['user' => User::where('email', 'admin@example.com')->firstOrFail(), 'company' => $companyB]);

        $currencyBId = Currency::where('company_id', $companyB->id)->value('id') ?? Currency::first()->id;
        $vendorB = PurchaseVendor::create([
            'company_id' => $companyB->id,
            'primary_name' => 'Task 5 Payment Vendor B ' . uniqid(),
            'currency_id' => $currencyBId,
        ]);
        $orderB = PurchaseOrder::create(['company_id' => $companyB->id, 'vendor_id' => $vendorB->id]);
        $billB = PurchaseBill::create([
            'company_id' => $companyB->id,
            'purchase_bill_number' => random_int(100000, 999999),
            'purchase_vendor_id' => $vendorB->id,
            'purchase_order_id' => $orderB->id,
            'total' => 100.00,
            'status' => 'open',
            'due_amount' => 100.00,
        ]);

        $controllerB = new PurchaseVendorPaymentController();
        $controllerB->company = $companyB;

        $requestB = StoreRequest::create('/vendor-payments', 'POST', [
            'vendor_id' => $vendorB->id,
            'bill_id' => [$billB->id],
            'amount_paid_per' => [60],
            'payment_made' => 60,
            'payment_date' => now()->format('d-m-Y'),
            'excess' => 0,
            'redirect_url' => '',
            'idempotency_token' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $requestB->setContainer(app());
        $requestB->setRedirector(app('redirect'));
        app()->instance('request', $requestB);
        $requestB->validateResolved();

        // Must NOT collide with company A's identically-shaped (same
        // amount, same day) payment - a separate tenant's matching
        // idempotency fingerprint is scoped by company_id inside
        // IdempotencyService, not a global key.
        $secondB = $controllerB->store($requestB);

        $this->assertSame('success', $secondB['status']);
        $this->assertSame(1, PurchaseVendorPayment::withoutGlobalScopes()->where('company_id', $this->companyId)->where('purchase_vendor_id', $this->vendor->id)->count());
        $this->assertSame(1, PurchaseVendorPayment::withoutGlobalScopes()->where('company_id', $companyB->id)->where('purchase_vendor_id', $vendorB->id)->count());
    }
}
