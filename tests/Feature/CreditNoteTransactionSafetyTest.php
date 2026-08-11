<?php

namespace Tests\Feature;

use App\Models\ClientDetails;
use App\Models\CreditNoteItem;
use App\Models\CreditNotes;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\User;
use App\Models\UserAuth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Regression test for the Phase 0 transaction-safety fix to CreditNoteController::store().
 *
 * Before the fix, DB::commit() ran BEFORE the CreditNoteItem::create() loop, so a mid-loop
 * failure left a committed, item-less CreditNotes header (see docs/erp/phase-0/transaction-safety-audit.md).
 * The fix moves DB::commit() to after the item loop so header+items are atomic.
 *
 * This test uses DatabaseTransactions (not RefreshDatabase) so it runs safely against the
 * already-migrated dev database without touching schema or existing seed data - everything
 * written here is rolled back when the test ends.
 */
class CreditNoteTransactionSafetyTest extends TestCase
{
    use DatabaseTransactions;

    private User $adminUser;
    private UserAuth $adminUserAuth;

    protected function setUp(): void
    {
        parent::setUp();

        // This app authenticates against App\Models\UserAuth (config/auth.php's
        // 'model' => App\Models\UserAuth::class), while App\Models\User is the
        // company-scoped business-profile row, linked via users.user_auth_id.
        // The user()/company() helpers (app/Helper/start.php) bridge the two via
        // User::where('user_auth_id', auth()->id()).
        $this->adminUser = User::where('email', 'admin@example.com')->firstOrFail();
        $this->adminUserAuth = UserAuth::findOrFail($this->adminUser->user_auth_id);
    }

    public function test_store_creates_header_and_items_together_on_success(): void
    {
        // withoutEvents: this fixture only needs a real invoice row to attach a credit note
        // to - it deliberately bypasses unrelated observers (e.g. Modules/Webhooks'
        // InvoiceObserver::sendQueue(), which assumes a client relation this minimal
        // fixture doesn't set up and isn't relevant to the transaction-safety property
        // under test here).
        $clientDetails = ClientDetails::where('company_id', $this->adminUser->company_id)->firstOrFail();
        $currency = Currency::where('company_id', $this->adminUser->company_id)->firstOrFail();

        $invoice = Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $this->adminUser->company_id,
            'client_id' => $clientDetails->user_id,
            'currency_id' => $currency->id,
            'invoice_number' => 'PHASE0-TEST-' . uniqid(),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'unpaid',
            // Normally set by the core InvoiceObserver::creating(), which withoutEvents()
            // bypasses - supplied manually so later code that expects a public-link hash
            // (e.g. Modules/Webhooks' InvoiceObserver::sendQueue()) doesn't choke on null.
            'hash' => md5(microtime() . uniqid()),
        ]));

        $response = $this->actingAs($this->adminUserAuth)->post(route('creditnotes.store'), [
            'invoice_id' => $invoice->id,
            'cn_number' => 'CNPHASE0' . uniqid(),
            // CreditNotes::setIssueDateAttribute()/setDueDateAttribute() parse with 'd-m-Y'
            // (this app's UI date-picker format), not ISO Y-m-d.
            'issue_date' => now()->format('d-m-Y'),
            'due_date' => now()->addDays(7)->format('d-m-Y'),
            'sub_total' => 50,
            'discount_value' => 0,
            'discount_type' => 'fixed',
            'total' => 50,
            'adjustment_amount' => 50,
            'item_name' => ['Test credited item'],
            'item_summary' => ['A test line item'],
            'quantity' => [1],
            'cost_per_item' => [50],
            'amount' => [50],
            'idempotency_token' => (string) \Illuminate\Support\Str::uuid(),
        ]);

        $response->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('credit_notes', ['invoice_id' => $invoice->id]);

        $creditNote = CreditNotes::where('invoice_id', $invoice->id)->firstOrFail();

        // The core regression assertion: items exist for the header that was just created,
        // proving the reordered commit still produces a complete, non-partial record on success.
        $this->assertDatabaseHas('credit_note_items', [
            'credit_note_id' => $creditNote->id,
            'item_name' => 'Test credited item',
        ]);
        $this->assertSame(1, CreditNoteItem::where('credit_note_id', $creditNote->id)->count());
    }
}
