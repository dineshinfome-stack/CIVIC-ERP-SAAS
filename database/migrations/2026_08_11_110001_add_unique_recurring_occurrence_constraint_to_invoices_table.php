<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md): protects
 * against the exact overlap the task named explicitly - manual "generate
 * now" (RecurringInvoiceController::store()'s immediate_invoice flag) and
 * scheduled generation (AutoCreateRecurringInvoices) both independently
 * decide "issue_date is today and no invoice exists yet for this profile"
 * with no shared lock between them (they run in different requests/
 * processes entirely), so a recurring profile created on the same day its
 * first occurrence is due could get invoiced by both. The same command run
 * twice concurrently (two scheduler workers, or a retried scheduler job)
 * has the identical race for any occurrence date, not just the first.
 *
 * The stable business key Task 5 asked for is company + recurring profile
 * + occurrence: invoice_recurring_id + issue_date IS that occurrence
 * (issue_date is the calendar date this specific occurrence represents,
 * set identically by both the manual and scheduled code paths for the
 * same occurrence). MySQL unique indexes allow unlimited NULLs, so normal,
 * non-recurring invoices (invoice_recurring_id IS NULL) are entirely
 * unaffected - only two invoices for the SAME profile's SAME occurrence
 * date is rejected, never a later, legitimate occurrence (a different
 * issue_date always gets its own row).
 *
 * Profiled against the real civicdemo database before writing this
 * migration (read-only): 0 invoices have a non-null invoice_recurring_id
 * at all - no duplicates exist, safe to apply.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->guardNoDuplicates();

        Schema::table('invoices', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->unique(['company_id', 'invoice_recurring_id', 'issue_date'], 'invoices_recurring_occurrence_unique');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->dropUnique('invoices_recurring_occurrence_unique');
        });
    }

    private function guardNoDuplicates(): void
    {
        $duplicates = DB::table('invoices')
            ->select('company_id', 'invoice_recurring_id', 'issue_date', DB::raw('COUNT(*) as occurrences'))
            ->whereNotNull('invoice_recurring_id')
            ->groupBy('company_id', 'invoice_recurring_id', 'issue_date')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'invoices.(company_id, invoice_recurring_id, issue_date): refusing to add a unique constraint - ' .
                '%d combination(s) already have more than one invoice. Resolve the duplicates manually before ' .
                're-running this migration.',
                $duplicates->count()
            ));
        }
    }
};
