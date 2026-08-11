<?php

namespace Tests\Feature;

use App\Http\Controllers\CreditNoteController;
use App\Http\Requests\CreditNotes\StoreCreditNotes;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\CreditNotes;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
 * proves CreditNoteController::store() resolves a same-token resubmission
 * to the original credit note; that an invoice legitimately supports
 * MULTIPLE partial credit notes (the credit_notes.(company_id, invoice_id)
 * unique constraint from the original Task 5 design was wrong and has been
 * removed - see the 2026_08_11_130001 migration's revised docblock); that
 * different tokens allow separate, legitimate credits against the same
 * invoice; and that the total credited amount is still capped at the
 * invoice's own balance, enforced as a business rule, not a schema
 * constraint.
 *
 * Calls the controller directly with a plain, unvalidated Request (the
 * same technique VendorCreditApplicationTest/VendorPaymentAtomicityTest
 * already use) rather than a real HTTP POST, so each test controls its own
 * idempotency_token explicitly.
 */
class CreditNoteIdempotencyTest extends TestCase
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

    private function makeInvoice(float $total = 100): Invoice
    {
        $clientDetails = ClientDetails::where('company_id', $this->companyId)->first();
        $currency = Currency::where('company_id', $this->companyId)->firstOrFail();

        return Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $this->companyId,
            'client_id' => $clientDetails?->user_id ?? $this->admin->id,
            'currency_id' => $currency->id,
            'invoice_number' => 'TASK5-CN-TEST-' . uniqid(),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => $total,
            'total' => $total,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));
    }

    private function controller(): CreditNoteController
    {
        $controller = app(CreditNoteController::class);
        $controller->company = Company::findOrFail($this->companyId);

        return $controller;
    }

    private function request(int $invoiceId, float $total = 50, ?string $idempotencyToken = null): StoreCreditNotes
    {
        // StoreCreditNotes::create() (inherited from Illuminate\Http\Request)
        // builds the request object directly, without going through the
        // container's resolution pipeline - so ValidatesWhenResolvedTrait's
        // validateResolved() never runs, isolating the idempotency/balance
        // logic these tests target from StoreCreditNotes' own (unrelated)
        // cn_number uniqueness validation.
        return StoreCreditNotes::create('/creditnotes', 'POST', [
            'invoice_id' => $invoiceId,
            'cn_number' => 'CNTASK5' . uniqid(),
            'issue_date' => now()->format('d-m-Y'),
            'due_date' => now()->addDays(7)->format('d-m-Y'),
            'sub_total' => $total,
            'discount_value' => 0,
            'discount_type' => 'fixed',
            'total' => $total,
            'adjustment_amount' => $total,
            'item_name' => ['Test credited item'],
            'item_summary' => ['A test line item'],
            'quantity' => [1],
            'cost_per_item' => [$total],
            'amount' => [$total],
            'idempotency_token' => $idempotencyToken ?? (string) Str::uuid(),
        ]);
    }

    public function test_a_sequential_duplicate_submission_resolves_to_the_existing_credit_note(): void
    {
        $invoice = $this->makeInvoice();
        $controller = $this->controller();
        $token = (string) Str::uuid();

        $controller->store($this->request($invoice->id, 50, $token));
        $this->assertSame(1, CreditNotes::where('invoice_id', $invoice->id)->count());

        // Same token - a real browser retry of the same submission.
        $controller->store($this->request($invoice->id, 50, $token));

        $this->assertSame(
            1,
            CreditNotes::where('invoice_id', $invoice->id)->count(),
            'A duplicate submission (same token) must not create a second credit note for the same invoice.'
        );
    }

    public function test_two_legitimate_partial_credit_notes_can_reference_the_same_invoice(): void
    {
        $invoice = $this->makeInvoice(100);
        $controller = $this->controller();

        $first = $controller->store($this->request($invoice->id, 40));
        $second = $controller->store($this->request($invoice->id, 60));

        $this->assertSame('success', $first['status']);
        $this->assertSame('success', $second['status']);
        $this->assertSame(
            2,
            CreditNotes::where('invoice_id', $invoice->id)->count(),
            'An invoice must support multiple partial credit notes.'
        );
        $this->assertSame(100.0, (float) CreditNotes::where('invoice_id', $invoice->id)->sum('total'));
    }

    public function test_different_tokens_allow_separate_legitimate_credits_against_the_same_invoice(): void
    {
        $invoice = $this->makeInvoice(100);
        $controller = $this->controller();

        $first = $controller->store($this->request($invoice->id, 30, (string) Str::uuid()));
        $second = $controller->store($this->request($invoice->id, 20, (string) Str::uuid()));

        $this->assertSame(2, CreditNotes::where('invoice_id', $invoice->id)->count());
    }

    public function test_total_credited_amount_cannot_exceed_the_invoice_balance(): void
    {
        $invoice = $this->makeInvoice(100);
        $controller = $this->controller();

        $first = $controller->store($this->request($invoice->id, 70));
        $this->assertSame(1, CreditNotes::where('invoice_id', $invoice->id)->count());

        // 70 already credited + 40 requested = 110 > 100 available.
        $second = $controller->store($this->request($invoice->id, 40));

        $this->assertSame('fail', $second['status'] ?? 'fail', 'A credit note that would push the total credited amount past the invoice balance must be rejected.');
        $this->assertSame(
            1,
            CreditNotes::where('invoice_id', $invoice->id)->count(),
            'The rejected over-credit must not have been recorded.'
        );
        $this->assertSame(70.0, (float) CreditNotes::where('invoice_id', $invoice->id)->sum('total'), 'Historical credit-note totals must not be altered by a rejected later submission.');
    }

    public function test_a_credit_note_exactly_consuming_the_remaining_balance_succeeds(): void
    {
        $invoice = $this->makeInvoice(100);
        $controller = $this->controller();

        $controller->store($this->request($invoice->id, 70));
        $second = $controller->store($this->request($invoice->id, 30));

        $this->assertSame(2, CreditNotes::where('invoice_id', $invoice->id)->count());
        $this->assertSame(100.0, (float) CreditNotes::where('invoice_id', $invoice->id)->sum('total'));
    }

    public function test_credit_notes_invoice_id_column_has_no_unique_constraint(): void
    {
        $invoice = $this->makeInvoice(1000);

        DB::table('credit_notes')->insert([
            'company_id' => $this->companyId,
            'invoice_id' => $invoice->id,
            'cn_number' => 'CN-MULTI-A-' . uniqid(),
            'original_credit_note_number' => (string) random_int(100000, 999999),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 50,
            'total' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Must NOT throw - the old unique(company_id, invoice_id) constraint
        // has been removed; a direct second insert for the same invoice is
        // now a perfectly ordinary row.
        DB::table('credit_notes')->insert([
            'company_id' => $this->companyId,
            'invoice_id' => $invoice->id,
            'cn_number' => 'CN-MULTI-B-' . uniqid(),
            'original_credit_note_number' => (string) random_int(100000, 999999),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 30,
            'total' => 30,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(2, CreditNotes::where('invoice_id', $invoice->id)->count());
    }
}
