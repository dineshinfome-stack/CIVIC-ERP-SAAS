<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A Task 4 item 7 (docs/erp/phase-a/posting-audit.md), revised per
 * Task 4 remediation review point 1: database-enforced protection against
 * more than one invoice being created for the same estimate -
 * PublicUrlController::estimateAccept() and EstimateController::accept()
 * both read-then-write (`Invoice::where('estimate_id', ...)->first()` in
 * EstimateController's case; PublicUrlController didn't even have that
 * much) with no lock before creating the invoice, so two concurrent
 * acceptances of the same public link (or a double-click) could both pass
 * and create two invoices for one estimate.
 *
 * Company-scoped: as with invoices.order_id (migration 2026_08_10_140001),
 * estimate_id is already globally unique per estimate (one shared
 * auto-increment sequence across all companies), but the approved
 * requirement is to scope explicitly by company_id rather than rely on that
 * as an implicit substitute - both for defense-in-depth and for
 * consistency with every other posting-safety constraint in this phase.
 * invoices.company_id is populated unconditionally in
 * InvoiceObserver::creating().
 *
 * Profiled against the real civicdemo database before writing this migration
 * (read-only): 0 invoices have a non-null estimate_id at all - no duplicates
 * exist, safe to apply. MySQL unique indexes allow unlimited NULLs, so
 * invoices never created from an estimate (estimate_id IS NULL) are
 * unaffected.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->guardNoDuplicates();

        Schema::table('invoices', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->unique(['company_id', 'estimate_id'], 'invoices_company_id_estimate_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->dropUnique('invoices_company_id_estimate_id_unique');
        });
    }

    private function guardNoDuplicates(): void
    {
        $duplicates = DB::table('invoices')
            ->select('company_id', 'estimate_id', DB::raw('COUNT(*) as occurrences'))
            ->whereNotNull('estimate_id')
            ->groupBy('company_id', 'estimate_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'invoices.(company_id, estimate_id): refusing to add a unique constraint - %d combination(s) ' .
                'already have more than one invoice. Resolve the duplicates manually before re-running this ' .
                'migration.',
                $duplicates->count()
            ));
        }
    }
};
