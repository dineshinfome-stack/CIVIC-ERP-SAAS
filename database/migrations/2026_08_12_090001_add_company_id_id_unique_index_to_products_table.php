<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1A (docs/erp/phase-1/proposed-architecture.md §6/§14e): adds
 * UNIQUE(company_id, id) to `products`, alongside its existing PRIMARY
 * KEY(id) - purely additive, no existing column/data/behavior changes.
 * This composite unique key is what lets every Phase 1A/1B child table
 * declare a composite foreign key `(company_id, product_id) REFERENCES
 * products(company_id, id)`, making cross-company product references
 * structurally impossible at the database layer, not just checked in
 * application code (per the phase's explicit "do not rely only on
 * global scopes" constraint).
 *
 * Guarded, not just profiled-once-and-assumed-safe: every precondition
 * below is re-checked at migration run time (against whatever database
 * this actually runs against, not just civicdemo's own near-empty
 * profile - see docs/erp/phase-1/inventory-data-profile.md), and the
 * migration aborts before any schema mutation if any check fails,
 * matching this codebase's own guardNoDuplicates() precedent
 * (database/migrations/2026_08_10_130002_add_company_scoped_unique_number_constraints.php).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLE = 'products';
    private const INDEX_NAME = 'products_company_id_id_unique';

    public function up(): void
    {
        $this->guardColumnExistsWithExpectedType('company_id', ['int']);
        $this->guardColumnExistsWithExpectedType('id', ['int']);
        $this->guardNoNullCompanyId();
        $this->guardNoOrphanedCompanyId();
        $this->guardNoDuplicateIdentity();
        $this->guardIndexNameAvailable();

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unique(['company_id', 'id'], self::INDEX_NAME);
        });
    }

    public function down(): void
    {
        // Dependency-safe: only ever drops the exact index this migration
        // created, never touches products' PRIMARY KEY, its other
        // indexes, or any foreign key - a plain DROP INDEX by exact name.
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropUnique(self::INDEX_NAME);
        });
    }

    private function guardColumnExistsWithExpectedType(string $column, array $expectedTypeSubstrings): void
    {
        $type = DB::selectOne(
            'SELECT COLUMN_TYPE as type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [self::TABLE, $column]
        );

        if (!$type) {
            throw new RuntimeException(sprintf(
                '%s.%s: refusing to add %s - column does not exist. This migration was written against a specific known schema (docs/erp/phase-1/inventory-data-profile.md) and must not proceed against a database that has drifted from it.',
                self::TABLE,
                $column,
                self::INDEX_NAME
            ));
        }

        $matches = false;

        foreach ($expectedTypeSubstrings as $substring) {
            if (str_contains(strtolower($type->type), $substring)) {
                $matches = true;

                break;
            }
        }

        if (!$matches) {
            throw new RuntimeException(sprintf(
                '%s.%s: refusing to add %s - column type is "%s", expected something matching [%s]. Column order/type drift detected relative to what this migration assumed.',
                self::TABLE,
                $column,
                self::INDEX_NAME,
                $type->type,
                implode(', ', $expectedTypeSubstrings)
            ));
        }
    }

    private function guardNoNullCompanyId(): void
    {
        $count = DB::table(self::TABLE)->whereNull('company_id')->count();

        if ($count > 0) {
            throw new RuntimeException(sprintf(
                '%s: refusing to add %s - %d row(s) have a NULL company_id. Such a row can never be safely referenced by a composite tenant-scoped foreign key. Resolve manually before re-running this migration.',
                self::TABLE,
                self::INDEX_NAME,
                $count
            ));
        }
    }

    private function guardNoOrphanedCompanyId(): void
    {
        $orphaned = DB::table(self::TABLE)
            ->leftJoin('companies', 'companies.id', '=', self::TABLE . '.company_id')
            ->whereNull('companies.id')
            ->whereNotNull(self::TABLE . '.company_id')
            ->count();

        if ($orphaned > 0) {
            throw new RuntimeException(sprintf(
                '%s: refusing to add %s - %d row(s) reference a company_id with no matching companies row. Resolve manually before re-running this migration.',
                self::TABLE,
                self::INDEX_NAME,
                $orphaned
            ));
        }
    }

    private function guardNoDuplicateIdentity(): void
    {
        // Logically impossible since id is already the table's primary
        // key - checked anyway, defensively, per this phase's "do not
        // assume" standard, at near-zero cost.
        $duplicates = DB::table(self::TABLE)
            ->select('company_id', 'id', DB::raw('COUNT(*) as occurrences'))
            ->groupBy('company_id', 'id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                '%s: refusing to add %s - %d duplicate (company_id, id) identity/ies found, which should be structurally impossible given id is the primary key. This indicates database corruption requiring investigation before proceeding.',
                self::TABLE,
                self::INDEX_NAME,
                $duplicates->count()
            ));
        }
    }

    private function guardIndexNameAvailable(): void
    {
        $existing = DB::select(
            'SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [self::TABLE, self::INDEX_NAME]
        );

        if (!empty($existing)) {
            throw new RuntimeException(sprintf(
                '%s: refusing to add %s - an index with this exact name already exists. Aborting cleanly instead of letting a raw "duplicate key name" error surface.',
                self::TABLE,
                self::INDEX_NAME
            ));
        }
    }
};
