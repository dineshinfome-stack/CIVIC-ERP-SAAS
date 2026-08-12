# Phase 1B — Immutability Design

> **IMPLEMENTATION STATUS: IMPLEMENTED**, at `app/Models/StockMovement.php`/`StockPostingGroup.php` (Layers 1–2), the `090010`/`090011` migrations (Layer 3), the RESTRICT FKs throughout every migration (Layer 4), and `tests/Support/LedgerMaintenanceMode.php` (the bypass). One correction to Layer 1's own mechanism was made during implementation, described below; every other layer matches this design exactly, verified via `tests/Feature/Inventory/LedgerImmutabilityTest.php` (10 tests, both Eloquent-level and direct-SQL-level, plus the bypass working and correctly reverting).
>
> **Layer 1 correction**: this document's own illustrative pseudocode showed overriding the public `update()`/`delete()` methods directly. That is insufficient — Eloquent's `Model::save()` calls `performUpdate()` directly and never routes through the public `update()` method, so `$movement->note = 'x'; $movement->save();` would have slipped through completely unprotected, a real gap found and closed during implementation, not merely a stylistic choice. The actual implementation uses Eloquent's `updating`/`deleting` model events instead (registered in each model's `booted()`), which fire for *both* `->update([...])` and `->attribute = $x; ->save();` uniformly, as well as `->delete()`. The bypass check (`maintenanceModeActive()`, querying the same `@stock_movements_maintenance_mode` session variable the trigger layer gates on) lives inside these same event listeners. Confirmed by a dedicated test proving the `->attribute = $x; ->save();` path specifically (`test_eloquent_attribute_mutation_then_save_is_rejected`).
>
> A second, unrelated bug was found and fixed while wiring these event listeners: both `StockMovement` and `StockPostingGroup` use the `HasCompany` trait, which defines its own `booted()` method to register `CompanyScope`. Since PHP gives a class's own method priority over a trait's method of the same name (not a merge), each model's own `booted()` override — needed for the `updating`/`deleting` listeners — was silently *replacing* `HasCompany`'s tenant-scope registration entirely, not adding to it. Fixed by explicitly calling `static::addGlobalScope(new CompanyScope())` inside each model's own `booted()` alongside the immutability listeners.

`stock_movements` and `stock_posting_groups` rows, once inserted, must never be updated or deleted by any code path, ever — a correction is always a new reversal row, never an edit. Four independent layers, none of which alone is sufficient (a layer that could be bypassed by skipping the ORM, or by a future developer forgetting a convention, is not real enforcement) — explicitly not relying on model events alone, since direct SQL must also be blocked.

## Layer 1 — Eloquent-level rejection

```php
final class StockMovement extends Model
{
    protected $guarded = ['id'];   // no mass-assignment shortcut around the posting service
    public $timestamps = false;    // posted_at is the only timestamp; see ledger-schema-proposal.md

    public function update(array $attributes = [], array $options = []): bool
    {
        if ($this->exists) {
            throw new LedgerMovementImmutableException('stock_movements rows cannot be updated.');
        }

        return parent::update($attributes, $options);
    }

    public function delete(): bool|null
    {
        throw new LedgerMovementImmutableException('stock_movements rows cannot be deleted.');
    }
}
```

`StockPostingGroup` gets the identical treatment. Neither model class exposes any other method that could mutate a persisted row (no `touch()` override needed — `$timestamps = false` already makes `touch()` a no-op; explicitly re-verified by a dedicated test, not just assumed from the flag). This layer is fast, gives a clean typed exception to application code, and is the first line of defense — but by itself it only protects code that goes through Eloquent. It's also the layer with a legitimate, documented bypass need (see "Sanctioned bypass" below), since Eloquent's own `update()`/`delete()` would otherwise block even the test-teardown/reconciliation code paths that must occasionally need it.

## Layer 2 — No mutating method on the posting service

`InventoryPostingService`'s public surface (see `posting-service-proposal.md`) has no `updateMovement()`, no `deleteMovement()`, no `correctMovement()` — the only way to alter the ledger's recorded history is `reverse()`, which creates a new row and never touches the original. This is a design-level guarantee (there is nothing to call), not a runtime check, and costs nothing at execution time — but it only constrains code that goes through this one service, so it's necessary and not sufficient on its own either.

## Layer 3 — Database triggers (blocks direct SQL, bypassing the ORM entirely)

The layer that actually closes the gap Layers 1–2 leave open: a raw `DB::table('stock_movements')->update(...)` or `DB::statement('UPDATE stock_movements ...')`, or any tool/script/future developer that queries the database directly, is stopped at the database itself.

```sql
CREATE TRIGGER trg_stock_movements_no_update
BEFORE UPDATE ON stock_movements
FOR EACH ROW
BEGIN
    IF @stock_movements_maintenance_mode IS NULL OR @stock_movements_maintenance_mode <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements rows are immutable - update rejected';
    END IF;
END;

CREATE TRIGGER trg_stock_movements_no_delete
BEFORE DELETE ON stock_movements
FOR EACH ROW
BEGIN
    IF @stock_movements_maintenance_mode IS NULL OR @stock_movements_maintenance_mode <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements rows are immutable - delete rejected';
    END IF;
END;
```

Identical pair for `stock_posting_groups` (`trg_stock_posting_groups_no_update`/`_no_delete`), gated by the same session variable — one bypass switch covers both tables, since they're immutable for the same reason and always maintained together. This applies uniformly to every row regardless of *why* it was inserted — an original transfer leg, a standalone reversal, or one of the two compensating legs `reverseTransferGroup()` creates (see `posting-service-proposal.md`) are all ordinary `INSERT`s from the trigger's point of view; nothing about the new `posting_leg` column or the new `reverses_posting_group_id` relationship changes anything in this layer, since both are still just column values on an otherwise-identically-protected row.

`@stock_movements_maintenance_mode` is a **MariaDB user-defined session variable** — scoped to one connection only, never persisted, never visible to any other concurrent connection. Setting it in one PHP process's PDO connection has zero effect on any other request, test process, or connection pool member. This is what makes the bypass safe to expose at all: it can never be "left on" globally, and a connection that ends (or is returned to a pool without an explicit reset) reverts to unset — the fail-safe default is always "immutable."

`DB::unprepared()` is used to create these (a single compound `CREATE TRIGGER ... BEGIN ... END` statement, sent as one PDO `exec()` call — no `DELIMITER` change needed, since PDO doesn't split on semicolons the way the `mysql` CLI client does; this matches the existing raw-SQL pattern already used for Phase 1A's CHECK constraints). The migration that creates these triggers runs after the `stock_movements`/`stock_posting_groups` tables themselves exist, in the same migration file as each table's `CREATE TABLE` (see `migration-plan.md`).

**`DROP TABLE` and `migrate:fresh` are unaffected.** Row-level `BEFORE UPDATE`/`BEFORE DELETE` triggers fire only for `UPDATE`/`DELETE` *statements* — `DROP TABLE` (and `TRUNCATE`, though nothing in this design ever truncates these tables) removes the table and every row without executing per-row logic at all. `migrate:fresh` drops every table and recreates it from migrations; the triggers themselves are dropped along with their table and recreated by the same migration on the next run. No special handling is needed, and no failure mode exists here — confirmed as standard, documented MySQL/MariaDB trigger behavior, not something this design needs to work around.

## Layer 4 — RESTRICT foreign keys

Already specified in `ledger-schema-proposal.md`: every FK into or out of `stock_movements`/`stock_posting_groups` is `RESTRICT`. This isn't primarily an immutability layer (Layers 1 and 3 already stop row mutation directly) — it's what prevents a movement's *context* from being pulled out from under it: a company, product, warehouse, bin, unit, or reason referenced by any movement can never be deleted while that movement exists, so a historical row can never end up pointing at nothing.

## How the sanctioned bypass works, and why it doesn't weaken production immutability

There is exactly **one** way to legitimately set `@stock_movements_maintenance_mode = 1`: a dedicated test-support helper, `Tests\Support\LedgerMaintenanceMode` (mirroring `App\Support\Testing\DatabaseSafetyGuard`'s own calling convention), whose only public method is:

```php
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
```

- **Gated by `DatabaseSafetyGuard::ensureSafeToDestroy()` first, every time, with no way to skip it.** If the resolved connection isn't a recognizably disposable `_test`-suffixed database (never `civicdemo`), this throws before the session variable is ever set — exactly the same gate every other destructive test operation in this codebase already passes through.
- **Application code never calls this helper.** It lives under `tests/Support/`, not `app/`, so it isn't even autoloadable from production request handling without an explicit, unusual `require` — the same structural separation this codebase already uses for `tests/Support/*_process.php`.
- **Always reset in a `finally` block**, so even a failing assertion inside the callback leaves the connection's bypass flag cleared before the next statement on that connection.
- **Scoped to one connection.** A test process that opens its own connection (the real multi-process concurrency tests, per `test-plan.md`) never implicitly grants itself or any sibling process the bypass — each process must call `withBypass()` on its own connection if it specifically needs to delete/update a row it created, and most test cleanup doesn't need to at all (see below).

### The four scenarios named in the Stage 1 instruction

- **Test teardown (`DatabaseTransactions`-wrapped tests)**: never needs the bypass. A row inserted and then rolled back via transaction `ROLLBACK` was never committed — `ROLLBACK` is not a `DELETE` statement and never fires a `BEFORE DELETE` trigger. The overwhelming majority of Phase 1B's own tests (everything except real multi-process concurrency tests) fall into this category and need zero special handling.
- **Guarded fresh rebuild (`test-db:rebuild`/`migrate:fresh`)**: never needs the bypass either, per the `DROP TABLE` behavior explained under Layer 3 above.
- **Concurrency cleanup**: the one real case that needs it. Each `tests/Support/*_process.php` child process commits for real (its own connection, its own transaction, genuinely persisted) — cleaning up those fixture rows in the parent test's `tearDown()` requires a real `DELETE`. `tearDown()` calls `LedgerMaintenanceMode::withBypass(fn () => StockMovement::withoutGlobalScopes()->where(...)->delete())` (still going through Eloquent's `delete()`, which Layer 1 would otherwise block — the bypass has to clear both the trigger and the model-level guard; `StockMovement::update()`/`delete()`'s own override should check the same session variable via a raw `SELECT @stock_movements_maintenance_mode` before throwing, so one bypass mechanism covers both layers rather than needing two separately-triggered escape hatches).
- **Deliberate operational reconciliation**: never needs the bypass, and must never use it. The reconciliation and rebuild-position commands (`operations-plan.md`) only ever read `stock_movements` and write `stock_positions`/`stock_bin_positions` — neither of which carries any trigger. If a future operator ever believes they need to edit ledger history, that is by design not a supported operation in this codebase; the correct action is always a `reverse()` call through the posting service, which requires no bypass at all because it only ever inserts.

**Net effect on production**: `@stock_movements_maintenance_mode` is never set by anything reachable from a real HTTP request, a real console command intended for operational use, or any code under `app/`. The bypass exists exclusively for test infrastructure, is gated by the same guard that already protects `civicdemo` from every other destructive test operation, and cannot be invoked without that gate passing first. Production immutability is exactly as absolute after this design as production immutability described in Layers 1, 3, and 4 — nothing about the bypass's existence changes what a real request or a real operator command can do.
