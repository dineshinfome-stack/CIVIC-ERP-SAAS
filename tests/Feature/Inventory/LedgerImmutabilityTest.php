<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\Inventory\LedgerMovementImmutableException;
use App\Models\StockMovement;
use App\Models\StockPostingGroup;
use App\Support\Testing\UnsafeTestDatabaseException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Inventory\Concerns\SetsUpPostableCompany;
use Tests\Support\LedgerMaintenanceMode;
use Tests\TestCase;

/**
 * Phase 1B (docs/erp/phase-1b/immutability-design.md). Proves all four
 * layers independently: Eloquent update()/save()/delete() rejection
 * (including the specific `->attr = x; ->save();` gap found and fixed
 * during implementation, not just `->update([...])`), direct-SQL
 * trigger rejection bypassing Eloquent entirely, and the sanctioned
 * `LedgerMaintenanceMode` bypass working correctly and reverting
 * afterward.
 */
class LedgerImmutabilityTest extends TestCase
{
    use DatabaseTransactions;
    use SetsUpPostableCompany;

    private function insertMovement(array $fixture): StockMovement
    {
        return StockMovement::create([
            'company_id' => $fixture['company']->id,
            'movement_type' => StockMovement::TYPE_RECEIPT,
            'posting_leg' => StockMovement::LEG_SINGLE,
            'product_id' => $fixture['product']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'unit_id' => $fixture['unit']->id,
            'quantity' => '10.0000',
            'source_document_type' => 'manual_adjustment',
            'source_document_id' => 1,
            'source_line_type' => 'manual',
            'source_line_id' => 1,
            'posting_key' => 'imm-' . uniqid(),
            'occurred_at' => now()->toDateString(),
        ]);
    }

    public function test_eloquent_update_array_form_is_rejected(): void
    {
        $movement = $this->insertMovement($this->makePostableCompany());

        $this->expectException(LedgerMovementImmutableException::class);
        $movement->update(['note' => 'hacked']);
    }

    public function test_eloquent_attribute_mutation_then_save_is_rejected(): void
    {
        // The specific gap found during implementation: Eloquent's
        // save() calls performUpdate() directly, never the public
        // update() method - overriding only update() would have left
        // this path unprotected.
        $movement = $this->insertMovement($this->makePostableCompany());

        $this->expectException(LedgerMovementImmutableException::class);
        $movement->note = 'hacked';
        $movement->save();
    }

    public function test_eloquent_delete_is_rejected(): void
    {
        $movement = $this->insertMovement($this->makePostableCompany());

        $this->expectException(LedgerMovementImmutableException::class);
        $movement->delete();
    }

    public function test_touch_is_a_verified_no_op(): void
    {
        $movement = $this->insertMovement($this->makePostableCompany());
        // posted_at is DB-defaulted (useCurrent()) - refresh() to read
        // the actual assigned value before comparing, rather than the
        // still-null in-memory attribute from before the insert.
        $movement->refresh();
        $before = (string) $movement->posted_at;

        $result = $movement->touch();
        $movement->refresh();

        $this->assertFalse($result);
        $this->assertSame($before, (string) $movement->posted_at);
    }

    public function test_direct_sql_update_bypassing_eloquent_is_rejected_by_the_trigger(): void
    {
        $movement = $this->insertMovement($this->makePostableCompany());

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/immutable - update rejected/');
        DB::statement('UPDATE stock_movements SET note = ? WHERE id = ?', ['hacked', $movement->id]);
    }

    public function test_direct_sql_delete_bypassing_eloquent_is_rejected_by_the_trigger(): void
    {
        $movement = $this->insertMovement($this->makePostableCompany());

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/immutable - delete rejected/');
        DB::statement('DELETE FROM stock_movements WHERE id = ?', [$movement->id]);
    }

    public function test_stock_posting_group_update_is_rejected_both_ways(): void
    {
        $fixture = $this->makePostableCompany();
        $group = StockPostingGroup::create([
            'company_id' => $fixture['company']->id,
            'group_type' => StockPostingGroup::GROUP_TYPE_TRANSFER,
            'group_key' => 'imm-g-' . uniqid(),
        ]);

        try {
            $group->group_key = 'changed';
            $group->save();
            $this->fail('Expected LedgerMovementImmutableException.');
        } catch (LedgerMovementImmutableException) {
            // expected
        }

        $this->expectException(QueryException::class);
        DB::statement('UPDATE stock_posting_groups SET group_key = ? WHERE id = ?', ['changed-raw', $group->id]);
    }

    public function test_bypass_allows_a_real_update_and_delete(): void
    {
        $movement = $this->insertMovement($this->makePostableCompany());

        LedgerMaintenanceMode::withBypass(function () use ($movement) {
            $movement->note = 'legitimate maintenance edit';
            $movement->save();
        });

        $this->assertSame('legitimate maintenance edit', $movement->fresh()->note);

        LedgerMaintenanceMode::withBypass(function () use ($movement) {
            $movement->delete();
        });

        $this->assertNull(StockMovement::withoutGlobalScopes()->find($movement->id));
    }

    public function test_bypass_reverts_after_use_even_when_the_callback_throws(): void
    {
        $movement = $this->insertMovement($this->makePostableCompany());

        try {
            LedgerMaintenanceMode::withBypass(function () {
                throw new \RuntimeException('deliberate failure inside bypass callback');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('deliberate failure inside bypass callback', $e->getMessage());
        }

        // The finally block must have reset the session variable even
        // though the callback threw - a direct update must be rejected
        // again immediately afterward.
        $this->expectException(QueryException::class);
        DB::statement('UPDATE stock_movements SET note = ? WHERE id = ?', ['should-be-rejected', $movement->id]);
    }

    public function test_bypass_itself_refuses_to_run_against_a_simulated_unsafe_connection(): void
    {
        // Same config-override technique DatabaseSafetyGuardTest already
        // uses to prove every other destructive-operation gate in this
        // codebase - simulates the resolved connection looking like the
        // real civicdemo database (a config value, not an actual second
        // connection) and confirms LedgerMaintenanceMode::withBypass()
        // itself refuses to even set the session variable, since it
        // calls DatabaseSafetyGuard::ensureSafeToDestroy() first, always.
        $original = config('database.connections.mysql');
        config(['database.connections.mysql' => array_merge($original, ['database' => 'civicdemo'])]);

        $bypassRan = false;
        $caught = null;

        try {
            LedgerMaintenanceMode::withBypass(function () use (&$bypassRan) {
                $bypassRan = true;
            });
        } catch (UnsafeTestDatabaseException $e) {
            $caught = $e;
        } finally {
            config(['database.connections.mysql' => $original]);
        }

        $this->assertNotNull($caught, 'Expected UnsafeTestDatabaseException to be thrown.');
        $this->assertFalse($bypassRan, 'The bypass callback must never run when the resolved connection looks unsafe.');
    }
}
