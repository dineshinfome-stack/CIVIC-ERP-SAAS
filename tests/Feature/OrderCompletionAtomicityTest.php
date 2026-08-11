<?php

namespace Tests\Feature;

use App\Http\Controllers\OrderController;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Phase A Task 4 item 2 (docs/erp/phase-a/posting-audit.md): proves
 * OrderController::completeOrderAtomically() makes order completion,
 * invoice creation, and automatic payment creation atomic, and that both new
 * database constraints (invoices.(company_id, order_id) unique,
 * payments.(company_id, idempotency_key) unique - company-scoped per the
 * Task 4 remediation review) actually hold. Real multi-process concurrency
 * proof is in OrderCompletionConcurrencyTest.php. Cross-company independence
 * for both constraints is covered separately in
 * TenantScopedUniqueConstraintsTest.php.
 */
class OrderCompletionAtomicityTest extends TestCase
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

        // Modules\Webhooks\Observers\InvoiceObserver::sendQueue() (fires on
        // Invoice::saved() whenever send_status=1 - the real, existing value
        // completeOrderAtomically() sets, unchanged from before this fix)
        // unconditionally dereferences $invoice->clientdetails->toArray() -
        // a pre-existing bug, out of scope for Task 4 item 2, worked around
        // here by giving the test's client a real ClientDetails row, the
        // same way it was worked around in InvoiceNumberingConcurrencyTest.
        if (!\App\Models\ClientDetails::where('user_id', $this->admin->id)->exists()) {
            \App\Models\ClientDetails::create(['user_id' => $this->admin->id]);
        }

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }
    }

    private function makeOrder(): Order
    {
        return Order::create([
            'company_id' => $this->companyId,
            'client_id' => $this->admin->id,
            'currency_id' => \App\Models\Currency::first()->id,
            'order_date' => now()->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'pending',
        ]);
    }

    public function test_completing_an_order_creates_invoice_and_payment_together(): void
    {
        $order = $this->makeOrder();

        $method = new \ReflectionMethod(OrderController::class, 'completeOrderAtomically');
        $method->setAccessible(true);
        $controller = new OrderController();
        $controller->company = Company::findOrFail($this->companyId);

        $invoice = $method->invoke($controller, $order, new Request(), 'completed');

        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertSame($order->id, $invoice->order_id);
        $this->assertSame('paid', $invoice->status);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'invoice_id' => $invoice->id,
            'idempotency_key' => 'order-completion:' . $order->id,
            'status' => 'complete',
        ]);
    }

    public function test_completing_an_order_twice_reuses_the_invoice_and_does_not_duplicate_the_payment(): void
    {
        $order = $this->makeOrder();

        $method = new \ReflectionMethod(OrderController::class, 'completeOrderAtomically');
        $method->setAccessible(true);
        $controller = new OrderController();
        $controller->company = Company::findOrFail($this->companyId);

        $invoiceA = $method->invoke($controller, $order, new Request(), 'completed');
        $invoiceB = $method->invoke($controller, $order->fresh(), new Request(), 'completed');

        $this->assertSame($invoiceA->id, $invoiceB->id, 'A second completion attempt must reuse the same invoice, not create a second one.');
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('order_id', $order->id)->count());
        $this->assertSame(1, Payment::where('idempotency_key', 'order-completion:' . $order->id)->count(), 'The automatic payment must not be duplicated on a second completion attempt.');
    }

    public function test_invoices_order_id_unique_constraint_rejects_a_direct_duplicate_insert(): void
    {
        $order = $this->makeOrder();

        Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $this->companyId,
            'order_id' => $order->id,
            'invoice_number' => 'DUP-A-' . uniqid(),
            'original_invoice_number' => '1',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 10,
            'total' => 10,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));

        $this->expectException(\Illuminate\Database\QueryException::class);

        Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $this->companyId,
            'order_id' => $order->id,
            'invoice_number' => 'DUP-B-' . uniqid(),
            'original_invoice_number' => '2',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 10,
            'total' => 10,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));
    }

    public function test_payments_idempotency_key_unique_constraint_rejects_a_direct_duplicate_insert(): void
    {
        $order = $this->makeOrder();
        $key = 'order-completion:' . $order->id;
        $currencyId = \App\Models\Currency::first()->id;

        // Task 4 remediation review point 1: the constraint is now
        // (company_id, idempotency_key), so company_id must be non-null for
        // this test to prove anything - matching real usage, where
        // PaymentObserver::creating() always derives company_id from
        // currency_id (never left null for a real payment).
        Payment::create(['idempotency_key' => $key, 'currency_id' => $currencyId, 'amount' => 10, 'status' => 'complete']);

        $this->expectException(\Illuminate\Database\QueryException::class);

        Payment::create(['idempotency_key' => $key, 'currency_id' => $currencyId, 'amount' => 20, 'status' => 'complete']);
    }
}
