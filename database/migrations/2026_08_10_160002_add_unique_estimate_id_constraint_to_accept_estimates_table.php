<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A Task 4 item 7 (docs/erp/phase-a/posting-audit.md), revised per
 * Task 4 remediation review point 1: database-enforced protection against
 * the same estimate being accepted (signed) twice -
 * PublicUrlController::estimateAccept() and EstimateController::accept()
 * both check `$estimate->sign` (the accept_estimates row, if any) before
 * writing a new AcceptEstimate row, with no lock, so two concurrent
 * submissions of the same public acceptance link could both pass that check.
 *
 * Company-scoped: accept_estimates.company_id is populated unconditionally
 * by AcceptEstimateObserver::creating() (`$model->company_id =
 * $model->estimate->company_id;`, always derived from the parent estimate,
 * never left to the caller). As with the invoices constraints in this same
 * remediation pass, estimate_id is already globally unique per estimate,
 * but the approved requirement is to scope explicitly by company_id rather
 * than rely on that as an implicit substitute.
 *
 * Profiled against the real civicdemo database before writing this
 * migration (read-only): accept_estimates has 0 rows at all - no duplicates
 * exist, safe to apply.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $this->guardNoDuplicates();

        Schema::table('accept_estimates', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->unique(['company_id', 'estimate_id'], 'accept_estimates_company_id_estimate_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('accept_estimates', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->dropUnique('accept_estimates_company_id_estimate_id_unique');
        });
    }

    private function guardNoDuplicates(): void
    {
        $duplicates = DB::table('accept_estimates')
            ->select('company_id', 'estimate_id', DB::raw('COUNT(*) as occurrences'))
            ->whereNotNull('estimate_id')
            ->groupBy('company_id', 'estimate_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'accept_estimates.(company_id, estimate_id): refusing to add a unique constraint - %d ' .
                'combination(s) already have more than one acceptance row. Resolve the duplicates manually before ' .
                're-running this migration.',
                $duplicates->count()
            ));
        }
    }
};
