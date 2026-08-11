<?php

namespace Tests\Feature;

use App\Console\Commands\AutoCreateRecurringInvoices;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\RecurringInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md): proves recurring
 * invoice generation for a given (company, recurring profile, occurrence
 * date) can never happen twice, whichever of the two independent triggers
 * (RecurringInvoiceController::store()'s "generate now" immediate_invoice
 * flag, or AutoCreateRecurringInvoices' scheduled run) reaches it.
 *
 * Both call sites share the IDENTICAL protection (lock the RecurringInvoice
 * row, then check-or-create against the invoices_recurring_occurrence_unique
 * constraint - see AutoCreateRecurringInvoices::invoiceCreate()'s and
 * RecurringInvoiceController::store()'s matching docblocks), so proving it
 * thoroughly via the command's own invoiceCreate() (a plain public method,
 * directly callable, unlike the controller flow which needs a full HTTP
 * form submission) exercises the same shared logic both real triggers run.
 * The direct-insert test below additionally proves the DB constraint holds
 * regardless of which code path is used.
 */
class RecurringInvoiceIdempotencyTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private User $admin;
    private int $currencyId;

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

        $this->currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;
    }

    private function makeRecurringProfile(string $issueDate): RecurringInvoice
    {
        return RecurringInvoice::create([
            'client_id' => $this->admin->id,
            'issue_date' => $issueDate,
            'due_date' => now()->addDays(15)->format('Y-m-d'),
            'sub_total' => 100,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 100,
            'currency_id' => $this->currencyId,
            'rotation' => 'monthly',
            'billing_cycle' => null,
            'unlimited_recurring' => 1,
            'status' => 'active',
            'show_shipping_address' => 0,
        ]);
    }

    public function test_generating_the_same_occurrence_twice_creates_only_one_invoice(): void
    {
        $recurring = $this->makeRecurringProfile(now()->format('Y-m-d'));
        $command = new AutoCreateRecurringInvoices();

        // Two calls for the exact same occurrence date - simulates the
        // "generate now" + scheduled overlap, or a retried scheduler job.
        $command->invoiceCreate($recurring, now());
        $command->invoiceCreate($recurring, now());

        $this->assertSame(
            1,
            Invoice::withoutGlobalScopes()->where('invoice_recurring_id', $recurring->id)->count(),
            'Two generation attempts for the same occurrence must produce exactly one invoice.'
        );
    }

    public function test_a_later_legitimate_occurrence_is_not_blocked(): void
    {
        $recurring = $this->makeRecurringProfile(now()->format('Y-m-d'));
        $command = new AutoCreateRecurringInvoices();

        $command->invoiceCreate($recurring, now());
        $command->invoiceCreate($recurring, now()->addMonth());

        $this->assertSame(
            2,
            Invoice::withoutGlobalScopes()->where('invoice_recurring_id', $recurring->id)->count(),
            'A genuinely later occurrence (a different issue_date) must not be treated as a duplicate.'
        );

        $issueDates = Invoice::withoutGlobalScopes()->where('invoice_recurring_id', $recurring->id)->pluck('issue_date')->map(fn ($d) => $d->format('Y-m-d'))->sort()->values();
        $this->assertNotSame($issueDates[0], $issueDates[1]);
    }

    public function test_two_companies_can_generate_the_same_occurrence_date_independently(): void
    {
        $companyB = Company::create([
            'company_name' => 'Task 5 Recurring Company B ' . uniqid(),
            'company_email' => 'task5-recurring-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        // InvoiceSettingObserver::creating() unconditionally overwrites
        // company_id from the CURRENT session (company()->id), regardless
        // of what is passed to create() - Company B's session must already
        // be active before creating any of its company-scoped fixture rows.
        session(['user' => $this->admin, 'company' => $companyB]);

        \App\Models\CompanyAddress::create(['company_id' => $companyB->id, 'address' => 'Test', 'is_default' => 1]);
        $currencyB = Currency::create(['company_id' => $companyB->id, 'currency_code' => 'USD', 'currency_name' => 'US Dollar', 'currency_symbol' => '$']);
        InvoiceSetting::withoutGlobalScopes()->create([
            'company_id' => $companyB->id,
            'invoice_prefix' => 'INV', 'invoice_number_separator' => '#', 'invoice_digit' => 3,
            'estimate_prefix' => 'EST', 'estimate_number_separator' => '#', 'estimate_digit' => 3,
            'credit_note_prefix' => 'CN', 'credit_note_number_separator' => '#', 'credit_note_digit' => 3,
            'contract_prefix' => 'CONT', 'contract_number_separator' => '#',
            'estimate_request_prefix' => 'ESTRQ', 'estimate_request_number_separator' => '#', 'estimate_request_digit' => 3,
            'contract_digit' => 3,
            'order_prefix' => 'ODR', 'order_number_separator' => '#', 'order_digit' => 3,
            'proposal_prefix' => 'Proposal', 'proposal_number_separator' => '#', 'proposal_digit' => 3,
            'template' => 'invoice-5', 'due_after' => 15, 'invoice_terms' => '',
        ]);

        $occurrenceDate = now()->format('Y-m-d');

        $recurringB = RecurringInvoice::withoutGlobalScopes()->create([
            'company_id' => $companyB->id,
            'client_id' => $this->admin->id,
            'issue_date' => $occurrenceDate,
            'due_date' => now()->addDays(15)->format('Y-m-d'),
            'sub_total' => 100,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 100,
            'currency_id' => $currencyB->id,
            'rotation' => 'monthly',
            'unlimited_recurring' => 1,
            'status' => 'active',
            'show_shipping_address' => 0,
        ]);

        // DocumentNumberService's own InvoiceSetting lookup goes through
        // CompanyScope, which filters by the CURRENT session company -
        // must stay set to Company B for its own invoiceCreate() call.
        $command = new AutoCreateRecurringInvoices();
        $command->invoiceCreate($recurringB, now());

        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyId)]);
        $recurringA = $this->makeRecurringProfile($occurrenceDate);
        $command->invoiceCreate($recurringA, now());

        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('invoice_recurring_id', $recurringA->id)->count());
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('invoice_recurring_id', $recurringB->id)->count());
    }

    public function test_recurring_occurrence_unique_constraint_rejects_a_direct_duplicate_insert(): void
    {
        $recurring = $this->makeRecurringProfile(now()->format('Y-m-d'));
        $occurrenceDate = now()->format('Y-m-d');

        DB::table('invoices')->insert([
            'company_id' => $this->companyId,
            'invoice_recurring_id' => $recurring->id,
            'client_id' => $this->admin->id,
            'invoice_number' => 'RECUR-DUP-A-' . uniqid(),
            'original_invoice_number' => (string) random_int(100000, 999999),
            'issue_date' => $occurrenceDate,
            'due_date' => now()->addDays(15)->format('Y-m-d'),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'unpaid',
            'currency_id' => $this->currencyId,
            'hash' => md5(microtime() . uniqid()),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('invoices')->insert([
            'company_id' => $this->companyId,
            'invoice_recurring_id' => $recurring->id,
            'client_id' => $this->admin->id,
            'invoice_number' => 'RECUR-DUP-B-' . uniqid(),
            'original_invoice_number' => (string) random_int(100000, 999999),
            'issue_date' => $occurrenceDate,
            'due_date' => now()->addDays(15)->format('Y-m-d'),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'unpaid',
            'currency_id' => $this->currencyId,
            'hash' => md5(microtime() . uniqid()),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
