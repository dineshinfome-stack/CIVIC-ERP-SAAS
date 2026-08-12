<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1B (docs/erp/phase-1b/ledger-schema-proposal.md §0, revision
 * round 3). Replaces the derived, unlocked "does this warehouse have any
 * active bin" existence query with an explicit, stored, lockable fact:
 * `bin_tracking_enabled`. Read by InventoryPostingService directly off
 * the same `warehouses` row already locked in its own fixed lock order
 * (docs/erp/phase-1b/posting-service-proposal.md "Bin requirement") - no
 * new lock, no new staleness window.
 *
 * Safe upgrade default: every existing warehouse row (Phase 1A fixtures,
 * any real civicdemo row) gets `false` from the column's own DEFAULT -
 * never inferred `true` merely because active bins already exist.
 *
 * Purely additive `ALTER TABLE ADD COLUMN` - this is the one migration in
 * the Phase 1B set that alters a pre-existing table rather than creating
 * a new one, so it runs first, before any ledger table whose own design
 * (and the posting service's own validation) depends on this column
 * already existing.
 */
return new class extends Migration
{
    // ALTER TABLE is DDL and auto-commits in MySQL/MariaDB regardless of
    // any surrounding transaction, matching the same declaration already
    // used by Phase 1A's composite-index migrations.
    public $withinTransaction = false;

    private const TABLE = 'warehouses';
    private const COLUMN = 'bin_tracking_enabled';

    public function up(): void
    {
        if (Schema::hasColumn(self::TABLE, self::COLUMN)) {
            throw new RuntimeException(sprintf(
                '%s.%s: refusing to add this column - it already exists. This indicates unknown schema drift (a prior partial run, a manual change, or an already-applied equivalent migration) and must be investigated before proceeding, not silently accepted.',
                self::TABLE,
                self::COLUMN
            ));
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->boolean(self::COLUMN)->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn(self::COLUMN);
        });
    }
};
