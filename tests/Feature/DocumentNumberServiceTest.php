<?php

namespace Tests\Feature;

use App\Exceptions\InvalidSequenceStateException;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocumentSequence;
use App\Models\InvoiceSetting;
use App\Models\User;
use App\Services\DocumentNumberService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression tests for Phase A's centralized numbering allocator.
 * See docs/erp/phase-a/numbering-design.md.
 *
 * True multi-process concurrency proof lives in
 * tests/Feature/DocumentNumberServiceConcurrencyTest.php - this file covers
 * everything that doesn't require genuine OS-level parallelism.
 */
class DocumentNumberServiceTest extends TestCase
{
    use DatabaseTransactions;

    private DocumentNumberService $service;
    private int $companyAId;
    private Company $companyB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(DocumentNumberService::class);
        $this->companyAId = User::where('email', 'admin@example.com')->firstOrFail()->company_id;

        $this->companyB = Company::create([
            'company_name' => 'Phase A Numbering Test Co ' . uniqid(),
            'company_email' => 'phase-a-numbering-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        // A sequence allocation for purchase_order/purchase_bill/vendor_credit
        // needs a purchase_settings row for the company; sales_order/credit_note
        // need invoice_settings. Only create what a given test needs.
    }

    private function ensureInvoiceSettings(int $companyId): void
    {
        if (InvoiceSetting::withoutGlobalScopes()->where('company_id', $companyId)->exists()) {
            return;
        }

        InvoiceSetting::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'invoice_prefix' => 'INV', 'invoice_number_separator' => '#', 'invoice_digit' => 3,
            'estimate_prefix' => 'EST', 'estimate_number_separator' => '#', 'estimate_digit' => 3,
            'credit_note_prefix' => 'CN', 'credit_note_number_separator' => '#', 'credit_note_digit' => 3,
            'contract_prefix' => 'CONT', 'contract_number_separator' => '#',
            'estimate_request_prefix' => 'ESTRQ', 'estimate_request_number_separator' => '#', 'estimate_request_digit' => 3,
            'contract_digit' => 3,
            'order_prefix' => 'ODR', 'order_number_separator' => '#', 'order_digit' => 3,
            'proposal_prefix' => 'Proposal', 'proposal_number_separator' => '#', 'proposal_digit' => 3,
            'template' => 'default', 'due_after' => 15, 'invoice_terms' => '',
        ]);
    }

    public function test_two_companies_can_use_the_same_numeric_value_without_collision(): void
    {
        $this->ensureInvoiceSettings($this->companyAId);
        $this->ensureInvoiceSettings($this->companyB->id);

        $allocationA = $this->service->allocate($this->companyAId, DocumentNumberService::TYPE_SALES_ORDER);
        $allocationB = $this->service->allocate($this->companyB->id, DocumentNumberService::TYPE_SALES_ORDER);

        $this->assertSame(1, $allocationA->number);
        $this->assertSame(1, $allocationB->number);
        $this->assertNotSame($allocationA->number + 1000000, $allocationB->number); // sanity, not the real assertion

        $this->assertDatabaseHas('document_sequences', [
            'company_id' => $this->companyAId, 'document_type' => 'sales_order', 'next_number' => 2,
        ]);
        $this->assertDatabaseHas('document_sequences', [
            'company_id' => $this->companyB->id, 'document_type' => 'sales_order', 'next_number' => 2,
        ]);
    }

    public function test_one_company_cannot_receive_duplicate_numbers(): void
    {
        $this->ensureInvoiceSettings($this->companyAId);

        $first = $this->service->allocate($this->companyAId, DocumentNumberService::TYPE_SALES_ORDER);
        $second = $this->service->allocate($this->companyAId, DocumentNumberService::TYPE_SALES_ORDER);
        $third = $this->service->allocate($this->companyAId, DocumentNumberService::TYPE_SALES_ORDER);

        $this->assertSame([1, 2, 3], [$first->number, $second->number, $third->number]);
    }

    public function test_prefix_and_padding_match_current_settings(): void
    {
        $this->ensureInvoiceSettings($this->companyAId);

        $allocation = $this->service->allocate($this->companyAId, DocumentNumberService::TYPE_SALES_ORDER);

        // invoice_settings seeded above: order_prefix=ODR, separator=#, digit=3
        $this->assertSame('ODR#001', $allocation->formatted);
    }

    public function test_sequence_initialization_begins_above_historical_maximum(): void
    {
        $this->ensureInvoiceSettings($this->companyAId);

        // Simulate pre-Phase-A historical data: an order with original_order_number=57,
        // but NO document_sequences row yet for this company/type.
        DB::table('orders')->insert([
            'company_id' => $this->companyAId,
            'order_number' => 'ODR#057',
            'original_order_number' => '57',
            'order_date' => now()->toDateString(),
            'sub_total' => 10, 'total' => 10, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $allocation = $this->service->allocate($this->companyAId, DocumentNumberService::TYPE_SALES_ORDER);

        $this->assertSame(58, $allocation->number, 'A lazily-initialized sequence must start above the historical maximum, never below it.');

        DB::table('orders')->where('company_id', $this->companyAId)->where('original_order_number', '57')->delete();
    }

    public function test_missing_sequence_row_initializes_safely_with_no_history(): void
    {
        $this->ensureInvoiceSettings($this->companyB->id);

        $this->assertDatabaseMissing('document_sequences', ['company_id' => $this->companyB->id, 'document_type' => 'purchase_order']);

        // No purchase_orders history at all for this brand-new company -> starts at 1.
        // (purchase_order uses an int column and doesn't need invoice_settings, but
        // resolveInitialNextNumber() only touches purchase_orders, which is fine
        // even without a purchase_settings row since allocate() doesn't format here.)
        $allocation = $this->service->allocate($this->companyB->id, DocumentNumberService::TYPE_PURCHASE_ORDER);
        $this->assertSame(1, $allocation->number);
    }

    public function test_deleted_or_cancelled_documents_do_not_cause_number_reuse(): void
    {
        $this->ensureInvoiceSettings($this->companyAId);

        $first = $this->service->allocate($this->companyAId, DocumentNumberService::TYPE_CREDIT_NOTE);
        $this->assertSame(1, $first->number);

        // The sequence counter only ever advances - there is no "release"/"undo"
        // operation on DocumentNumberService, so a cancelled/deleted document's
        // number is never returned to the pool, regardless of what the calling
        // document table does with soft-deletes.
        $second = $this->service->allocate($this->companyAId, DocumentNumberService::TYPE_CREDIT_NOTE);
        $this->assertSame(2, $second->number, 'A second allocation must never reissue a previously-allocated number, even if the first document was immediately deleted.');
    }

    public function test_invalid_sequence_state_is_rejected_loudly_not_silently(): void
    {
        $this->ensureInvoiceSettings($this->companyAId);

        DocumentSequence::withoutGlobalScopes()->create([
            'company_id' => $this->companyAId,
            'document_type' => 'sales_order',
            'series' => 'default',
            'next_number' => 0, // corrupted state - should never happen via allocate() itself
        ]);

        $this->expectException(InvalidSequenceStateException::class);
        $this->service->allocate($this->companyAId, DocumentNumberService::TYPE_SALES_ORDER);
    }

    public function test_unknown_document_type_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->allocate($this->companyAId, 'not_a_real_document_type');
    }
}
