<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
 * REVISED. This migration originally added a company-scoped
 * UNIQUE(company_id, invoice_id) on credit_notes, reasoning that
 * StoreCreditNotes' own 'invoice_id' => Rule::unique('credit_notes')
 * validation rule expressed "one credit note per invoice" as a business
 * rule. That reasoning was wrong: an invoice legitimately supports multiple
 * partial credit notes (e.g. two separate return/adjustment events against
 * the same invoice), and the original StoreCreditNotes validation rule was
 * itself an unexamined artifact of the current single-credit-note UI flow,
 * not a real business invariant - encoding it as a permanent unique DB
 * constraint would have made a second, legitimate partial credit note
 * against the same invoice permanently impossible.
 *
 * Corrected: no uniqueness on invoice_id at all. Duplicate-submission
 * protection for a single credit-note creation request now comes from an
 * explicit, client-supplied request idempotency token (see
 * IdempotencyService::resolveToken() and CreditNoteController::store()) -
 * not from a source-document uniqueness constraint. The "total credited
 * amount must not exceed the invoice's allowable balance" business rule is
 * enforced separately, in CreditNoteController::store(), against the sum of
 * the invoice's existing credit notes - not via a schema constraint.
 *
 * invoice_id stays indexed (company-scoped, non-unique) for query
 * performance, per the corrected requirement.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('credit_notes', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->index(['company_id', 'invoice_id'], 'credit_notes_company_id_invoice_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->dropIndex('credit_notes_company_id_invoice_id_index');
        });
    }
};
