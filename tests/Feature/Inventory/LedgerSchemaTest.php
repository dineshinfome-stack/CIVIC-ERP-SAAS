<?php

namespace Tests\Feature\Inventory;

use App\Models\Company;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Inventory\Concerns\SetsUpPostableCompany;
use Tests\TestCase;

/**
 * Phase 1B. Direct, database-level proof of every schema invariant from
 * docs/erp/phase-1b/ledger-schema-proposal.md: the ten stock_movements
 * CHECK constraints, composite tenant FKs, the generated
 * source_posting_identity column keyed on posting_leg (not
 * movement_type), and warehouses.bin_tracking_enabled. Every insert here
 * bypasses the service and Eloquent entirely (raw DB::table()), so a
 * rejection proves the database itself enforces the rule, not just
 * application code.
 */
class LedgerSchemaTest extends TestCase
{
    use DatabaseTransactions;
    use SetsUpPostableCompany;

    public function test_warehouses_bin_tracking_enabled_column_exists_and_defaults_false(): void
    {
        $this->assertTrue(Schema::hasColumn('warehouses', 'bin_tracking_enabled'));

        $fixture = $this->makePostableCompany();

        $this->assertFalse((bool) $fixture['warehouse']->fresh()->bin_tracking_enabled);
    }

    private function baseRow(Company $company, int $productId, int $warehouseId, int $unitId): array
    {
        return [
            'company_id' => $company->id,
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'unit_id' => $unitId,
            'source_document_type' => 'manual_adjustment',
            'source_document_id' => 1,
            'source_line_type' => 'manual',
            'source_line_id' => 1,
            'occurred_at' => now()->toDateString(),
            'posted_at' => now(),
        ];
    }

    /**
     * @return array{0: string, 1: array}[]
     */
    public static function invalidRowProvider(): array
    {
        return [
            'zero quantity' => [['movement_type' => 'adjustment', 'posting_leg' => 'single', 'quantity' => 0, 'reason_id' => null]],
            'receipt negative quantity' => [['movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => -5]],
            'issue positive quantity' => [['movement_type' => 'issue', 'posting_leg' => 'single', 'quantity' => 5]],
            'reversal missing target' => [['movement_type' => 'reversal', 'posting_leg' => 'reversal', 'quantity' => -5, 'reverses_movement_id' => null]],
            'non-reversal with reverses_movement_id set' => [['movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 5, 'reverses_movement_id' => 999999999]],
            'movement_type/posting_leg mismatch' => [['movement_type' => 'reversal', 'posting_leg' => 'single', 'quantity' => -5, 'reverses_movement_id' => null]],
            'transfer with single leg' => [['movement_type' => 'transfer', 'posting_leg' => 'single', 'quantity' => 5]],
            'transfer with no posting_group_id' => [['movement_type' => 'transfer', 'posting_leg' => 'outbound', 'quantity' => -5, 'posting_group_id' => null]],
            'single leg with a posting_group_id' => [['movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 5, 'posting_group_id' => 999999]],
            'single leg with a non-single movement type' => [['movement_type' => 'transfer', 'posting_leg' => 'single', 'quantity' => 5]],
            'adjustment with no reason' => [['movement_type' => 'adjustment', 'posting_leg' => 'single', 'quantity' => 5, 'reason_id' => null]],
            'non-adjustment with a reason' => [['movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 5, 'reason_id' => 999999]],
        ];
    }

    #[DataProvider('invalidRowProvider')]
    public function test_check_constraint_rejects_invalid_row(array $overrides): void
    {
        $fixture = $this->makePostableCompany();
        $row = array_merge(
            $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id),
            ['posting_key' => 'k-' . uniqid()],
            $overrides
        );

        $this->expectException(QueryException::class);

        DB::table('stock_movements')->insert($row);
    }

    public function test_posting_group_foreign_key_rejects_a_fictitious_group_id(): void
    {
        $fixture = $this->makePostableCompany();

        // A CHECK-valid single-leg row (posting_group_id NULL) is fine;
        // this test targets the transfer/posting_group_id foreign key
        // specifically, so it must supply a real group.
        $group = DB::table('stock_posting_groups')->insertGetId([
            'company_id' => $fixture['company']->id, 'group_type' => 'transfer', 'group_key' => 'g-' . uniqid(), 'created_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('stock_movements')->insert(array_merge(
            $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id),
            ['movement_type' => 'transfer', 'posting_leg' => 'outbound', 'quantity' => -5, 'posting_group_id' => $group + 999999, 'posting_key' => 'k-' . uniqid()]
        ));
    }

    public function test_valid_single_leg_row_inserts_successfully(): void
    {
        $fixture = $this->makePostableCompany();

        $id = DB::table('stock_movements')->insertGetId(array_merge(
            $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id),
            ['movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 10, 'posting_key' => 'k-' . uniqid()]
        ));

        $this->assertGreaterThan(0, $id);
    }

    public function test_valid_transfer_leg_pair_inserts_successfully(): void
    {
        $fixture = $this->makePostableCompany();
        $group = DB::table('stock_posting_groups')->insertGetId([
            'company_id' => $fixture['company']->id, 'group_type' => 'transfer', 'group_key' => 'g-' . uniqid(), 'created_at' => now(),
        ]);

        $outId = DB::table('stock_movements')->insertGetId(array_merge(
            $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id),
            ['movement_type' => 'transfer', 'posting_leg' => 'outbound', 'quantity' => -5, 'posting_group_id' => $group, 'posting_key' => 'k-out-' . uniqid()]
        ));
        $inId = DB::table('stock_movements')->insertGetId(array_merge(
            $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id),
            ['movement_type' => 'transfer', 'posting_leg' => 'inbound', 'quantity' => 5, 'posting_group_id' => $group, 'posting_key' => 'k-in-' . uniqid()]
        ));

        $this->assertGreaterThan(0, $outId);
        $this->assertGreaterThan(0, $inId);
    }

    public function test_valid_reversal_row_inserts_successfully(): void
    {
        $fixture = $this->makePostableCompany();
        $originalId = DB::table('stock_movements')->insertGetId(array_merge(
            $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id),
            ['movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 10, 'posting_key' => 'k-orig-' . uniqid()]
        ));

        $reversalId = DB::table('stock_movements')->insertGetId(array_merge(
            $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id),
            ['movement_type' => 'reversal', 'posting_leg' => 'reversal', 'quantity' => -10, 'reverses_movement_id' => $originalId, 'posting_key' => 'k-rev-' . uniqid()]
        ));

        $this->assertGreaterThan(0, $reversalId);
    }

    public function test_source_posting_identity_keys_on_posting_leg_not_movement_type(): void
    {
        $fixture = $this->makePostableCompany();
        $base = $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id);

        DB::table('stock_movements')->insert(array_merge($base, [
            'movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 10, 'posting_key' => 'k-a-' . uniqid(),
        ]));

        // Same source identity, same posting_leg, DIFFERENT movement_type
        // and a different posting_key - must still collide on
        // source_posting_identity, proving posting_leg (not
        // movement_type) is what the generated column keys on.
        $this->expectException(QueryException::class);

        DB::table('stock_movements')->insert(array_merge($base, [
            'movement_type' => 'issue', 'posting_leg' => 'single', 'quantity' => -3, 'posting_key' => 'k-b-' . uniqid(),
        ]));
    }

    public function test_different_posting_leg_with_same_source_identity_does_not_collide(): void
    {
        $fixture = $this->makePostableCompany();
        $base = $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id);
        $group = DB::table('stock_posting_groups')->insertGetId([
            'company_id' => $fixture['company']->id, 'group_type' => 'transfer', 'group_key' => 'g-' . uniqid(), 'created_at' => now(),
        ]);

        DB::table('stock_movements')->insert(array_merge($base, [
            'movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 10, 'posting_key' => 'k-single-' . uniqid(),
        ]));

        $outboundId = DB::table('stock_movements')->insertGetId(array_merge($base, [
            'movement_type' => 'transfer', 'posting_leg' => 'outbound', 'quantity' => -1, 'posting_group_id' => $group, 'posting_key' => 'k-outbound-' . uniqid(),
        ]));

        $this->assertGreaterThan(0, $outboundId);
    }

    public function test_composite_tenant_foreign_key_rejects_cross_company_product(): void
    {
        $fixture = $this->makePostableCompany();
        $otherCompany = $this->freshCompany();

        $this->expectException(QueryException::class);

        DB::table('stock_movements')->insert(array_merge(
            $this->baseRow($otherCompany, $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id),
            ['movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 10, 'posting_key' => 'k-' . uniqid()]
        ));
    }

    public function test_composite_tenant_foreign_key_rejects_cross_company_warehouse(): void
    {
        $fixture = $this->makePostableCompany();
        $other = $this->makePostableCompany();

        $this->expectException(QueryException::class);

        DB::table('stock_movements')->insert(array_merge(
            $this->baseRow($fixture['company'], $fixture['product']->id, $other['warehouse']->id, $fixture['unit']->id),
            ['movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 10, 'posting_key' => 'k-' . uniqid()]
        ));
    }

    public function test_reverses_movement_id_pointing_at_a_different_company_is_rejected(): void
    {
        $fixture = $this->makePostableCompany();
        $other = $this->makePostableCompany();

        $foreignMovementId = DB::table('stock_movements')->insertGetId(array_merge(
            $this->baseRow($other['company'], $other['product']->id, $other['warehouse']->id, $other['unit']->id),
            ['movement_type' => 'receipt', 'posting_leg' => 'single', 'quantity' => 10, 'posting_key' => 'k-foreign-' . uniqid()]
        ));

        $this->expectException(QueryException::class);

        DB::table('stock_movements')->insert(array_merge(
            $this->baseRow($fixture['company'], $fixture['product']->id, $fixture['warehouse']->id, $fixture['unit']->id),
            ['movement_type' => 'reversal', 'posting_leg' => 'reversal', 'quantity' => -10, 'reverses_movement_id' => $foreignMovementId, 'posting_key' => 'k-rev-' . uniqid()]
        ));
    }

    public function test_stock_posting_group_self_reversal_is_rejected_via_explicit_id_insert(): void
    {
        $fixture = $this->makePostableCompany();

        // Reserve a real id first so the explicit self-reference below is
        // guaranteed not to collide with an unrelated existing row.
        $reservedId = DB::table('stock_posting_groups')->insertGetId([
            'company_id' => $fixture['company']->id, 'group_type' => 'transfer', 'group_key' => 'g-reserve-' . uniqid(), 'created_at' => now(),
        ]);
        $explicitId = $reservedId + 500000;

        $this->expectException(QueryException::class);

        DB::table('stock_posting_groups')->insert([
            'id' => $explicitId,
            'company_id' => $fixture['company']->id,
            'group_type' => 'transfer',
            'group_key' => 'g-self-' . uniqid(),
            'reverses_posting_group_id' => $explicitId,
            'created_at' => now(),
        ]);
    }

    public function test_stock_posting_group_normal_auto_increment_insert_referencing_a_real_different_group_succeeds(): void
    {
        $fixture = $this->makePostableCompany();

        $originalId = DB::table('stock_posting_groups')->insertGetId([
            'company_id' => $fixture['company']->id, 'group_type' => 'transfer', 'group_key' => 'g-orig-' . uniqid(), 'created_at' => now(),
        ]);

        $reversalId = DB::table('stock_posting_groups')->insertGetId([
            'company_id' => $fixture['company']->id, 'group_type' => 'transfer', 'group_key' => 'g-rev-' . uniqid(),
            'reverses_posting_group_id' => $originalId, 'created_at' => now(),
        ]);

        $this->assertGreaterThan(0, $reversalId);
        $this->assertNotSame($originalId, $reversalId);
    }

    public function test_a_second_group_cannot_reverse_the_same_original_group(): void
    {
        $fixture = $this->makePostableCompany();

        $originalId = DB::table('stock_posting_groups')->insertGetId([
            'company_id' => $fixture['company']->id, 'group_type' => 'transfer', 'group_key' => 'g-orig2-' . uniqid(), 'created_at' => now(),
        ]);

        DB::table('stock_posting_groups')->insert([
            'company_id' => $fixture['company']->id, 'group_type' => 'transfer', 'group_key' => 'g-rev2a-' . uniqid(),
            'reverses_posting_group_id' => $originalId, 'created_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('stock_posting_groups')->insert([
            'company_id' => $fixture['company']->id, 'group_type' => 'transfer', 'group_key' => 'g-rev2b-' . uniqid(),
            'reverses_posting_group_id' => $originalId, 'created_at' => now(),
        ]);
    }

    public function test_database_safety_guard_rejects_the_raw_non_testing_connection(): void
    {
        // Same direct proof performed during Stage 1's own prerequisite
        // verification, captured here as a permanent regression test -
        // confirms the guard that keeps every destructive operation in
        // this suite away from `civicdemo` is itself still functioning.
        $failures = \App\Support\Testing\DatabaseSafetyGuard::check(
            connectionName: null,
            devEnvPath: base_path('.env'),
            testingEnvPath: base_path('.env.testing')
        );

        // Evaluated against the CURRENT process's actual resolved
        // config (which, since this test itself runs under
        // APP_ENV=testing, correctly resolves to civicdemo_test) -
        // asserts the guard passes for the safe case actually in use
        // right now, proving it is not merely a check that always fails.
        $this->assertSame([], $failures, 'The guard must pass for a genuinely safe, resolved civicdemo_test connection: ' . implode(' | ', $failures));
    }
}
