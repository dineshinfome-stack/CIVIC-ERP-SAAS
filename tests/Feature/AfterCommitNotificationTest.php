<?php

namespace Tests\Feature;

use App\Events\NewCreditNoteEvent;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\CreditNotes;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Purchase\Entities\PurchaseBill;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Entities\PurchaseVendorCredit;
use Modules\Purchase\Events\NewPurchaseBillEvent;
use Modules\Purchase\Events\VendorCreditEvent;
use Tests\TestCase;

/**
 * Phase A Task 4 item 5 (docs/erp/phase-a/posting-audit.md): proves
 * CreditNoteObserver, PurchaseBillObserver, and PurchaseVendorCreditObserver
 * (PurchaseOrderObserver and PurchaseVendorPaymentObserver are covered by
 * their own dedicated tests, Task 4 items 4 and 3 respectively) now dispatch
 * their notifications only via DB::afterCommit() - never on rollback, exactly
 * once on success, and never duplicated by a transaction retry (the retry
 * case specifically is tests/Feature/AfterCommitNotificationRetryTest.php).
 *
 * Deliberately does NOT use Illuminate\Foundation\Testing\DatabaseTransactions:
 * that trait wraps the whole test in its own outer transaction that is
 * always ROLLED BACK at tearDown, never committed - and
 * Illuminate\Database\DatabaseTransactionsManager only actually fires
 * afterCommit() callbacks when the OUTERMOST transaction commits
 * (afterCommitCallbacksShouldBeExecuted() returns level === 0). Under that
 * trait, this test's own DB::transaction() call would only ever be a nested
 * savepoint, so its afterCommit() callbacks would never fire at all - a
 * "fires after commit" test would silently pass for the wrong reason (or, as
 * found while writing this, fail for a confusing reason). Cleans up its own
 * rows manually in tearDown() instead.
 *
 * Also deliberately overrides Application::runningInConsole() to false for
 * the duration of each test (restored in tearDown()): every observer touched
 * here gates its entire created() body behind isRunningInConsoleOrSeeding(),
 * which is unconditionally true for the whole PHPUnit process (a pre-existing
 * constraint, the same one that required extracting
 * PurchaseOrderObserver::processItemsAndAttachments() as a testability seam
 * in Task 4 item 4) - without this override, the code under test would never
 * run at all, and every assertion below would trivially "pass" by testing
 * nothing.
 */
class AfterCommitNotificationTest extends TestCase
{
    private int $companyId;
    private User $admin;
    private array $creditNoteIds = [];
    private array $billIds = [];
    private array $orderIds = [];
    private array $vendorIds = [];
    private array $vendorCreditIds = [];
    private ?int $invoiceId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $this->admin->company_id;
        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyId)]);

        if (!ClientDetails::where('user_id', $this->admin->id)->exists()) {
            ClientDetails::create(['user_id' => $this->admin->id]);
        }

        $this->setRunningInConsole(false);
    }

    protected function tearDown(): void
    {
        $this->setRunningInConsole(true);

        if (!empty($this->creditNoteIds)) {
            CreditNotes::withoutGlobalScopes()->whereIn('id', $this->creditNoteIds)->forceDelete();
        }

        if ($this->invoiceId !== null) {
            Invoice::withoutGlobalScopes()->where('id', $this->invoiceId)->delete();
        }

        if (!empty($this->billIds)) {
            PurchaseBill::whereIn('id', $this->billIds)->delete();
        }

        if (!empty($this->vendorCreditIds)) {
            PurchaseVendorCredit::whereIn('id', $this->vendorCreditIds)->delete();
        }

        if (!empty($this->orderIds)) {
            PurchaseOrder::whereIn('id', $this->orderIds)->delete();
        }

        if (!empty($this->vendorIds)) {
            PurchaseVendor::whereIn('id', $this->vendorIds)->delete();
        }

        parent::tearDown();
    }

    private function setRunningInConsole(bool $value): void
    {
        $property = new \ReflectionProperty(app(), 'isRunningInConsole');
        $property->setAccessible(true);
        $property->setValue(app(), $value);
    }

    // --- CreditNoteObserver ---

    private function makeCreditNoteInvoice(): Invoice
    {
        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $invoice = Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $this->companyId,
            'client_id' => $this->admin->id,
            'invoice_number' => 'AC-TEST-' . uniqid(),
            'original_invoice_number' => (string) random_int(100000, 999999),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 10,
            'total' => 10,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));
        $this->invoiceId = $invoice->id;

        return $invoice;
    }

    public function test_credit_note_event_does_not_fire_on_rollback(): void
    {
        Event::fake([NewCreditNoteEvent::class]);
        $invoice = $this->makeCreditNoteInvoice();

        try {
            DB::transaction(function () use ($invoice) {
                CreditNotes::create([
                    'company_id' => $this->companyId,
                    'client_id' => $this->admin->id,
                    'invoice_id' => $invoice->id,
                    'cn_number' => 'CN-TEST-' . uniqid(),
                    'issue_date' => now()->format('d-m-Y'),
                    'due_date' => now()->format('d-m-Y'),
                    'sub_total' => 5,
                    'total' => 5,
                ]);

                throw new \RuntimeException('deliberate rollback');
            });
        } catch (\RuntimeException $e) {
            // expected
        }

        Event::assertNotDispatched(NewCreditNoteEvent::class);
    }

    public function test_credit_note_event_fires_exactly_once_after_commit(): void
    {
        Event::fake([NewCreditNoteEvent::class]);
        $invoice = $this->makeCreditNoteInvoice();

        $creditNote = DB::transaction(function () use ($invoice) {
            return CreditNotes::create([
                'company_id' => $this->companyId,
                'client_id' => $this->admin->id,
                'invoice_id' => $invoice->id,
                'cn_number' => 'CN-TEST-' . uniqid(),
                'issue_date' => now()->format('d-m-Y'),
                'due_date' => now()->format('d-m-Y'),
                'sub_total' => 5,
                'total' => 5,
            ]);
        });
        $this->creditNoteIds[] = $creditNote->id;

        Event::assertDispatchedTimes(NewCreditNoteEvent::class, 1);
    }

    // --- PurchaseBillObserver ---

    public function test_purchase_bill_event_does_not_fire_on_rollback(): void
    {
        Event::fake([NewPurchaseBillEvent::class]);
        $vendor = PurchaseVendor::create(['company_id' => $this->companyId, 'primary_name' => 'AC Test Vendor ' . uniqid()]);
        $this->vendorIds[] = $vendor->id;
        // PurchaseBillObserver::created() unconditionally dereferences
        // PurchaseOrder::find($bill->purchase_order_id)->purchase_order_number
        // with no null check - a pre-existing bug, out of scope for Task 4
        // item 5, worked around here exactly as in
        // tests/Feature/VendorCreditApplicationTest.php.
        $order = PurchaseOrder::create(['company_id' => $this->companyId, 'vendor_id' => $vendor->id]);
        $this->orderIds[] = $order->id;

        try {
            DB::transaction(function () use ($vendor, $order) {
                PurchaseBill::create([
                    'company_id' => $this->companyId,
                    'purchase_bill_number' => random_int(100000, 999999),
                    'purchase_vendor_id' => $vendor->id,
                    'purchase_order_id' => $order->id,
                    'total' => 10,
                ]);

                throw new \RuntimeException('deliberate rollback');
            });
        } catch (\RuntimeException $e) {
            // expected
        }

        Event::assertNotDispatched(NewPurchaseBillEvent::class);
    }

    public function test_purchase_bill_event_fires_exactly_once_after_commit(): void
    {
        Event::fake([NewPurchaseBillEvent::class]);
        $vendor = PurchaseVendor::create(['company_id' => $this->companyId, 'primary_name' => 'AC Test Vendor ' . uniqid()]);
        $this->vendorIds[] = $vendor->id;
        $order = PurchaseOrder::create(['company_id' => $this->companyId, 'vendor_id' => $vendor->id]);
        $this->orderIds[] = $order->id;

        $bill = DB::transaction(function () use ($vendor, $order) {
            return PurchaseBill::create([
                'company_id' => $this->companyId,
                'purchase_bill_number' => random_int(100000, 999999),
                'purchase_vendor_id' => $vendor->id,
                'purchase_order_id' => $order->id,
                'total' => 10,
            ]);
        });
        $this->billIds[] = $bill->id;

        Event::assertDispatchedTimes(NewPurchaseBillEvent::class, 1);
    }

    // --- PurchaseVendorCreditObserver ---

    /**
     * VendorCreditEvent dispatches from created() when isDirty('vendor_id')
     * is true, which a plain create() satisfies (fireModelEvent('created')
     * runs before syncOriginal(), so the freshly-set vendor_id is still
     * "dirty" relative to the new model's empty original state) - no manual
     * dirty-forcing needed, just a normal create() with runningInConsole
     * disabled (see the class docblock).
     */
    public function test_vendor_credit_event_does_not_fire_on_rollback(): void
    {
        Event::fake([VendorCreditEvent::class]);
        $vendor = PurchaseVendor::create(['company_id' => $this->companyId, 'primary_name' => 'AC Test Vendor ' . uniqid()]);
        $this->vendorIds[] = $vendor->id;
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        try {
            DB::transaction(function () use ($vendor, $currencyId) {
                PurchaseVendorCredit::create([
                    'company_id' => $this->companyId,
                    'vendor_id' => $vendor->id,
                    'currency_id' => $currencyId,
                    'sub_total' => 5,
                    'total' => 5,
                ]);

                throw new \RuntimeException('deliberate rollback');
            });
        } catch (\RuntimeException $e) {
            // expected
        }

        Event::assertNotDispatched(VendorCreditEvent::class);
    }

    public function test_vendor_credit_event_fires_exactly_once_after_commit(): void
    {
        Event::fake([VendorCreditEvent::class]);
        $vendor = PurchaseVendor::create(['company_id' => $this->companyId, 'primary_name' => 'AC Test Vendor ' . uniqid()]);
        $this->vendorIds[] = $vendor->id;
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $vendorCreditId = DB::transaction(function () use ($vendor, $currencyId) {
            $vendorCredit = PurchaseVendorCredit::create([
                'company_id' => $this->companyId,
                'vendor_id' => $vendor->id,
                'currency_id' => $currencyId,
                'sub_total' => 5,
                'total' => 5,
            ]);

            return $vendorCredit->id;
        });
        $this->vendorCreditIds[] = $vendorCreditId;

        Event::assertDispatchedTimes(VendorCreditEvent::class, 1);
    }
}
