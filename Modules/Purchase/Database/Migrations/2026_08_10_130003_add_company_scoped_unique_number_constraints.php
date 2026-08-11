<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A: adds company-scoped uniqueness to purchase_orders.purchase_order_number,
 * purchase_bills.purchase_bill_number, and purchase_vendor_credits.credit_note_no.
 * See docs/erp/phase-a/numbering-audit.md (none had any DB-level protection) and
 * docs/erp/phase-a/numbering-data-profile.md (all three tables confirmed empty in
 * the civicdemo development database at the time this migration was written).
 *
 * Defensive: re-checks for duplicates at run time and halts before altering the
 * schema if any are found, rather than trusting the one-time profiling result -
 * same pattern as database/migrations/2026_08_10_130002_... (core tables) and
 * Phase 0's backfill_and_enforce_company_id_on_purchase_vendor_items_table.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->guardNoDuplicates('purchase_orders', 'purchase_order_number');
        $this->guardNoDuplicates('purchase_bills', 'purchase_bill_number');
        $this->guardNoDuplicates('purchase_vendor_credits', 'credit_note_no');

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->unique(['company_id', 'purchase_order_number'], 'purchase_orders_company_id_number_unique');
        });

        Schema::table('purchase_bills', function (Blueprint $table) {
            $table->unique(['company_id', 'purchase_bill_number'], 'purchase_bills_company_id_number_unique');
        });

        Schema::table('purchase_vendor_credits', function (Blueprint $table) {
            $table->unique(['company_id', 'credit_note_no'], 'purchase_vendor_credits_company_id_number_unique');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_vendor_credits', function (Blueprint $table) {
            $table->dropUnique('purchase_vendor_credits_company_id_number_unique');
        });

        Schema::table('purchase_bills', function (Blueprint $table) {
            $table->dropUnique('purchase_bills_company_id_number_unique');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropUnique('purchase_orders_company_id_number_unique');
        });
    }

    private function guardNoDuplicates(string $table, string $column): void
    {
        $duplicates = DB::table($table)
            ->select('company_id', $column, DB::raw('COUNT(*) as occurrences'))
            ->whereNotNull($column)
            ->groupBy('company_id', $column)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                '%s.%s: refusing to add a company-scoped unique constraint - %d duplicate ' .
                '(company_id, %s) pair(s) exist. Affected company_id values: [%s]. Row content ' .
                '(vendor data) is intentionally not included in this message. Resolve the ' .
                'duplicates manually, then re-run this migration.',
                $table,
                $column,
                $duplicates->count(),
                $column,
                $duplicates->pluck('company_id')->unique()->implode(', ')
            ));
        }
    }
};
