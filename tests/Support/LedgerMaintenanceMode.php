<?php

namespace Tests\Support;

use App\Support\Testing\DatabaseSafetyGuard;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1B (docs/erp/phase-1b/immutability-design.md "How the sanctioned
 * bypass works"). The one legitimate way to set
 * `@stock_movements_maintenance_mode = 1`, which both the database
 * trigger layer (see the 090010/090011 migrations) and the Eloquent-level
 * guard (StockMovement::maintenanceModeActive() /
 * StockPostingGroup::maintenanceModeActive()) check before rejecting an
 * update/delete against the ledger tables - one bypass switch covers
 * both layers, never two separately-triggered escape hatches.
 *
 * Gated by DatabaseSafetyGuard::ensureSafeToDestroy() first, every time,
 * with no way to skip it - if the resolved connection isn't a
 * recognizably disposable `_test`-suffixed database (never `civicdemo`),
 * this throws before the session variable is ever touched.
 *
 * Lives under tests/Support/, not app/ - not even autoloadable from
 * production request handling without an explicit, unusual `require`.
 * Application code never calls this class.
 *
 * Always reset in a `finally` block, so even a failing assertion inside
 * the callback leaves the connection's bypass flag cleared before the
 * next statement on that connection. Scoped to one connection - a real
 * multi-process concurrency test's child process must call this on its
 * own connection if it specifically needs to delete/update a row it
 * created; most test cleanup (anything relying on transaction ROLLBACK)
 * never needs it at all.
 */
class LedgerMaintenanceMode
{
    /**
     * @template TReturn
     * @param \Closure(): TReturn $callback
     * @return TReturn
     */
    public static function withBypass(\Closure $callback): mixed
    {
        DatabaseSafetyGuard::ensureSafeToDestroy();

        DB::statement('SET @stock_movements_maintenance_mode = 1');

        try {
            return $callback();
        } finally {
            DB::statement('SET @stock_movements_maintenance_mode = 0');
        }
    }
}
