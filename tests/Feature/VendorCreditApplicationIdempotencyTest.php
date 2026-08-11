<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\IdempotencyKey;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Modules\Purchase\Entities\PurchaseBill;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchasePaymentBill;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Entities\PurchaseVendorCredit;
use Modules\Purchase\Http\Controllers\VendorCreditController;
use Tests\TestCase;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md): dedicated
 * idempotency-boundary tests for VendorCreditController::applyBillCredit(),
 * on top of Task 4's own atomicity/over-application tests
 * (VendorCreditApplicationTest.php).
 */
class VendorCreditApplicationIdempotencyTest extends TestCase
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
            'primary_name' => 'Task 5 Idempotency Vendor ' . uniqid(),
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

    public function test_a_materially_different_application_against_the_same_credit_proceeds_independently(): void
    {
        $credit = $this->makeCredit(100.00);
        $billA = $this->makeBill(40.00);
        $billB = $this->makeBill(40.00);
        $controller = app(VendorCreditController::class);

        // Two DIFFERENT, legitimate applications against the same credit
        // note - applying credit to bills on separate occasions is not a
        // duplicate, per this task's "do not treat ordinary intentional
        // repeat purchases as duplicates" rule.
        $first = $controller->applyBillCredit(new Request(['invoices' => [['invoiceId' => (string) $billA->id, 'value' => '30']], 'idempotency_token' => (string) \Illuminate\Support\Str::uuid()]), $credit->id);
        $second = $controller->applyBillCredit(new Request(['invoices' => [['invoiceId' => (string) $billB->id, 'value' => '30']], 'idempotency_token' => (string) \Illuminate\Support\Str::uuid()]), $credit->id);

        $this->assertSame('success', $first['status']);
        $this->assertSame('success', $second['status']);
        $this->assertSame(2, PurchasePaymentBill::where('purchase_vendor_credits_id', $credit->id)->count());
        $this->assertSame(40.0, $credit->fresh()->creditAmountRemaining());
    }

    public function test_the_same_token_with_a_materially_different_application_is_rejected(): void
    {
        $credit = $this->makeCredit(100.00);
        $billA = $this->makeBill(40.00);
        $billB = $this->makeBill(40.00);
        $controller = app(VendorCreditController::class);
        $token = (string) \Illuminate\Support\Str::uuid();

        $first = $controller->applyBillCredit(new Request(['invoices' => [['invoiceId' => (string) $billA->id, 'value' => '30']], 'idempotency_token' => $token]), $credit->id);
        $this->assertSame('success', $first['status']);

        // Same token, but a materially different application (a different
        // bill) - must be rejected as a conflict, not silently applied.
        $second = $controller->applyBillCredit(new Request(['invoices' => [['invoiceId' => (string) $billB->id, 'value' => '30']], 'idempotency_token' => $token]), $credit->id);
        $this->assertSame('fail', $second['status']);

        $this->assertSame(1, PurchasePaymentBill::where('purchase_vendor_credits_id', $credit->id)->count());
        $this->assertSame(70.0, $credit->fresh()->creditAmountRemaining());
    }

    public function test_two_companies_can_apply_matching_amounts_without_collision(): void
    {
        $companyB = Company::create([
            'company_name' => 'Task 5 Vendor Credit Company B ' . uniqid(),
            'company_email' => 'task5-vc-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        $creditA = $this->makeCredit(100.00);
        $billA = $this->makeBill(60.00);

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        session(['user' => $admin, 'company' => $companyB]);

        $currencyB = Currency::create(['company_id' => $companyB->id, 'currency_code' => 'USD', 'currency_name' => 'US Dollar', 'currency_symbol' => '$']);
        $vendorB = PurchaseVendor::create(['company_id' => $companyB->id, 'primary_name' => 'Company B Vendor ' . uniqid(), 'currency_id' => $currencyB->id]);
        $orderB = PurchaseOrder::create(['company_id' => $companyB->id, 'vendor_id' => $vendorB->id]);
        $billB = PurchaseBill::create([
            'company_id' => $companyB->id,
            'purchase_bill_number' => random_int(100000, 999999),
            'purchase_vendor_id' => $vendorB->id,
            'purchase_order_id' => $orderB->id,
            'total' => 60.00,
            'status' => 'open',
            'due_amount' => 60.00,
        ]);
        $creditB = PurchaseVendorCredit::create([
            'company_id' => $companyB->id,
            'vendor_id' => $vendorB->id,
            'currency_id' => $currencyB->id,
            'sub_total' => 100,
            'total' => 100,
            'status' => 'open',
        ]);

        $controller = app(VendorCreditController::class);

        // Company B applies the identical (bill amount) shape as Company A
        // is about to - must not collide, must not resolve to Company A's
        // result.
        $responseB = $controller->applyBillCredit(new Request(['invoices' => [['invoiceId' => (string) $billB->id, 'value' => '60']], 'idempotency_token' => (string) \Illuminate\Support\Str::uuid()]), $creditB->id);

        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);
        $responseA = $controller->applyBillCredit(new Request(['invoices' => [['invoiceId' => (string) $billA->id, 'value' => '60']], 'idempotency_token' => (string) \Illuminate\Support\Str::uuid()]), $creditA->id);

        $this->assertSame('success', $responseA['status']);
        $this->assertSame('success', $responseB['status']);
        $this->assertSame(40.0, $creditA->fresh()->creditAmountRemaining());
        $this->assertSame(40.0, $creditB->fresh()->creditAmountRemaining());
        $this->assertSame(1, PurchasePaymentBill::where('purchase_vendor_credits_id', $creditA->id)->count());
        $this->assertSame(1, PurchasePaymentBill::withoutGlobalScopes()->where('purchase_vendor_credits_id', $creditB->id)->count());
    }
}
