# Phase A — Baseline

Captured 2026-08-10, branch `feature/erp-phase-a-posting-safety`.

## Branch / repository state

| Item | Value |
|---|---|
| Current branch | `feature/erp-phase-a-posting-safety` (confirmed via `git branch --show-current`) |
| HEAD commit | `8c3375c` — `Merge pull request #1 from dineshinfome-stack/feature/erp-phase-0-foundation` |
| Relationship to `main` | Identical — `git rev-list --left-right --count main...feature/erp-phase-a-posting-safety` → `0  0`. This branch was cut directly from `main` immediately after the Phase 0 merge; no divergence yet. |
| `git merge-base main feature/erp-phase-a-posting-safety` | `8c3375c` — confirms the branch point is exactly the Phase 0 merge commit |
| Working tree | Clean (`git status --short` → no output) at session start |
| Phase 0 merge present? | **Confirmed.** `git log --oneline -15` shows `8c3375c Merge pull request #1 ...` directly followed by `65c8c0f fix(erp): complete Phase 0 tenant isolation and stability audit`. `docs/erp/phase-0/*` (12 files) present on disk. |

## Environment

| Item | Value |
|---|---|
| PHP | 8.3.33 (cli, ZTS) |
| Laravel Framework | 13.24.0 |
| Database engine | MariaDB 10.4.32 (confirmed via `SELECT VERSION()`) |
| Development database | `civicdemo` (per `.env`: `DB_CONNECTION=mysql`, `DB_HOST=localhost`, `DB_DATABASE=civicdemo`, `DB_USERNAME=civicdemo`) |
| Test database | `civicdemo_test` (per `.env.testing`, carried over from Phase 0 — a dedicated MySQL database on the same local server, **not** SQLite: `pdo_sqlite` is confirmed absent from this PHP build, per `docs/erp/phase-0/baseline.md`) |
| `.env.testing` git status | Present on disk, confirmed `git`-ignored (`.gitignore` contains `.env.testing`, `.env.testing.local`, `.env.*.local` — added in Phase 0) |
| CI configuration | **None.** No `.github/workflows/` directory exists (confirmed via `ls`, matches the Phase 0 finding — unchanged). |
| Repo instructions | No `CLAUDE.md`/`AGENTS.md` found (re-confirmed, matches Phase 0). Only `.claude/settings.local.json` (local tool permissions, not project conventions). |

## Migration status

Both databases are fully migrated with **zero pending migrations** (`php artisan migrate:status` / `--env=testing`), including the two Phase 0 migrations:
- `2026_08_10_120001_add_nullable_company_id_to_purchase_vendor_items_table` — batch 29, Ran
- `2026_08_10_120002_backfill_and_enforce_company_id_on_purchase_vendor_items_table` — batch 29, Ran

`civicdemo_test` was confirmed in sync with `civicdemo` (both show identical migration history through `2026_12_14_000001_create_personal_access_tokens_table`) — it was rebuilt via `mysqldump` from `civicdemo` at the end of Phase 0, after Phase 0's migrations were applied, so it already reflects that state.

## Existing Phase 0 tests (confirmed present, not re-verified as passing in this step — see Step 12)

`tests/Feature/`:
- `CompanyScopeTenantIsolationTest.php`
- `CreditNoteTransactionSafetyTest.php`
- `InvoiceNumberingTenantScopingTest.php`
- `PurchaseVendorItemTenantIsolationTest.php`
- `PurchaseVendorItemsBackfillMigrationTest.php`

13 tests total across these 5 files (per Phase 0's `final-report.md`).

## Current document-number settings and formats (live values, confirmed via query)

**`invoice_settings`** (one row, `company_id=1`):

| Document | Prefix | Separator | Digits |
|---|---|---|---|
| Invoice | `INV` | `#` | 3 |
| Estimate | `EST` | `#` | 3 |
| Credit Note | `CN` | `#` | 3 |
| Order | `ODR` | `#` | 3 |

**`purchase_settings`** (Purchase module, `company_id`-scoped, nullable FK):

| Document | Prefix | Separator | Digits |
|---|---|---|---|
| Purchase Order | `PO` | `#` | 3 |
| Purchase Bill | `PO` *(default, same as PO — see numbering-audit.md)* | `#` | 3 |
| Vendor Credit | `VC` | `#` | 3 |

These formats (prefix/separator/padding) are display-formatting configuration only — they are **not** the mechanism that determines the underlying numeric sequence, which is what Phase A's numbering fix targets. See `numbering-audit.md` for the full generator-by-generator breakdown.

## Known starting conditions — confirmed against the repository (not assumed from the prompt)

| Claim | Confirmed? | Evidence |
|---|---|---|
| Several document numbers generated via `count()+1`/`max()+1`/"last number + 1" | **Confirmed** | Re-verified in `numbering-audit.md` (Step 2) — exact call sites re-audited fresh for Phase A, not merely copied from Phase 0. |
| Most document-number columns lack tenant-scoped DB uniqueness | **Confirmed** | Only `invoices.invoice_number` has a real `UNIQUE(invoice_number, company_id)` index; re-verified live in Step 4's data profile. |
| Concurrent requests can duplicate numbers | **Confirmed by design inspection** (not yet load-tested at Phase 0 time) — Phase A adds real concurrency tests (Step 12) to move this from "structurally plausible" to "empirically tested." |
| Some multi-record workflows are not atomic | **Confirmed**, unchanged from Phase 0's `transaction-safety-audit.md` — re-audited fresh in `posting-audit.md` (Step 7). |
| Sales-order completion may create an invoice and payment as a cascade | **Confirmed**, matches Phase 0's `workflows.md` §3 (`OrderController::changeStatus()` → `makeOrderInvoice()` → `makePayment()`), re-verified live. |
| Purchase-order/bill/vendor-credit writes need transaction review | **Confirmed**, matches Phase 0 findings, re-audited in `posting-audit.md`. |
| Fresh migration fails due to a pre-existing SuperAdmin/Paystack migration defect | **Confirmed** — see `migration-repair.md` (Step 10) for a fresh reproduction against the disposable database only. |
| `civicdemo` must never be destroyed/reset | Acknowledged as a hard rule for this entire phase — never targeted by any destructive command below. |
| A disposable test database was used during Phase 0 | **Confirmed** — `civicdemo_test`, carried forward and reused (not recreated) for Phase A. |
| Phase 0 added 13 passing tests | **Confirmed present** (file list above); re-run and reconfirmed passing in Step 12. |
| Phase 0 merge commit is in branch history | **Confirmed** — see table above. |
| `Product`/`PurchaseProduct` share the canonical `products` table | **Confirmed**, unchanged from Phase 0's `product-consolidation-plan.md` — not re-litigated here. |
| `purchase_vendor_items` tenant isolation fixed in Phase 0 | **Confirmed** — `company_id` column present, `NOT NULL`, FK to `companies.id`, per live schema check in this session. |

## Baseline commands executed

```
git branch --show-current                                    → feature/erp-phase-a-posting-safety
git status --short                                            → (clean)
git log --oneline -15                                         → confirms Phase 0 merge present
git rev-list --left-right --count main...feature/erp-phase-a-posting-safety   → 0  0
git merge-base main feature/erp-phase-a-posting-safety         → 8c3375c
php -v                                                          → PHP 8.3.33
php artisan --version                                           → Laravel Framework 13.24.0
mysql -e "SELECT VERSION()"                                     → 10.4.32-MariaDB
php artisan migrate:status                                      → 0 pending (civicdemo)
php artisan migrate:status --env=testing                        → 0 pending (civicdemo_test)
ls .github/workflows/                                           → does not exist
ls tests/Feature/ | grep -i "CreditNote|InvoiceNumbering|CompanyScope|PurchaseVendorItem"  → 5 files confirmed
SELECT ... FROM invoice_settings                                → prefix/separator/digit values above
SHOW COLUMNS FROM purchase_settings                              → prefix/separator/digit columns above
```

No destructive command was run against `civicdemo` in this step. No `.env.testing` values were exposed outside this local session (the file itself is git-ignored and its content is not reproduced in any tracked doc — the table above only records prefix/separator/digit *display* values, which are not secrets).

## Update — Task 6 (guarded disposable test database)

Captured 2026-08-11. Full detail: `docs/erp/phase-a/test-environment.md`, `docs/erp/phase-a/task6-report.md`.

- **`civicdemo_test` is now provably reproducible from nothing**, not just "carried forward" as noted above. `php artisan test-db:rebuild --seed` (guarded — `App\Support\Testing\DatabaseSafetyGuard` + `App\Support\Testing\MysqlClientPreflight`, see `test-environment.md` §3–5) rebuilds it from a fresh `migrate:fresh --seed`. Run twice in this session, each followed by a full, unfiltered `vendor/bin/phpunit` run: **201 tests, 517 assertions, 0 failures, both times, identical.**
- **The "carried forward from Phase 0" note above no longer describes the only way `civicdemo_test` can reach a valid state** — it can now also be rebuilt from nothing at any time, independent of `civicdemo`'s own history.
- **A structural guard now makes it technically impossible for this repository's own test infrastructure to target `civicdemo`.** Previously this depended on convention (`.env.testing` pointing at the right database, developers remembering not to change it) — now `DatabaseSafetyGuard::ensureSafeToDestroy()` runs before every destructive test operation (PHPUnit's own bootstrap, every concurrency test's child-process script, the guarded rebuild command) and throws if the resolved database doesn't look like a safe, disposable, `_test`-suffixed, non-`civicdemo`, local-host database.
- **`civicdemo` fingerprint before and after this session's full verification work is identical**, including `last_update_time` down to the second across every table — see `task6-report.md` §9.
- **The two previously-excluded legacy test files (`ExampleTest`, `MobileAppDownloadSettingsTest`) are fixed and no longer excluded from any run.** The "13 Phase 0 tests" and prior Task-4/5 combined counts reported elsewhere in this doc set were always run with those two files excluded via `--filter`; as of Task 6, the complete suite (201 tests) includes them with no filter needed.
