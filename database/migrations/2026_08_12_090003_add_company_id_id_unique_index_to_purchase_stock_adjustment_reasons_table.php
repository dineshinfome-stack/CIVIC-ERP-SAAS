<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1A (docs/erp/phase-1/proposed-architecture.md §6/§14e): adds
 * UNIQUE(company_id, id) to `purchase_stock_adjustment_reasons` - see
 * the products migration (2026_08_12_090001) for the full rationale;
 * identical guard pattern, independently checked and independently
 * abortable for this table. This table is pre-existing (owned by the
 * Purchase module today), but this migration lives under
 * database/migrations/ rather than Modules/Purchase/Database/Migrations/
 * because it exists for Phase 1A's own tenant-coherence needs
 * (stock_movements.reason_id's future composite FK, Phase 1B), not
 * because of any change to Purchase's own behavior.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLE = 'purchase_stock_adjustment_reasons';
    private const INDEX_NAME = 'purchase_stock_adjustment_reasons_company_id_id_unique';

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
                '%s.%s: refusing to add %s - column does not exist.',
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
                '%s.%s: refusing to add %s - column type is "%s", expected something matching [%s].',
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
                '%s: refusing to add %s - %d row(s) have a NULL company_id.',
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
                '%s: refusing to add %s - %d row(s) reference a company_id with no matching companies row.',
                self::TABLE,
                self::INDEX_NAME,
                $orphaned
            ));
        }
    }

    private function guardNoDuplicateIdentity(): void
    {
        $duplicates = DB::table(self::TABLE)
            ->select('company_id', 'id', DB::raw('COUNT(*) as occurrences'))
            ->groupBy('company_id', 'id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                '%s: refusing to add %s - %d duplicate (company_id, id) identity/ies found.',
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
                '%s: refusing to add %s - an index with this exact name already exists.',
                self::TABLE,
                self::INDEX_NAME
            ));
        }
    }
};
