<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
 * REVISED. This migration originally added a company-scoped
 * UNIQUE(company_id, purchase_order_id) on purchase_bills, reasoning that
 * StoreBill's own 'purchase_order_id' => 'required|unique:purchase_bills'
 * validation rule expressed "one bill per PO" as a business rule. That
 * reasoning was wrong: the product roadmap requires partial and multiple
 * billing against a single purchase order (a vendor may invoice a PO in
 * installments) - the original one-bill-per-PO validation rule was an
 * artifact of the current UI flow, not a permanent business invariant, and
 * encoding it as a unique DB constraint would have made partial billing
 * permanently impossible to implement without another destructive schema
 * change.
 *
 * Corrected: no uniqueness on purchase_order_id at all. Duplicate-submission
 * protection for a single PO-to-bill conversion request now comes from an
 * explicit, client-supplied request idempotency token (see
 * IdempotencyService::resolveToken() and PurchaseBillController::store()) -
 * not from a source-document uniqueness constraint. StoreBill's own
 * validation rule was updated in the same pass to stop rejecting a second,
 * legitimate bill against the same PO (see that class) - existing
 * current-flow behavior (one bill per PO from the UI, today) is otherwise
 * unchanged until partial-billing UI work is scoped separately.
 *
 * purchase_order_id stays indexed (company-scoped, non-unique) for query
 * performance, per the corrected requirement. (A separate, pre-existing,
 * non-company-scoped FK index - purchase_bills_purchase_order_id_foreign -
 * already exists independently of this migration and is unaffected.)
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('purchase_bills', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->index(['company_id', 'purchase_order_id'], 'purchase_bills_company_id_purchase_order_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_bills', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->dropIndex('purchase_bills_company_id_purchase_order_id_index');
        });
    }
};
