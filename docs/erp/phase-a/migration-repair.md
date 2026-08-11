# Phase A Task 2 — Migration Repair: `migrate:fresh` Failure

**Status: current, superseded only on one operational detail.** The root-cause fix and its verification below remain accurate and unchanged. One detail is superseded: at the time this document was written, `civicdemo_test` recovery after a `migrate:fresh` reproduction used a manual `mysqldump` **from** `civicdemo` (see "Proof 4"). As of Task 6, the supported recovery method is the guarded `php artisan test-db:rebuild --seed` command (`docs/erp/phase-a/test-environment.md` §4, §7) — it rebuilds from migrations + seeders directly, gated by `App\Support\Testing\DatabaseSafetyGuard` and a MySQL-client preflight, and no longer depends on `civicdemo` having a copy-able state to dump from. The `mysqldump`-from-`civicdemo` approach described below was a one-time, ad hoc recovery step for this specific investigation, not a general-purpose mechanism — it was never wrong, just superseded by a better-guarded tool that didn't exist yet at the time.

## Summary

`php artisan migrate:fresh` failed on `2023_01_11_080325_create_super_admin_paystack_subscription_tables_table` with:

```
LogicException: The [Illuminate\Database\Eloquent\Model::bootIfNotBooted] method may not be
called on model [App\Models\SuperAdmin\OfflineInvoice] while it is being booted.
```

**An earlier pass of this fix (before this document was written) misdiagnosed the root cause** as a `parent::booted()`/`parent::boot()` typo and "fixed" that typo in three models. Re-testing with the fix applied **reproduced the exact same failure**, proving that diagnosis wrong (or at least incomplete). This document captures the real investigation: the full stack trace, the actual mechanism (confirmed by reading Laravel's own framework source and empirically reproducing it in isolation), the correct fix, and the verification proving it.

## Environment safety

All commands in this investigation ran against `civicdemo_test` only, confirmed before every destructive command via `config('database.connections.mysql.database')` (resolves through `.env.testing`/`APP_ENV=testing`, never `.env`). `civicdemo` (the development database) was never targeted by any destructive command in this task — verified at the end (see "Proof 4" below). Configuration cache was cleared (`php artisan config:clear`) before each destructive run so the resolved environment/database name reflected the current code, not a stale cache.

## Reproduction: the complete original exception and stack trace

Captured via `DB_DATABASE=civicdemo_test APP_ENV=testing php artisan migrate:fresh --force -vvv`, full trace (not just the top-line message):

```
In Model.php line 336:
[LogicException]
The [Illuminate\Database\Eloquent\Model::bootIfNotBooted] method may not be called on model [App\Models\SuperAdmin\
OfflineInvoice] while it is being booted.

Exception trace:
  at Illuminate\Database\Eloquent\Model.php:336
 Illuminate\Database\Eloquent\Model->bootIfNotBooted() at Model.php:336
 Illuminate\Database\Eloquent\Model->__construct() at Model.php:318
 Illuminate\Database\Eloquent\Concerns\HasEvents.php:76
 Illuminate\Database\Eloquent\Model::observe() at HasEvents.php:79 (via registerObserver)
 App\Models\SuperAdmin\OfflineInvoice::boot() at OfflineInvoice.php:73
 Illuminate\Database\Eloquent\Model->bootIfNotBooted() at Model.php:344
 Illuminate\Database\Eloquent\Model->__construct() at Model.php:318
 Illuminate\Database\Eloquent\Model::query() at Model.php:1839
 Illuminate\Database\Eloquent\Model::all() at Model.php:837
 [migration]->globalInvoices() at 2023_01_11_080325_create_super_admin_paystack_subscription_tables_table.php:387
 [migration]->up() at 2023_01_11_080325_create_super_admin_paystack_subscription_tables_table.php:220
 Illuminate\Database\Migrations\Migrator->runMethod() ...
 ... (standard Migrator/MigrateCommand/FreshCommand/Symfony Console frames)
```

**First genuine application frame**: `App\Models\SuperAdmin\OfflineInvoice::boot()` at `OfflineInvoice.php:73` (the `static::observe(OfflineInvoiceObserver::class);` call). **Migration involved**: `database/migrations/2023_01_11_080325_create_super_admin_paystack_subscription_tables_table.php`, specifically its `globalInvoices()` helper (line 387: `OfflineInvoice::all()`), called from `up()` (line 220).

## Root cause (confirmed against Laravel's own framework source, then reproduced empirically in isolation)

Reading `vendor/laravel/framework/src/Illuminate/Database/Eloquent/Model.php:332-349`:

```php
protected function bootIfNotBooted()
{
    if (! isset(static::$booted[static::class])) {
        if (isset(static::$booting[static::class])) {
            throw new LogicException(...);   // <- the exact exception thrown
        }
        static::$booting[static::class] = true;
        $this->fireModelEvent('booting', false);
        static::booting();
        static::boot();                       // <- OfflineInvoice::boot() runs HERE
        static::$booted[static::class] = true; // <- only set AFTER boot() returns
        unset(static::$booting[static::class]);
        static::booted();
    }
}
```

And `HasEvents.php:74-81` (Laravel's own implementation of `Model::observe()`):

```php
public static function observe($classes)
{
    $instance = new static;   // <- constructs a NEW instance of the CALLING class
    foreach (Arr::wrap($classes) as $class) {
        $instance->registerObserver($class);
    }
}
```

**The mechanism**: `OfflineInvoice::boot()` calls `static::observe(OfflineInvoiceObserver::class)`. Laravel's own `observe()` does `new static` — since `static::` resolves via late static binding to `OfflineInvoice` (the class `boot()` is currently running for), this constructs a **second `OfflineInvoice` instance**. That construction calls `bootIfNotBooted()` again for the same class — but `static::$booted[OfflineInvoice::class]` is not yet set (still executing line `static::boot()`, which hasn't returned) and `static::$booting[OfflineInvoice::class]` **is** set (set just before `boot()` was called) — so the guard at the top of `bootIfNotBooted()` fires, throwing the exact exception observed.

**This is a general defect, not specific to `OfflineInvoice` or to this migration**: any model that calls `static::observe(SomeObserver::class)` from inside its own overridden `boot()` method will hit this exact recursive failure the first time that model is constructed in a process, regardless of what triggers that first construction. Confirmed empirically:

```
php artisan tinker --execute="new App\Models\SuperAdmin\ClientPayment();"
→ LogicException: The [...bootIfNotBooted] method may not be called on model
  [App\Models\SuperAdmin\ClientPayment] while it is being booted.
```

`ClientPayment` was constructed **alone**, with no migration running at all, proving the failure is intrinsic to the self-observing-`boot()` pattern itself, not to this migration or to `OfflineInvoice` specifically.

## Why the earlier `parent::booted()` → `parent::boot()` fix didn't work

That fix addressed a real but separate issue (an overridden `boot()` that called `parent::booted()` instead of `parent::boot()` — a hook, not the actual boot-chain entrypoint — silently skipping `bootTraits()`). It did not touch the `static::observe()` call or the recursion it causes, so the actual failure was untouched. This is exactly why re-running `migrate:fresh` with that fix applied reproduced the identical error — correctly interpreted at the time as proof the hypothesis was wrong, per this project's rule to never claim a fix works without empirical proof.

## Why this app's own established convention avoids the bug entirely

`App\Providers\EventServiceProvider` already has a `protected $observers = [...]` array registering **60+** other models' observers (`Invoice::class => [InvoiceObserver::class]`, `Payment::class => [PaymentObserver::class]`, etc.) — none of them via `static::observe()` inside the model's own `boot()`. Registering there means `Model::observe()`'s `new static` call happens from **outside** that model's boot cycle entirely (the service provider runs once, calling `SomeModel::observe(...)` before `SomeModel` has ever been constructed) — so the nested construction it triggers is a clean, non-recursive first boot, not a re-entrant one.

`OfflineInvoice`, `ClientPayment` (`App\Models\SuperAdmin`), and `SupportTicketReply` were the only three models in the codebase using the self-observing-`boot()` pattern instead of this convention (confirmed via `grep -rln "static::observe(" app/Models/`, cross-checked against `EventServiceProvider`'s `$observers` array — none of the three appeared there).

## The fix

1. **Removed** `static::observe(...)` from all three models' `boot()` methods (`app/Models/SuperAdmin/OfflineInvoice.php`, `ClientPayment.php`, `SupportTicketReply.php`). `ClientPayment` and `SupportTicketReply` had no other reason to override `boot()`, so their overrides were removed entirely; `OfflineInvoice::boot()` still exists (and still calls `parent::boot()`) because it also registers a global scope (`static::addGlobalScope(new CompanyScope)`), which does not construct a new instance and is not part of this recursion.
2. **Registered** all three in `App\Providers\EventServiceProvider::$observers`, matching the app's own established convention exactly:
   ```php
   OfflineInvoice::class => [OfflineInvoiceObserver::class],
   ClientPayment::class => [InvoicePaymentReceivedObserver::class],
   SupportTicketReply::class => [SupportTicketReplyObserver::class],
   ```
3. **The `parent::booted()` → `parent::boot()` correction from the earlier pass was kept**, per this task's own instruction not to discard it without justification — it remains independently valid: `boot()` must call `parent::boot()` (not `parent::booted()`) to run `bootTraits()`, which matters in its own right (e.g. `SupportTicketReply`'s `SoftDeletes` trait registration) even though it was never the cause of this specific failure. Covered by `SuperAdminObserverRegistrationTest` alongside the actual fix.

### Why this is forward-compatible and guarded for both fresh and upgraded installations

The fix removes the recursion trigger unconditionally — it does not depend on migration order, database contents, or install history. `EventServiceProvider::$observers` registration runs on every request/command boot, identically for a brand-new `migrate:fresh` install and an existing, already-migrated installation running ordinary `php artisan migrate`. No data migration, backfill, or schema change was needed or made.

## Verification

**Proof 1 — `migrate:fresh` succeeds on `civicdemo_test`:**
```
DB_DATABASE=civicdemo_test APP_ENV=testing php artisan migrate:fresh --force
→ exit code 0, all migrations DONE, zero FAIL
DB_DATABASE=civicdemo_test APP_ENV=testing php artisan migrate:status
→ 636 migrations, all "Ran", zero pending
```

**Proof 2 — normal upgrade path remains valid, and rollback behavior works** (tested directly against the specific migration, not the full 636-migration chain):
```
DB_DATABASE=civicdemo_test APP_ENV=testing php artisan migrate:rollback \
  --path=database/migrations/2023_01_11_080325_create_super_admin_paystack_subscription_tables_table.php --force
→ this migration's down() ran (dropped paystack_subscriptions), migrations table shows it Pending again;
  no other table was affected (table count before/after: 512 either way; the "Migration not found" lines
  for every other file are Laravel skipping migrations outside the given --path, not errors)

DB_DATABASE=civicdemo_test APP_ENV=testing php artisan migrate --force
→ 2023_01_11_080325_create_super_admin_paystack_subscription_tables_table ... DONE
  (the exact "existing upgraded installation, running ordinary migrate" scenario)

DB_DATABASE=civicdemo_test APP_ENV=testing php artisan migrate:status
→ zero pending again
```

**Proof 3 — the actual behavior the models' observers provide still fires**, not just that construction no longer throws: `tests/Feature/SuperAdminObserverRegistrationTest.php` (4 tests) asserts each model constructs successfully *and* that its event dispatcher genuinely has the correct observer class attached as a listener (`Model::getEventDispatcher()->hasListeners(...)`) — proving the `EventServiceProvider` registration actually wired up, not merely that construction happens not to crash for an unrelated reason.

**Proof 4 — `civicdemo` (development database) migration state is unchanged:**
```
php artisan migrate:status   (no DB_DATABASE override → resolves to civicdemo)
→ zero pending; 2023_01_11_080325_create_super_admin_paystack_subscription_tables_table shows "Ran" (batch [1])
```
No command in this task ever targeted `civicdemo` destructively. `civicdemo_test` itself was, after the `migrate:fresh` reproduction wiped its seeded data, rebuilt via `mysqldump` **from** `civicdemo` (read-only against `civicdemo`) — the same method used to originally create it at the end of Phase 0 — restoring the seeded `admin@example.com` user and all other fixture data the rest of the Phase A/Phase 0 test suite depends on.

**Full regression run after the fix** (`civicdemo_test`, rebuilt): 27 tests, 62 assertions, all passing — the complete Phase A numbering/retry suite plus the pre-existing Phase 0 tenant-isolation and credit-note-transaction-safety tests, plus the 4 new `SuperAdminObserverRegistrationTest` tests.

## Files changed

- `app/Models/SuperAdmin/OfflineInvoice.php` — removed `static::observe(...)`, removed now-unused `OfflineInvoiceObserver` import, kept `parent::boot()` and `addGlobalScope()`.
- `app/Models/SuperAdmin/ClientPayment.php` — removed the `boot()` override entirely (had no other purpose).
- `app/Models/SuperAdmin/SupportTicketReply.php` — removed the `boot()` override entirely (had no other purpose).
- `app/Providers/EventServiceProvider.php` — added `OfflineInvoice`, `ClientPayment`, `SupportTicketReply` and their observers to `$observers`, matching the existing convention.
- `tests/Feature/SuperAdminObserverRegistrationTest.php` — new, proves the fix.

## Remaining risk / scope note

This fix addresses the specific `migrate:fresh` failure and the general self-observing-`boot()` defect class for the three models found to use it. It does not audit every other model's `boot()` method for unrelated issues (out of scope for Task 2), and does not change any other behavior of `OfflineInvoiceObserver`, `InvoicePaymentReceivedObserver`, or `SupportTicketReplyObserver` themselves — only *when* and *how* they get attached.
