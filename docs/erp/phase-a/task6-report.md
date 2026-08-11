# Phase A Task 6 — Guarded Disposable Test Database and Repeatable Test Infrastructure: Final Report

Branch: `feature/erp-phase-a-posting-safety`. No commit, push, merge, or PR was made — all changes are working-tree only, per the engagement's standing rules. `civicdemo` was never targeted by a destructive command — verified with a before/after fingerprint (§9). **Task 7 has not been started, per instruction.**

Full setup/operational reference: `docs/erp/phase-a/test-environment.md`. This report covers what was built, what was tested, and the exact results.

---

## 1. Guard implementation

`App\Support\Testing\DatabaseSafetyGuard` (`app/Support/Testing/DatabaseSafetyGuard.php`) is the single, shared safety gate. It performs pure config/environment inspection — it never opens a database connection itself, so it is fast, side-effect-free, and safe to call unconditionally before anything destructive.

`DatabaseSafetyGuard::check(?string $connectionName, ?string $devEnvPath, ?string $testingEnvPath): array` returns every failing reason (not just the first); `ensureSafeToDestroy()` throws `App\Support\Testing\UnsafeTestDatabaseException` (carrying all reasons) if any check fails. The two optional path parameters exist purely for testability (pointing the "compare against the real `.env`" and "detect stale `.env.testing`" checks at temporary fixture files instead of the real ones) — production call sites never pass them.

Checks performed, all required by this task:
1. Raw `APP_ENV` environment variable is `testing`.
2. Laravel's resolved application environment is also `testing`.
3. Resolved connection name is in an explicit allow-list (`['mysql']`).
4. Resolved database name is not blank.
5. Resolved database name is not `civicdemo` (case-insensitive).
6. Resolved database name ends with `_test`.
7. Resolved database name does not match this repository's own `.env` `DB_DATABASE` (a general "not the real dev/staging database" check, independent of the literal string `civicdemo`).
8. Resolved database host is in an explicit local-only allow-list (`['127.0.0.1', 'localhost']`).
9. Resolved database name matches what `.env.testing` actually says on disk (stale-`config:cache` detection).

## 2. Rejected database cases (and the one accepted case)

Proven by `tests/Feature/DatabaseSafetyGuardTest.php`, 11 tests:

| Case | Test | Result |
|---|---|---|
| `civicdemo` | `test_it_rejects_the_real_civicdemo_database` | Rejected |
| Blank database name | `test_it_rejects_a_blank_database_name` | Rejected |
| Non-testing environment | `test_it_rejects_a_non_testing_environment` | Rejected |
| Database without `_test` suffix | `test_it_rejects_a_database_without_the_test_suffix` | Rejected |
| Unapproved host | `test_it_rejects_an_unapproved_host` | Rejected |
| Unapproved connection name | `test_it_rejects_an_unapproved_connection_name` | Rejected |
| Database matching the real `.env` | `test_it_rejects_a_database_matching_the_real_env_file` | Rejected (and proven NOT to false-positive on a merely-similar name) |
| Stale cached config vs. `.env.testing` on disk | `test_it_rejects_stale_cached_configuration_that_disagrees_with_env_testing_on_disk` | Rejected |
| **Approved `civicdemo_test`/`localhost`** | `test_it_accepts_the_approved_civicdemo_test_configuration`, `test_ensure_safe_to_destroy_does_not_throw_for_the_approved_configuration` | **Accepted** |
| All failures reported together | `test_ensure_safe_to_destroy_throws_with_every_failing_reason` | Confirmed (≥2 reasons in one exception) |

Result: **11/11 passing.**

## 3. Test-environment configuration

- `.env.testing.example` (new, tracked, no secrets — placeholder `DB_USERNAME`/`DB_PASSWORD`, blank `APP_KEY`) mirrors the real `.env.testing`'s structure.
- `.env.testing` itself: confirmed already git-ignored (`.gitignore` line 11), unchanged.
- `phpunit.xml`: confirmed to need no changes — `<server name="APP_ENV" value="testing"/>` already correctly forces the testing environment for every PHPUnit run; the guard's own re-read of `.env.testing`/`.env` on disk is what closes the "don't rely on phpunit.xml alone" requirement, not a phpunit.xml change.
- `tests/CreatesApplication.php` (the trait `Tests\TestCase` uses to boot the app): now calls `DatabaseSafetyGuard::ensureSafeToDestroy()` immediately after the application boots, before any test's own `setUp()` — including before `RefreshDatabase`/`DatabaseTransactions`, both of which hook in later.
- All 10 `tests/Support/*.php` child-process scripts: their individual ad-hoc `preg_match('/_test$/', ...)` checks replaced with a call to the same shared guard.
- `app/Console/Commands/RebuildTestDatabase.php` (new, `php artisan test-db:rebuild {--seed}`): the one supported way to run `migrate:fresh` in this repository — guard first, MySQL-client preflight second, `migrate:fresh` only if both pass.

## 4. MySQL client preflight

`App\Support\Testing\MysqlClientPreflight` (`app/Support/Testing/MysqlClientPreflight.php`):
- `isAvailable()` / `resolvePath()`: uses `Symfony\Component\Process\ExecutableFinder` to look for `mysql`/`mysql.exe` on `PATH` — no assumptions about install location, no automatic PATH modification.
- `schemaDumpExists()`: confirms `database/schema/mysql-schema.dump` is present (it is — a real, tracked, schema-only file; verified by inspection that all 627 `INSERT` statements in it target `migrations`, none touch application data).
- `missingClientMessage()`: a clear, actionable error naming *why* the client is needed, common install-location hints, and the exact command to fix it.

`RebuildTestDatabase::handle()` checks `MysqlClientPreflight` **before** calling `migrate:fresh` — confirmed empirically, not just by code inspection:

```
$ APP_ENV=testing php artisan test-db:rebuild --seed        # mysql NOT on PATH
Running database safety guard...
Safety guard passed.
Checking for the mysql CLI client...
[error message with actionable fix]
$ echo $?
1
```

`civicdemo_test` table count: **516 before, 516 after** this failed attempt — `migrate:fresh` never ran, nothing was dropped. Then, with `mysql` correctly on `PATH`:

```
$ PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php artisan test-db:rebuild --seed
...
Database [civicdemo_test] rebuilt successfully and seeded.
$ echo $?
0
```

Automated tests (`tests/Feature/RebuildTestDatabaseCommandTest.php`, 5 tests): the preflight correctly reports its own availability, the schema dump is detected, the missing-client message names `mysql`/`PATH`/`test-db:rebuild`, the command is registered with a `--seed` option, and — directly exercising the missing-client condition itself (scoping `PATH` down to exclude any `mysql` location, then restoring it) — the preflight correctly flips to reporting unavailable and back. **5/5 passing.**

## 5. Legacy-test corrections

**`MobileAppDownloadSettingsTest`**: `RefreshDatabase` → `DatabaseTransactions`. The table under test is a genuine migration-time singleton (`2026_04_15_100000_create_mobile_app_download_settings_table.php` inserts its one row directly in `up()`) — no schema rebuild is needed per test, only per suite-run (which the one bootstrapping `migrate:fresh --seed` already provides). No assertion was weakened; the same 4 tests, same exact expected values, now isolated per-test via a rolled-back transaction instead of a full (and, critically, unseeded) database refresh.

**`ExampleTest`**: investigated rather than assumed. `GET /` under test conditions returns HTTP **325** (a real, intentional, custom status this application defines — `resources/views/errors/325.blade.php` exists specifically for it), not 200 and not a redirect. Root cause traced to `Modules\Subdomain\Http\Middleware\SubdomainCheck`: it compares the request host (`'localhost'`, Laravel's test-client default) against `getDomain()` (falls back to the literal `'worksuite-saas.test'` when no `$_SERVER['SERVER_NAME']`/`config('app.main_domain_name')` is set — true under a plain HTTP test); a mismatch routes to `SubdomainCheck::companyNotFound()`. This is the multi-tenant subdomain gate working exactly as designed for an unrecognized host, not a bug. Rewrote the test to assert this real, intentional behavior (status 325, both `signup`/`forgot-company` recovery headers present) instead of a Laravel-scaffold assumption this application never actually satisfies for a bare `GET /`.

Both fixes were independently reproducible in isolation *before* the fix (confirmed via standalone `--filter` runs) and remain independently correct *after* — neither depends on the other test file, nor on execution order, nor on any filter/exclusion.

## 6. Fresh migration and seed results

```
$ PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M artisan test-db:rebuild --seed
```

Run twice during this session (once mid-session, once as part of final verification). Both times: guard passed, MySQL-client preflight passed, `migrate:fresh` completed with no errors, all seeders (`ContractTypeTableSeeder`, `ContractTableSeeder`, `LeadsTableSeeder`, `MessageSeeder`, `ShiftSeeder`, `AttendanceTableSeeder`, `AppreciationSeeder`, `EmployeePermissionSeeder`, and others) completed with no errors, exit code 0.

## 7. Full-suite results

**Command:**
```
PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit
```
(No `--filter`, no exclusions — the complete `tests/Unit` + `tests/Feature` suite.)

**Test database:** `civicdemo_test` (MariaDB 10.4.32, `localhost:3306`).

| Run | Tests | Assertions | Failures | Errors | Warnings | Skipped | Incomplete |
|---|---|---|---|---|---|---|---|
| 1st (before rebuild) | 201 | 517 | 0 | 0 | 0 | 0 | 0 |
| **Rebuild** (`test-db:rebuild --seed`) | — | — | — | — | — | — | — |
| 2nd (after fresh rebuild, repeat run) | 201 | 517 | 0 | 0 | 0 | 0 | 0 |

**Identical results both times** — this is the objective-2 proof that the complete suite is reproducible from a clean disposable database, not just "currently green because of accumulated state." Up from 178 (the last Task-5-era count, which still excluded the two legacy files via `--filter`) — the 23-test increase is exactly: the two previously-excluded legacy files (7 tests) no longer need exclusion, plus this task's own new tests (`DatabaseSafetyGuardTest` 11, `RebuildTestDatabaseCommandTest` 5).

## 8. Concurrency results

```
PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit --filter='ConcurrencyTest'
```

**11/11 passing**, 49 assertions — every real multi-process concurrency test in the repository (`InvoiceCreationConcurrencyTest`, `RecurringInvoiceConcurrencyTest`, `VendorCreditApplicationConcurrencyTest`, `MakePaymentTraitConcurrencyTest`, `DocumentNumberServiceConcurrencyTest`, `OrderCompletionConcurrencyTest`, `EstimateAcceptanceConcurrencyTest`, `PurchaseStockAdjustmentConcurrencyTest`, and others), each spawning real, separate OS child processes via `tests/Support/*.php`. Every one of those child-process scripts now runs through `DatabaseSafetyGuard::ensureSafeToDestroy()` (§3) before touching the database — confirmed structurally (the guard call is unconditional and first in every script) and empirically (all 11 tests passed against `civicdemo_test`; none could have passed against a wrong database, since the guard would have aborted the child process outright).

## 9. Development-database integrity verification

Fingerprint taken (read-only, no destructive command) **before** this session's verification work, and again **after**:

```sql
SELECT
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='civicdemo') AS table_count,
  (SELECT COUNT(*) FROM companies) AS companies,
  (SELECT COUNT(*) FROM users) AS users,
  (SELECT COUNT(*) FROM invoices) AS invoices,
  (SELECT COUNT(*) FROM payments) AS payments,
  (SELECT SUM(table_rows) FROM information_schema.tables WHERE table_schema='civicdemo') AS approx_total_rows,
  (SELECT MAX(update_time) FROM information_schema.tables WHERE table_schema='civicdemo') AS last_update_time;
```

| Field | Before | After |
|---|---|---|
| `table_count` | 515 | 515 |
| `companies` | 1 | 1 |
| `users` | 3 | 3 |
| `invoices` | 0 | 0 |
| `payments` | 0 | 0 |
| `approx_total_rows` | 4833 | 4833 |
| `last_update_time` | `2026-08-11 05:00:41` | `2026-08-11 05:00:41` |

**Identical in every field, including `last_update_time` down to the second** — the strongest available signal that literally no write of any kind touched `civicdemo` during this entire task, not just that row counts happen to match.

**No tracked SQL dumps or fixture copies containing development data**: `git ls-files` shows exactly one dump-shaped file, `database/schema/mysql-schema.dump` — a pre-existing, legitimate Laravel schema-dump artifact (structure only; confirmed all 627 `INSERT` statements target the `migrations` bookkeeping table, none touch application/business data). No other `.sql`/dump/backup files are tracked.

**`git diff --check`**: clean (exit 0; only pre-existing line-ending/CRLF conversion warnings, unrelated to content, same as every prior task in this engagement).

## 10. Changed-file list

**Guard and preflight infrastructure**
- `app/Support/Testing/DatabaseSafetyGuard.php` (new)
- `app/Support/Testing/UnsafeTestDatabaseException.php` (new)
- `app/Support/Testing/MysqlClientPreflight.php` (new)
- `app/Console/Commands/RebuildTestDatabase.php` (new)

**Wiring**
- `tests/CreatesApplication.php` (guard call added)
- `tests/Support/accept_estimate_process.php`, `allocate_number_process.php`, `apply_vendor_credit_process.php`, `complete_order_process.php`, `create_duplicate_invoice_process.php`, `create_invoice_process.php`, `deliver_purchase_order_process.php`, `generate_recurring_invoice_process.php`, `make_payment_process.php`, `nested_allocate_process.php` (all 10: ad-hoc `preg_match` check replaced with the shared guard)

**Legacy-test corrections**
- `tests/Feature/ExampleTest.php` (rewritten: tests the real 325 subdomain gate)
- `tests/Feature/MobileAppDownloadSettingsTest.php` (`RefreshDatabase` → `DatabaseTransactions`)

**Test-environment configuration**
- `.env.testing.example` (new)

**Tests**
- `tests/Feature/DatabaseSafetyGuardTest.php` (new, 11 tests)
- `tests/Feature/RebuildTestDatabaseCommandTest.php` (new, 5 tests)

**Docs**
- `docs/erp/phase-a/test-environment.md` (new)
- `docs/erp/phase-a/baseline.md` (Task 6 update appended)
- `docs/erp/phase-a/task6-report.md` (this report)

*(All other files shown as modified/untracked in `git status` are Task 0–5 deliverables from earlier in this engagement, unchanged in this segment.)*

## 11. Remaining limitations

- **The guard's connection-name allow-list is a single entry (`['mysql']`)** — accurate for this repository today (one real connection, used by both environments), but if a genuinely separate "testing" connection is ever added to `config/database.php`, the allow-list must be updated alongside it; it will not auto-discover a new safe connection.
- **The host allow-list (`127.0.0.1`, `localhost`) is local-only by design** — this repository has no CI environment (confirmed: no `.github/workflows/` directory, matching the Phase 0/Phase A baseline) and no remote test database in scope. If a future CI runner or remote test database is introduced, its host must be deliberately added to the allow-list, not silently accepted.
- **`MysqlClientPreflight` checks for the client's presence, not its version or compatibility** with the specific MariaDB/MySQL server version in use — a `mysql` binary that resolves on `PATH` but is incompatible with the server would still pass this preflight and fail later, with a less clear error. Not observed in this engagement (the bundled XAMPP client matches the bundled server), but worth naming.
- **`test-db:rebuild` does not itself verify the seeded fixtures are complete** (e.g., that the specific admin user email most Feature tests key off actually exists) — it trusts the seeders to do their job correctly, matching this repository's existing seeding architecture; a seeder-level regression would only surface as downstream test failures, not a preflight-level error.
- **No CI pipeline exists to enforce any of this automatically on every push** — unchanged from the Phase 0/Phase A baseline (§ "CI configuration: None"); this task makes local reproducibility real and guarded, not automated on a schedule or on commit.

---

Per your instruction, **Task 7 has not been started.** Awaiting your review of these results before proceeding.
