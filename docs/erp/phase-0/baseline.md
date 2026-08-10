# Phase 0 — Baseline

Captured 2026-08-10, branch `feature/erp-phase-0-foundation`, base commit `80f8fbe` (Merge GitHub initial commit).

## Environment

| Item | Value |
|---|---|
| PHP | 8.3.33 (cli, ZTS, Visual C++ 2019 x64) |
| Composer | 2.10.2 |
| Laravel Framework | 13.24.0 |
| Database engine | MariaDB 10.4.32 (XAMPP, Windows) |
| DB connection (`.env`) | `mysql` driver, host `localhost`, db `civicdemo`, user `civicdemo` |
| `APP_ENV` | `codecanyon` |
| Node/npm | Not found on PATH in this shell session — frontend build tooling could not be verified from the CLI. `package.json` exists at repo root (frontend asset list not inspected in this pass). |
| Module system | `nwidart/laravel-modules` 10.0.6 |
| Test framework | PHPUnit ^12.0 (`phpunit.xml` present at repo root) |
| Static analysis | `phpstan.neon.dist` present (PHPStan configured) |
| CI config | No `.github/workflows/` directory found — no CI pipeline defined in-repo |
| Repo instructions | No `CLAUDE.md` or `AGENTS.md` found. Only `.claude/settings.local.json` (local tool permissions, not project conventions). |

## Composer dependency posture

`composer.json` requires `php: ^8.2`, `laravel/framework: ^13.0`. Notable dependencies relevant to ERP/Phase 0 scope:
- `nwidart/laravel-modules` — the modular architecture (`Modules/Purchase`, etc.)
- `maatwebsite/excel` — used for existing report exports (reference pattern for future GST/ERP reports)
- `doctrine/dbal` — used for column-type/enum migrations
- `yajra/laravel-datatables-*` — used for list views across ERP modules

No dependency upgrades were performed in this phase (per mandatory working rules).

## Installed modules (`storage/app/modules_statuses.json`)

25 modules present under `Modules/`: `UniversalBundle`, `Affiliate`, `Aitools`, `Asset`, `Biolinks`, `Biometric`, `CyberSecurity`, **`EInvoice`**, `GroupMessage`, `LanguagePack`, `Letter`, `Monitor`, `Onboarding`, `Payroll`, `Performance`, `Policy`, `ProjectRoadmap`, **`Purchase`**, `QRCode`, `Recruit`, `RestAPI`, `ServerManager`, `Sms`, `Subdomain`, `Webhooks`, `Zoom`.

**Important finding carried into later steps**: an `EInvoice` module already exists in this codebase. Its actual capability (India GST e-invoicing vs. a generic/other-country e-invoice feature) and enabled/disabled status must be confirmed in the code map (Step 2) and cross-referenced against any future GST work — this plan must not build a second, conflicting e-invoicing concept without first understanding what this module already does.

## MySQL environment incident (recovery performed, documented for audit integrity)

The local XAMPP MySQL/MariaDB server would not start at the beginning of this session. Root cause and resolution, since this is exactly the kind of "environmental limitation/failure" this baseline is meant to capture:

- **Symptom**: `mysqld` exited immediately on startup with `Table '.\mysql\global_priv' is marked as crashed`, `Fatal error: Can't open and lock privilege tables`.
- **Scope confirmed via `aria_chk -c` (read-only check)**: three tables in the internal `mysql` system schema were corrupted — `mysql.global_priv`, `mysql.db`, `mysql.roles_mapping`. All three use the **Aria** storage engine.
- **The `civicdemo` application database itself uses InnoDB** (confirmed via `.ibd` file inspection) — a different storage engine with its own crash-recovery mechanism. No InnoDB errors appeared in any startup log. The corruption did not reach application data.
- **User decision** (asked explicitly before acting, since this touches local MySQL infrastructure outside the git repo): rebuild the corrupted system tables from MariaDB's stock `mysql_system_tables.sql` schema, approved after being told this resets those tables to defaults.
- **Recovery performed**: for each corrupted table, the raw `.MAD`/`.MAI`/`.frm` files were moved (not deleted) to `D:\xampp\mysql_recovery_backup_20260810\` (outside the MySQL data directory, so they don't appear as phantom schemas), `mysqld` was started with `--skip-grant-tables`, and each table was recreated from its stock `CREATE TABLE` definition. `root`@`localhost`/`127.0.0.1`/`::1` (passwordless, matching XAMPP's original default) and `civicdemo`@`%` (password `civicdemo`, `GRANT ALL` on `civicdemo`.* and `civicdemo\_%`.*, matching the grant shape read back from `mysql.db` **before** it was rebuilt) were recreated.
- **Verification**: `php artisan migrate:status` now runs successfully against the live database; the app's own `civicdemo` credentials work unchanged from `.env`.
- **Residual risk / follow-up for the user**: any MySQL user account beyond `root` and `civicdemo` that existed before the corruption (e.g. a dedicated phpMyAdmin or backup-tool account) was **not** recovered, since the corrupted index made the original `mysql.db`/`mysql.global_priv` rows unreadable. If such accounts existed, they need to be recreated manually. The pre-corruption backup files are preserved (not deleted) at `D:\xampp\mysql_recovery_backup_20260810\` in case forensic recovery is ever wanted, but they were not usable for automated recovery (that's what "corrupted" meant here).
- **Not investigated**: *why* the Aria tables became corrupted (e.g. an unclean prior shutdown). This is a one-time environment repair, not a hardening change — no code or configuration in the repository was touched.

## Baseline checks executed

| Check | Result |
|---|---|
| `git status` | Clean at session start |
| `php -v` | 8.3.33, OK |
| `composer --version` | 2.10.2, OK (only resolvable via PowerShell/native `composer.bat`, not on the Bash/Git-Bash `PATH`) |
| `php artisan --version` | Laravel Framework 13.24.0, OK |
| `php artisan migrate:status` | Failed initially (MySQL down) → passed after MySQL recovery (see above) |
| Composer validate / full test suite / Pint / PHPStan run | **Not yet executed** — deferred to later Phase 0 steps once the code map and schema audit establish what's safe to run without side effects; will be run and reported in later step docs rather than duplicated here. |

## Known environmental limitations for this phase

- No CI pipeline exists in-repo to cross-check against — all "baseline" verification is local-only.
- Node/npm tooling was not resolvable in the Bash shell used for this session; front-end build verification (if relevant to any Phase 0 deliverable) may need to be run by the user or from a shell where those are on `PATH`.
- `APP_ENV=codecanyon` is a non-standard environment name for this app (a Froiden/CodeCanyon licensing-related environment, not `local`/`testing`/`production`) — worth keeping in mind if any environment-conditional code branches on `app()->environment(...)` (already seen once, in `FileStorageCustomConfigProvider`, from earlier work this session).
- **`pdo_sqlite` is not installed in this PHP build** (confirmed: `php -m | grep sqlite` returns nothing, and `DB_CONNECTION=sqlite` fails with "could not find driver"). Any isolated-test-database strategy for this repo must use a dedicated MySQL/MariaDB database, not SQLite, in this environment.
- **`php artisan migrate:fresh` cannot currently complete against this codebase, on any database.** Confirmed independently twice: once running it directly against a throwaway database, and once via `tests/Feature/MobileAppDownloadSettingsTest.php`'s `RefreshDatabase` trait (which calls `migrate:fresh` internally). Both times it fails identically, ~72 migrations in, on `2023_01_11_080325_create_super_admin_paystack_subscription_tables_table` with `Illuminate\Database\Eloquent\Model::bootIfNotBooted() may not be called on model [App\Models\SuperAdmin\OfflineInvoice] while it is being booted` — a pre-existing, unrelated defect in that migration's interaction with Eloquent model booting, not caused by anything in this Phase 0 work and out of its scope to fix. **Practical consequence**: a genuinely "complete" `migrate:fresh` cannot be produced in this repo today, and any test relying on `RefreshDatabase` will destroy whatever database it's pointed at without fully rebuilding it. See "Isolated test database" below for how this was worked around, and `final-report.md` for why the full PHPUnit suite (as opposed to this phase's own authored tests) could not be run end-to-end as a result.

## Isolated test database (added when closing tenant-isolation finding C1)

Because of the `migrate:fresh` defect above, the isolated test database for this phase's regression tests is **a full `mysqldump` schema+data clone of the real `civicdemo` database**, not a fresh migration run:

- A dedicated database `civicdemo_test` was created on the same local MySQL server (`CREATE DATABASE civicdemo_test`), with the existing `civicdemo` MySQL user granted access to it — no new credentials, no changes to `civicdemo` itself.
- Populated via `mysqldump civicdemo | mysql civicdemo_test` (schema + data, since some of this phase's regression tests rely on the real seeded `admin@example.com` user existing).
- `.env.testing` (git-ignored — added `.env.testing`/`.env.testing.local`/`.env.*.local` to `.gitignore`, which previously only covered `.env`/`.env.backup`) points `DB_DATABASE=civicdemo_test`, everything else copied from `.env`. `phpunit.xml` already set `APP_ENV=testing`, which is what triggers Laravel to load `.env.testing` instead of `.env`.
- **Verified working**, not just configured: a full fresh `migrate:fresh` was also *attempted* directly against `civicdemo_test` once (with the `mysql` CLI added to `PATH` so Laravel's schema-dump-loading step could shell out to it) — it hit the same pre-existing `OfflineInvoice`-booting bug, confirming the defect is DB-content-independent, not something specific to the real `civicdemo` data. The mysqldump-clone approach was used instead, and confirmed fully migrated/pending-free via `php artisan migrate:status --env=testing`.
- **This isolation genuinely mattered, not just in theory**: while investigating whether the complete PHPUnit suite could be run, `tests/Feature/MobileAppDownloadSettingsTest.php`'s `RefreshDatabase` trait triggered `migrate:fresh` against `civicdemo_test`, which dropped every table and then failed partway through re-creating them (the same pre-existing bug) — leaving `civicdemo_test` with **zero tables**. Because `civicdemo_test` is fully separate from `civicdemo`, the real development database was completely unaffected (independently confirmed via row/table counts immediately after). `civicdemo_test` was simply re-cloned from `civicdemo` via the same `mysqldump` procedure to restore it.
