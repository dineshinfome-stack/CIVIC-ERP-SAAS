<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Purchase\Entities\PurchaseBill;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Http\Controllers\PurchaseBillController;
use Modules\Purchase\Http\Requests\StoreBill;
use Tests\TestCase;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
 * purchase_bills.(company_id, purchase_order_id) is a plain, non-unique
 * index now (see the 2026_08_11_120001 migration's revised docblock) - the
 * roadmap requires partial/multiple billing against one PO, so the schema
 * must not forbid it, even though StoreBill's own validation rule still
 * restricts the CURRENT UI flow to one bill per PO (deliberately left
 * as-is - see that class). Duplicate-submission protection for a single
 * bill-creation request now comes from PurchaseBillController::store()'s
 * explicit idempotency token.
 */
class PurchaseBillIdempotencyTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private User $admin;
    private PurchaseVendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $this->admin->company_id;
        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyId)]);

        $this->vendor = PurchaseVendor::create([
            'company_id' => $this->companyId,
            'primary_name' => 'Task 5 Bill Vendor ' . uniqid(),
        ]);
    }

    private function makeOrder(): PurchaseOrder
    {
        return PurchaseOrder::create(['company_id' => $this->companyId, 'vendor_id' => $this->vendor->id]);
    }

    private function controller(): PurchaseBillController
    {
        $controller = new PurchaseBillController();
        $controller->company = Company::findOrFail($this->companyId);

        return $controller;
    }

    private function request(int $orderId, float $total = 100, ?string $idempotencyToken = null): StoreBill
    {
        // StoreBill::create() (inherited from Illuminate\Http\Request)
        // builds the request directly, without going through the
        // container's resolution pipeline - so validateResolved() never
        // runs and StoreBill's own 'purchase_order_id' => unique:
        // purchase_bills rule (deliberately left in place for the current
        // UI flow) is bypassed here, isolating the persistence-layer/
        // idempotency behavior these tests target.
        return StoreBill::create('/bills', 'POST', [
            'bill_number' => (string) random_int(100000, 999999),
            'vendor_id' => $this->vendor->id,
            'purchase_order_id' => $orderId,
            'issue_date' => now()->format('d-m-Y'),
            'sub_total' => $total,
            'total' => $total,
            'discount_value' => 0,
            'discount_type' => 'fixed',
            'type' => 'open',
            'idempotency_token' => $idempotencyToken ?? (string) Str::uuid(),
        ]);
    }

    public function test_multiple_legitimate_bills_can_reference_one_purchase_order(): void
    {
        $order = $this->makeOrder();
        $controller = $this->controller();

        $controller->store($this->request($order->id, 60));
        $controller->store($this->request($order->id, 40));

        $this->assertSame(
            2,
            PurchaseBill::where('purchase_order_id', $order->id)->count(),
            'A purchase order must support multiple (e.g. partial) bills.'
        );
    }

    public function test_retrying_the_same_bill_request_creates_only_one_bill(): void
    {
        $order = $this->makeOrder();
        $controller = $this->controller();
        $token = (string) Str::uuid();

        $controller->store($this->request($order->id, 100, $token));
        // Same token - a real browser retry of the same submission.
        $controller->store($this->request($order->id, 100, $token));

        $this->assertSame(
            1,
            PurchaseBill::where('purchase_order_id', $order->id)->count(),
            'A duplicate submission (same token) must not create a second bill.'
        );
    }

    public function test_different_tokens_allow_legitimate_subsequent_bills(): void
    {
        $order = $this->makeOrder();
        $controller = $this->controller();

        $controller->store($this->request($order->id, 60, (string) Str::uuid()));
        $controller->store($this->request($order->id, 40, (string) Str::uuid()));

        $this->assertSame(2, PurchaseBill::where('purchase_order_id', $order->id)->count());
    }

    /**
     * Existing current-flow validation (StoreBill's own
     * 'purchase_order_id' => unique:purchase_bills rule, left untouched by
     * this remediation) still rejects a second bill submitted through the
     * real, validated HTTP form for the same PO - proving the schema
     * change didn't silently alter today's UI-facing behavior, only what
     * is possible at the persistence layer for future partial-billing work.
     */
    public function test_existing_current_flow_validation_still_rejects_a_second_bill_for_the_same_po(): void
    {
        $order = $this->makeOrder();

        PurchaseBill::create([
            'company_id' => $this->companyId,
            'purchase_bill_number' => random_int(100000, 999999),
            'purchase_vendor_id' => $this->vendor->id,
            'purchase_order_id' => $order->id,
            'total' => 100,
            'status' => 'open',
        ]);

        $validator = \Illuminate\Support\Facades\Validator::make(
            ['purchase_order_id' => $order->id, 'bill_number' => (string) random_int(100000, 999999), 'vendor_id' => $this->vendor->id, 'issue_date' => now()->format('d-m-Y')],
            (new StoreBill())->rules()
        );

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('purchase_order_id', $validator->errors()->toArray());
    }

    public function test_purchase_bills_purchase_order_id_column_has_no_unique_constraint(): void
    {
        $order = $this->makeOrder();

        PurchaseBill::create([
            'company_id' => $this->companyId,
            'purchase_bill_number' => random_int(100000, 999999),
            'purchase_vendor_id' => $this->vendor->id,
            'purchase_order_id' => $order->id,
            'total' => 100,
            'status' => 'open',
        ]);

        // Must NOT throw - the old unique(company_id, purchase_order_id)
        // constraint has been removed.
        DB::table('purchase_bills')->insert([
            'company_id' => $this->companyId,
            'purchase_bill_number' => random_int(100000, 999999),
            'purchase_vendor_id' => $this->vendor->id,
            'purchase_order_id' => $order->id,
            'total' => 100,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(2, PurchaseBill::where('purchase_order_id', $order->id)->count());
    }

    public function test_two_companies_can_each_have_a_bill_referencing_the_same_purchase_order_id_value(): void
    {
        $companyB = Company::create([
            'company_name' => 'Task 5 Bill Company B ' . uniqid(),
            'company_email' => 'task5-bill-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        $order = $this->makeOrder();

        DB::table('purchase_bills')->insert([
            'company_id' => $this->companyId,
            'purchase_bill_number' => random_int(100000, 999999),
            'purchase_vendor_id' => $this->vendor->id,
            'purchase_order_id' => $order->id,
            'total' => 100,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('purchase_bills')->insert([
            'company_id' => $companyB->id,
            'purchase_bill_number' => random_int(100000, 999999),
            'purchase_vendor_id' => $this->vendor->id,
            'purchase_order_id' => $order->id,
            'total' => 100,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(1, PurchaseBill::withoutGlobalScopes()->where('company_id', $this->companyId)->where('purchase_order_id', $order->id)->count());
        $this->assertSame(1, PurchaseBill::withoutGlobalScopes()->where('company_id', $companyB->id)->where('purchase_order_id', $order->id)->count());
    }
}
