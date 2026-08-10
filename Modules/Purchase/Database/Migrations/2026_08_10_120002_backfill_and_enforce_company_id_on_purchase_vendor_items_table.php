<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 0 tenant-isolation fix (step 2 of 2): backfill purchase_vendor_items.company_id
 * from its one authoritative source - the parent purchase_vendor_credits row via
 * credit_id - then, only if every row backfilled successfully, enforce NOT NULL and
 * add the foreign key. See docs/erp/phase-0/tenant-isolation-audit.md, finding C1.
 *
 * Ambiguous rows (credit_id is null, or the parent vendor credit itself has a null
 * company_id) are never guessed at and never deleted. If any exist after the backfill
 * attempt, this migration throws before touching the column's nullability or adding
 * the foreign key, and reports only the numeric IDs of the affected rows - never
 * item names, amounts, or other row content - so re-running `php artisan migrate`
 * is always safe and this step is idempotent (a clean second run is a no-op).
 */
return new class extends Migration
{
    /**
     * MySQL implicitly commits any open transaction the moment a DDL statement
     * (ALTER TABLE, etc.) runs - so neither Laravel's own automatic per-migration
     * transaction nor a manual DB::transaction() around the Schema:: calls below
     * is meaningful here, and wrapping one around them actively breaks (Laravel's
     * later commit/rollback call fails with "There is no active transaction",
     * since MySQL already committed when the ALTER ran). The safety property this
     * migration needs - never enforcing NOT NULL/adding the FK on a table that
     * still has ambiguous rows - is provided by ordering (validate, then throw
     * *before* any Schema:: call) instead, not by a transaction.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        $this->backfillCompanyId();

        $ambiguousIds = $this->findAmbiguousRowIds();

        if ($ambiguousIds->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'purchase_vendor_items backfill halted: %d row(s) could not be safely assigned a ' .
                'company_id (credit_id is null, or the referenced purchase_vendor_credits row has no ' .
                'company_id of its own). Affected purchase_vendor_items.id values: [%s]. These rows were ' .
                'left untouched (not deleted, not guessed) - repair their credit_id/parent company_id ' .
                'manually, then re-run this migration. This step only runs its backfill UPDATE against ' .
                'rows still missing a company_id, so re-running it is always safe.',
                $ambiguousIds->count(),
                $ambiguousIds->implode(', ')
            ));
        }

        Schema::table('purchase_vendor_items', function (Blueprint $table) {
            $table->integer('company_id')->unsigned()->nullable(false)->change();
        });

        Schema::table('purchase_vendor_items', function (Blueprint $table) {
            $table->foreign('company_id', 'purchase_vendor_items_company_id_foreign')
                ->references('id')->on('companies')
                ->onDelete('cascade')->onUpdate('cascade');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_vendor_items', function (Blueprint $table) {
            $table->dropForeign('purchase_vendor_items_company_id_foreign');
        });

        Schema::table('purchase_vendor_items', function (Blueprint $table) {
            $table->integer('company_id')->unsigned()->nullable()->change();
        });

        // Deliberately does not null out the backfilled company_id values - the data
        // itself is correct and harmless to leave in place; only the constraints
        // (NOT NULL, foreign key) are reversed.
    }

    /**
     * Backfill company_id from the one authoritative parent relationship
     * (credit_id -> purchase_vendor_credits.company_id). Idempotent: only touches
     * rows where company_id is still null, so re-running this is always safe.
     */
    private function backfillCompanyId(): void
    {
        DB::statement('
            UPDATE purchase_vendor_items pvi
            INNER JOIN purchase_vendor_credits pvc ON pvc.id = pvi.credit_id
            SET pvi.company_id = pvc.company_id
            WHERE pvi.company_id IS NULL
              AND pvc.company_id IS NOT NULL
        ');
    }

    /**
     * Rows that still have no company_id after the backfill attempt - i.e. rows
     * this migration could not safely resolve. Never guessed, never deleted.
     */
    private function findAmbiguousRowIds(): \Illuminate\Support\Collection
    {
        return DB::table('purchase_vendor_items')
            ->whereNull('company_id')
            ->orderBy('id')
            ->pluck('id');
    }
};
