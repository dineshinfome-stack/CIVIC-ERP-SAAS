# Phase A Task 6 — Guarded Disposable Test Database and Repeatable Test Infrastructure

Branch: `feature/erp-phase-a-posting-safety`. This document is the complete, standalone reference for setting up, rebuilding, running, and recovering this repository's test environment. Full results and rationale: `docs/erp/phase-a/task6-report.md`.

## 1. Prerequisites

| Requirement | Version confirmed in this engagement | Notes |
|---|---|---|
| PHP CLI | 8.3.33 (ZTS) | `php -v` |
| Laravel Framework | 13.24.0 | `php artisan --version` |
| MySQL/MariaDB server | MariaDB 10.4.32 | Local XAMPP install, `localhost:3306` |
| MySQL/MariaDB **client** (`mysql`/`mysql.exe`) | Bundled with the same XAMPP install | Required specifically for `migrate:fresh` (§4) — see §5 |
| Composer dependencies installed | — | `composer install` (already done if you're reading this from a working checkout) |

## 2. The `.env.testing` file

`.env.testing` is git-ignored (`.gitignore` already lists it, `.env.testing.local`, and `.env.*.local`) and must never be committed — it can contain real local credentials.

A committed, secret-free template exists at **`.env.testing.example`**. To set up a fresh checkout:

```bash
cp .env.testing.example .env.testing
# then edit DB_USERNAME / DB_PASSWORD for your local MySQL/MariaDB user
```

The only fields that matter for test isolation are:

```
APP_ENV=testing
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=civicdemo_test    # MUST end in _test, MUST NOT be "civicdemo"
DB_USERNAME=<your local user>
DB_PASSWORD=<your local password>
```

`APP_KEY` can be left blank and generated locally (`php artisan key:generate --env=testing`) or copied from your own `.env` — it has no bearing on test-database safety.

## 3. Database safety guard

**`App\Support\Testing\DatabaseSafetyGuard`** (`app/Support/Testing/DatabaseSafetyGuard.php`) is the single, shared gate every destructive test-database operation in this repository passes through before it is allowed to run. It never relies on `.env.testing`/`phpunit.xml` alone — every check re-inspects the raw environment and re-reads the actual `.env`/`.env.testing` files on disk, independent of whatever Laravel's `config()` currently holds (specifically to catch a stale `config:cache`).

**Checks performed** (`DatabaseSafetyGuard::check()`, all of them, not just the first failure):

1. The raw `APP_ENV` environment variable is `testing`.
2. Laravel's own resolved application environment is also `testing` (a mismatch against #1 is itself flagged — a sign of stale cached config).
3. The resolved database connection name is in an explicit allow-list (`['mysql']` — this repository only ever configures one real connection, used by both the disposable test database and the real development database; the *name* isn't the discriminator, the *database* is, which is why the remaining checks matter).
4. The resolved database name is not blank.
5. The resolved database name is not `civicdemo` (case-insensitive).
6. The resolved database name ends with `_test`.
7. The resolved database name does not match this repository's own `.env` `DB_DATABASE` value (an independent, general-purpose check that the test database isn't accidentally aliased to *whatever* the real development database happens to be named — not just the literal string `civicdemo`).
8. The resolved database host is in an explicit allow-list (`['127.0.0.1', 'localhost']` — a disposable test database must be local, never a remote/shared server).
9. The resolved database name matches what `.env.testing` on disk actually says (`response_expires_at`-style staleness check — if these disagree, a cached config file is overriding `.env.testing`).

**Where it's wired in** (every one of these calls `DatabaseSafetyGuard::ensureSafeToDestroy()` and refuses to proceed if it throws):

- `tests/CreatesApplication.php` — the trait every test in `tests/Feature` and `tests/Unit` uses to boot the application. This runs *before* any test's own `setUp()`, and specifically before `RefreshDatabase`/`DatabaseTransactions` (both of which hook in only after the application exists) — so no migration, truncation, schema load, or `RefreshDatabase` call is reachable from any test in this suite without first passing this gate.
- Every `tests/Support/*.php` child-process script (the standalone entry points real multi-process concurrency tests spawn) — each calls the guard immediately after bootstrapping the application, before touching any model or the database.
- `app/Console/Commands/RebuildTestDatabase.php` (`php artisan test-db:rebuild`, §4) — the one supported way to run `migrate:fresh` in this repository.

**Tests**: `tests/Feature/DatabaseSafetyGuardTest.php` — proves the guard rejects `civicdemo`, a blank database name, a non-testing environment, a database without the `_test` suffix, an unapproved host, an unapproved connection name, a database that exactly matches the real `.env`'s `DB_DATABASE`, and stale cached configuration that disagrees with `.env.testing` on disk — and that it accepts the real, approved `civicdemo_test`/`localhost` configuration. 11 tests, all passing (see `task6-report.md`).

## 4. Rebuilding the disposable database

**Always use the guarded command, never call `migrate:fresh` directly for a full rebuild:**

```bash
php artisan test-db:rebuild --seed
```

This runs, in order:

1. `DatabaseSafetyGuard::ensureSafeToDestroy()` (§3) — aborts immediately, before anything else, if the resolved database doesn't look safe.
2. The MySQL client preflight (§5) — aborts *before* `migrate:fresh` if the `mysql` CLI client isn't available, since `migrate:fresh` itself would otherwise drop the database and then fail to reload its schema.
3. `migrate:fresh` (with `--seed` if requested).

Omit `--seed` to rebuild schema only (no fixture data) - useful when a test itself creates everything it needs. Most of this suite's Feature tests assume the seeded admin user/company/currency fixtures exist, so **use `--seed` for a full test run.**

## 5. MySQL/MariaDB client (`mysql.exe`) — why it's needed, how to add it to PATH

This repository ships `database/schema/mysql-schema.dump` — a schema-only dump (table structure plus the `migrations` table's own rows; **no application/business data**, confirmed by inspection: all 627 `INSERT` statements in that file target `migrations`, nothing else). When this file is present, Laravel's `migrate:fresh` shells out to the `mysql` CLI client to load it (much faster than replaying every migration from scratch), then runs only the migrations newer than the dump.

**If `mysql`/`mysql.exe` is not on `PATH`, `migrate:fresh` would drop the database (that step needs no external binary) and then fail to reload the schema — leaving a genuinely empty disposable database with no clear signal why.** `App\Support\Testing\MysqlClientPreflight` (`app/Support/Testing/MysqlClientPreflight.php`) exists specifically to catch this *before* the drop happens (§4), not after.

**Adding it to PATH** (this engagement's XAMPP install, adjust for yours):

- **Git Bash / this session's shell:**
  ```bash
  PATH="/d/xampp/mysql/bin:$PATH" php artisan test-db:rebuild --seed
  ```
- **PowerShell (persist for the session):**
  ```powershell
  $env:Path = "D:\xampp\mysql\bin;" + $env:Path
  ```
- **Permanently (Windows System Properties → Environment Variables → PATH):** add `D:\xampp\mysql\bin` (or wherever your MySQL/MariaDB client's `bin` directory is).

Common locations to check if you don't already know yours: `D:\xampp\mysql\bin`, `C:\xampp\mysql\bin`, `C:\Program Files\MySQL\MySQL Server 8.0\bin`.

**Verify it's resolvable:**
```bash
php artisan test-db:rebuild --seed
# or, without touching the database at all:
php -r "require 'vendor/autoload.php'; var_dump((new Symfony\Component\Process\ExecutableFinder())->find('mysql'));"
```

## 6. Running tests

**Phase 0 + Phase A suite together (the complete suite — no exclusions):**
```bash
PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit
```

As of Task 6, this runs **every** test file with no filter and no exclusions — the two legacy tests that previously required exclusion (`ExampleTest`, `MobileAppDownloadSettingsTest`) are fixed (§8) and now coexist safely with the rest of the suite in a single run, in any order.

**A specific file or pattern:**
```bash
PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit --filter='InvoiceCreationIdempotencyTest'
```

`--memory_limit=1024M` is needed for the larger combined runs; most individual files work fine without it. `mysql.exe` on `PATH` is only strictly required for anything that calls `migrate:fresh` (i.e., `test-db:rebuild`, or a test that calls it directly) — plain `phpunit` runs against an already-migrated database don't need it.

## 7. Recovering after an interrupted run

A `RefreshDatabase`-based test, an interrupted `test-db:rebuild`, or a crashed process can leave the disposable database in an inconsistent state (wrong schema, missing seed data, or - now structurally prevented, but worth knowing the symptom of - empty). Recovery is always the same one command:

```bash
PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M artisan test-db:rebuild --seed
```

This is safe to run at any time - the safety guard (§3) and MySQL-client preflight (§5) both run first, so a genuinely broken PATH or misconfigured `.env.testing` aborts loudly instead of making things worse.

## 8. The two legacy tests

**`MobileAppDownloadSettingsTest`** previously used `RefreshDatabase` with no seeding. The *first* test using that trait in a given `phpunit` process runs a real, unseeded `migrate:fresh`, wiping every other test's seed data (the admin user/company fixtures most of this suite depends on) for the rest of that process - regardless of execution order, and regardless of which test file happened to run first. Fixed: switched to `DatabaseTransactions`. The table under test (`mobile_app_download_settings`) needs no schema rebuild to test correctly - it's a genuine app-migration-time singleton (`2026_04_15_100000_create_mobile_app_download_settings_table.php` inserts its one row directly in `up()`), already present after the one `migrate:fresh` the whole suite bootstraps from. `DatabaseTransactions` (roll back per test, never touch schema) is both sufficient and correct.

**`ExampleTest`** was the unmodified Laravel scaffold (`assertStatus(200)` on `GET /`) - an assumption that was never actually true for this application. Investigation found: `Modules\Subdomain\Http\Middleware\SubdomainCheck` gates every request by comparing the request's host against `getDomain()` (this app's configured root/main domain, falling back to the literal string `'worksuite-saas.test'` when neither `$_SERVER['SERVER_NAME']` nor `config('app.main_domain_name')` is set - both true under a plain HTTP test). A test client's default host (`'localhost'`, from Laravel's own `TestCase::$baseUrl`) never matches that fallback, so the named route behind `GET /` (`front.home`) legitimately falls through to `SubdomainCheck::companyNotFound()` - a real, intentional, unauthenticated response (a custom HTTP **325** status, with its own dedicated `resources/views/errors/325.blade.php` view and `signup`/`forgot-company` recovery link headers) for "this host isn't a recognized company subdomain or the configured root domain." This is not a bug and not a redirect - it's the multi-tenant subdomain gate working as designed. Fixed: `ExampleTest` now asserts this real, intentional behavior (status 325, both recovery headers present) instead of a status code this application never actually returns for a bare `GET /` under test conditions.

Neither fix weakens any assertion or introduces execution-order dependence - both were independently reproducible in isolation before the fix (confirmed via standalone `--filter` runs) and remain so after.

## 9. Confirming `civicdemo` remained untouched

No test, script, or command in this repository's test infrastructure targets `civicdemo` - every path is gated by `DatabaseSafetyGuard` (§3), which explicitly rejects that database name. To independently verify after any test run:

```bash
PATH="/d/xampp/mysql/bin:$PATH" mysql -u root civicdemo -e "
SELECT
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='civicdemo') AS table_count,
  (SELECT COUNT(*) FROM companies) AS companies,
  (SELECT COUNT(*) FROM users) AS users,
  (SELECT SUM(table_rows) FROM information_schema.tables WHERE table_schema='civicdemo') AS approx_total_rows,
  (SELECT MAX(update_time) FROM information_schema.tables WHERE table_schema='civicdemo') AS last_update_time;
"
```

Compare the result (row counts and, most tellingly, `last_update_time` across every table) against a fingerprint taken before the run. See `task6-report.md` §9 for this engagement's own before/after comparison (identical in every field, including `last_update_time`, proving no write of any kind touched `civicdemo`).

## 10. Quick reference

| Task | Command |
|---|---|
| Set up `.env.testing` from scratch | `cp .env.testing.example .env.testing` then edit credentials |
| Rebuild the disposable database (schema only) | `php artisan test-db:rebuild` |
| Rebuild + seed | `php artisan test-db:rebuild --seed` |
| Run the complete suite | `PATH="/d/xampp/mysql/bin:$PATH" APP_ENV=testing php -d memory_limit=1024M vendor/bin/phpunit` |
| Run one file/pattern | `... vendor/bin/phpunit --filter='SomeTest'` |
| Recover after an interrupted run | Same as "rebuild + seed" above |
| Verify `civicdemo` is untouched | §9 query above |
