<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A: adds company-scoped uniqueness to orders.order_number and
 * credit_notes.cn_number. See docs/erp/phase-a/numbering-audit.md (neither
 * column has any DB-level protection today) and
 * docs/erp/phase-a/numbering-data-profile.md (both tables confirmed empty in
 * the civicdemo development database at the time this migration was written -
 * verified, not assumed).
 *
 * invoices.invoice_number already has this protection since Phase 0 - not
 * touched here. Purchase-module tables (purchase_orders, purchase_bills,
 * purchase_vendor_credits) get the equivalent migration in
 * Modules/Purchase/Database/Migrations/, matching this app's convention of
 * keeping module-owned tables' migrations inside the module.
 *
 * Defensive, not just "profiled once and assumed safe forever": this
 * migration re-checks for duplicate (company_id, number) pairs at run time
 * and refuses to add the constraint if any are found, exactly the same
 * halt-before-mutating pattern used by Phase 0's
 * backfill_and_enforce_company_id_on_purchase_vendor_items_table migration -
 * so running this against a different, non-empty database (a real production
 * install, not just this development database) is still safe.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->guardNoDuplicates('orders', 'order_number');
        $this->guardNoDuplicates('credit_notes', 'cn_number');

        Schema::table('orders', function (Blueprint $table) {
            $table->unique(['company_id', 'order_number'], 'orders_company_id_order_number_unique');
        });

        Schema::table('credit_notes', function (Blueprint $table) {
            $table->unique(['company_id', 'cn_number'], 'credit_notes_company_id_cn_number_unique');
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropUnique('credit_notes_company_id_cn_number_unique');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique('orders_company_id_order_number_unique');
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
                '(customer/vendor data) is intentionally not included in this message. Resolve the ' .
                'duplicates manually (see docs/erp/phase-a/numbering-data-profile.md for the ' .
                'profiling queries), then re-run this migration.',
                $table,
                $column,
                $duplicates->count(),
                $column,
                $duplicates->pluck('company_id')->unique()->implode(', ')
            ));
        }
    }
};
