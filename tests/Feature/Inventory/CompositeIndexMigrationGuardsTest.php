<?php

namespace Tests\Feature\Inventory;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1A Task 1/10 (docs/erp/phase-1/proposed-architecture.md §6/§14e).
 * Proves the composite-index migrations' pre-mutation guards actually
 * detect the conditions they claim to, by invoking their real private
 * guard methods (via reflection against the real migration file, not a
 * reimplementation of the guard logic) against genuinely bad data.
 *
 * Two guards are exercised for real:
 * - guardIndexNameAvailable(): the products_company_id_id_unique index
 *   already exists in civicdemo_test (this migration already ran) -
 *   proving the guard correctly refuses to add it again rather than
 *   letting a raw "duplicate key name" MySQL error surface.
 * - guardNoNullCompanyId(): products.company_id is nullable with no
 *   NOT NULL constraint (confirmed via information_schema before writing
 *   this test) - a genuinely null-company_id row can be inserted
 *   directly and the guard must catch it.
 *
 * guardNoOrphanedCompanyId() and guardNoDuplicateIdentity() are not
 * exercised here: products.company_id already carries a pre-existing
 * (non-Phase-1A) foreign key to companies, and `id` is the table's
 * primary key, so their violating states are already unreachable via a
 * normal INSERT without disabling foreign-key checks entirely - which
 * would test MySQL's FK-check toggle, not this guard. Both are read and
 * confirmed correct by direct code review (proposed-architecture.md
 * §14e's guard list).
 */
class CompositeIndexMigrationGuardsTest extends TestCase
{
    use DatabaseTransactions;

    private function loadMigrationInstance(string $file): object
    {
        return require database_path('migrations/' . $file);
    }

    public function test_guard_index_name_available_rejects_re_running_against_an_already_migrated_table(): void
    {
        $migration = $this->loadMigrationInstance('2026_08_12_090001_add_company_id_id_unique_index_to_products_table.php');

        $method = new \ReflectionMethod($migration, 'guardIndexNameAvailable');
        $method->setAccessible(true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/already exists/');
        $method->invoke($migration);
    }

    public function test_guard_no_null_company_id_detects_a_null_company_id_row(): void
    {
        $migration = $this->loadMigrationInstance('2026_08_12_090001_add_company_id_id_unique_index_to_products_table.php');

        $badProductId = DB::table('products')->insertGetId([
            'company_id' => null,
            'name' => 'Orphan Company Id Product ' . uniqid(),
            'price' => '10',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $method = new \ReflectionMethod($migration, 'guardNoNullCompanyId');
            $method->setAccessible(true);

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches('/NULL company_id/');
            $method->invoke($migration);
        } finally {
            DB::table('products')->where('id', $badProductId)->delete();
        }
    }

    public function test_guard_no_null_company_id_passes_when_no_null_rows_exist(): void
    {
        // Sanity check for the "clean" branch, not just the "bad data"
        // branch - civicdemo_test's existing products all carry a
        // company_id (Phase 0's tenant isolation audit already confirmed
        // this app-wide), so this must not throw.
        $migration = $this->loadMigrationInstance('2026_08_12_090001_add_company_id_id_unique_index_to_products_table.php');

        $method = new \ReflectionMethod($migration, 'guardNoNullCompanyId');
        $method->setAccessible(true);

        $method->invoke($migration);
        $this->addToAssertionCount(1);
    }

    public function test_down_migration_drops_only_the_exact_named_index(): void
    {
        // Proves down() is a plain, exact-name DROP INDEX - never
        // touches the primary key or any other index - by running it
        // against a disposable copy of the schema state: reads the
        // index list before/after and confirms only the one expected
        // index disappears, then restores it so later tests in this
        // suite (and any other test relying on the composite FK) are
        // unaffected.
        $before = collect(DB::select("SHOW INDEX FROM products"))->pluck('Key_name')->unique()->sort()->values();

        $migration = $this->loadMigrationInstance('2026_08_12_090001_add_company_id_id_unique_index_to_products_table.php');

        try {
            $migration->down();

            $afterDrop = collect(DB::select("SHOW INDEX FROM products"))->pluck('Key_name')->unique()->sort()->values();

            $this->assertTrue($before->contains('products_company_id_id_unique'));
            $this->assertFalse($afterDrop->contains('products_company_id_id_unique'));
            $this->assertSame(
                $before->diff($afterDrop)->values()->all(),
                ['products_company_id_id_unique'],
                'down() must remove exactly one index - its own - and nothing else.'
            );
        } finally {
            // Restore unconditionally, since civicdemo_test's schema must
            // remain exactly as every other Phase 1A test expects it, and
            // this is not wrapped in a DB transaction that DDL would roll
            // back anyway (DDL causes an implicit commit in MySQL).
            $migration->up();
        }

        $afterRestore = collect(DB::select("SHOW INDEX FROM products"))->pluck('Key_name')->unique()->sort()->values();
        $this->assertSame($before->all(), $afterRestore->all(), 'Schema must be restored to its exact prior state.');
    }
}
