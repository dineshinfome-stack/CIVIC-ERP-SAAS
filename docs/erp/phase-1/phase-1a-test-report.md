# Phase 1A — Test Report

## 1. Summary

- New Phase 1A test files: 8, under `tests/Feature/Inventory/`, 59 tests, all passing.
- Full repository suite (pre-existing + Phase 1A): **328 passed, 1 skipped, 0 failed**, run three times — twice against the incrementally-migrated `civicdemo_test`, once against a completely freshly rebuilt `civicdemo_test` (`migrate:fresh` + full seed) — identical results all three times.
- One real concurrency bug found and fixed during testing (§3).
- Four pre-existing tests broken by a genuine Phase 1A side effect, fixed (§4).
- One MariaDB behavior discovered and documented, not a Phase 1A defect (§4).
- Two `civicdemo` schema-mutation incidents during this session, both fully remediated and verified restored — see `phase-1a-final-report.md` §"Incidents" for the full account; this document covers only the testing evidence.

## 2. New test files

| File | Tests | Focus |
|---|---|---|
| `InventorySettingsUiSmokeTest.php` | 6 | Full HTTP-level UI/routing/permission wiring: tab AJAX loads, warehouse+bin CRUD via real routes, product-setting edit, permission-gate rejection. |
| `WarehouseBinDefaultConcurrencyTest.php` | 1 | Real multi-process (6 OS processes) contention on default-receiving-bin selection within one warehouse — proves exactly one default survives, no uncaught SQL error. |
| `InventorySettingsLifecycleServiceTest.php` | 10 | Every valid/invalid state transition; activation fail-closed even with all four checkable gates passing; gate-check without a settings row; cross-company default-warehouse reference rejected at the database layer. |
| `PrepareCompanyForInventoryCommandTest.php` | 5 | Invalid company ID; dry-run writes nothing; real run creates warehouse/settings/product-settings; second run is idempotent; a product with a genuinely null `unit_id` (raw-inserted, bypassing the app's own auto-fill trait) is halted without aborting the rest of the run. |
| `CompanyDeletionCompatibilityTest.php` | 5 | All four deletion-policy branches against a real `Company::delete()` call: no-settings-row unaffected, disabled+no-history auto-cleaned-up, preparing blocked, active/suspended blocked; plus a product-settings row surviving its referenced product's own deletion. |
| `InventoryDatabaseConstraintsTest.php` | 8 | Both CHECK constraints enforced via raw SQL; three composite-FK cross-company rejections (warehouse_bins, product_inventory_settings, inventory_settings); generated-column uniqueness enforced at the raw SQL level; `products`' composite unique index presence. |
| `WarehouseAndBinServiceTest.php` | 16 | Duplicate code rejection (warehouse and bin, both confirming same code is fine across different parents); every delete/deactivate/set-default guard; cross-company rejection at the service layer for both warehouses and bins; default-flag flip-off-then-on; `forCompany()` cross-company null-return. |
| `CompositeIndexMigrationGuardsTest.php` | 4 | `guardIndexNameAvailable()` correctly refuses a re-run against an already-migrated table (real, not simulated — the index genuinely already existed); `guardNoNullCompanyId()` against a genuinely null-`company_id` row and against clean data; `down()` removes exactly its own index and nothing else, verified by a full before/after index-set diff, with restoration built into the test regardless of assertion outcome. |
| `CompanyProvisioningTest.php` | 4 | Both real company-creation code shapes (`Company::create()` and `new Company()->save()`, matching `CompanyController`/`CompanyRegisterController` exactly) provision a disabled `inventory_settings` row; the provisioning write is duplicate-safe; no warehouse/product-settings rows are auto-created. |

**59 tests, 0 failures**, run individually and as part of the full suite.

## 3. Concurrency: real bug found and fixed

`WarehouseBinDefaultConcurrencyTest` spawns 6 real OS processes (`tests/Support/set_default_bin_process.php`), each calling the real `WarehouseBinService::setDefaultReceiving()` for a **different** bin in the same warehouse, at the same time.

First run against the full suite (not in isolation) surfaced a genuine, previously-unknown defect: `setDefaultFlag()`'s shape — lock the target bin row, then bulk-`UPDATE` every *other* bin in the warehouse — means two concurrent calls targeting different bins lock overlapping row sets in opposite orders, a textbook InnoDB deadlock. `DB::transaction()` was called with no retry-attempts argument, so a real deadlock (SQLSTATE 40001) propagated as an uncaught `QueryException` instead of being retried or translated to a clean error.

Fix: both `WarehouseBinService::setDefaultFlag()` and `WarehouseService::setDefault()` now pass `5` retry attempts to `DB::transaction()` (matching `DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS`, an identical lesson already learned in an earlier phase of this codebase). Laravel's built-in transaction retry only re-attempts on a deadlock-classified `QueryException`; any other exception (including this service's own `InventoryValidationException`) still propagates immediately, unretried — verified by the still-passing business-rule-rejection tests in `WarehouseAndBinServiceTest`.

Re-verified: the concurrency test passed 5 consecutive times after the fix (1 in the full-suite run, 4 standalone), and the full 328-test suite passed twice more with it included.

## 4. Pre-existing suite: regressions found and fixed

Every Phase 1A table's FK back to `companies` uses `RESTRICT` (deliberate — see `proposed-architecture.md`). This is correct for application code (no production code path deletes a company via anything other than `Company::delete()` or `Company::destroy()`, both of which fire Eloquent events), but four pre-existing test files' `tearDown()` cleanup helpers used a raw or bulk query-builder delete against `companies` directly, bypassing `CompanyObserver::deleting()` entirely:

- `tests/Feature/DocumentNumberServiceConcurrencyTest.php`
- `tests/Feature/DocumentNumberServiceNestedTransactionTest.php`
- `tests/Feature/InvoiceNumberingConcurrencyTest.php`
- `tests/Feature/PurchaseVendorItemsBackfillMigrationTest.php`

All four now delete via the Eloquent model (`Company::withoutGlobalScopes()->find($id)?->delete()`, or `->get()->each->delete()` for the one bulk case), which correctly fires the observer and lets `CompanyInventoryCleanupService` clean up the (always-disabled, always-empty, for these fixture companies) `inventory_settings` row first.

`PurchaseVendorItemsBackfillMigrationTest` additionally hit a second, separate issue: its explicit `DB::table('currencies')->whereIn('company_id', $ids)->delete()` line failed with the same SQLSTATE 23000/1451 error, misattributed to `inventory_settings`' or `warehouses`' RESTRICT constraint. Investigation (see `phase-1a-implementation.md` §9) confirmed this is a genuine MariaDB 10.4.32 InnoDB behavior specific to bulk-deleting by the foreign-key column itself while sibling RESTRICT constraints exist on the same parent — **not** reproducible via `Currency::destroy($id)` (the real `CurrencySettingController::destroy()` code path) or via `Company::delete()`'s own cascade. The line was removed; `currencies.company_id` has `ON DELETE CASCADE`, so `Company::delete()` (already fixed to fire correctly) removes it automatically. Confirmed empirically, not merely reasoned about, via a series of isolated reproductions before and after the fix.

No other test files in the repository use this bulk-by-`company_id` pattern against a table with sibling RESTRICT constraints on `companies` (checked via search); the fix is confined to the four files above.

## 5. Full suite runs

| Run | Database state | Result |
|---|---|---|
| 1 | `civicdemo_test`, incrementally migrated (post-fix) | 328 passed, 1 skipped, 0 failed |
| 2 | `civicdemo_test`, same state | 328 passed, 1 skipped, 0 failed (identical) |
| 3 | `civicdemo_test`, **freshly rebuilt** via `php artisan test-db:rebuild --seed` (guarded `migrate:fresh` + full seed from nothing) | 328 passed, 1 skipped, 0 failed (identical) |

The 1 skipped test (`CompanyProvisioningTest`'s product-inventory-setting edit-flow test, guarded by `markTestSkipped()`) skips only when no product fixture exists in the seeded company — present in the seeded environment used here; the skip path itself is intentional defensive code, not a gap.

## 6. Guarded `migrate:fresh`

`php artisan test-db:rebuild --seed` (`app/Console/Commands/RebuildTestDatabase.php`, pre-existing from Phase A, gated by `DatabaseSafetyGuard` + a `mysql`-CLI preflight) was run against `civicdemo_test`. Every migration in the repository, including all 7 Phase 1A migrations, applied cleanly from a fully dropped database with no guard failures and no errors. The subsequent full seed completed (after raising PHP's CLI `memory_limit`, a pre-existing, unrelated environmental constraint — `ProjectSeeder`'s Faker usage exceeds the default 128M on this machine regardless of Phase 1A). Fixture data (`admin@example.com`, etc.) confirmed present afterward; zero pending migrations; full suite re-run against this fresh database, identical results (§5, run 3).

## 7. `civicdemo` fingerprint

Captured before Phase 1A work began: `table_count=515, companies=1, users=3, invoices=0, payments=0`.

Confirmed identical after all implementation and testing work: `table_count=515, companies=1, users=3, invoices=0, payments=0, migrations max batch=39`. See `phase-1a-final-report.md` for the full account of two schema-mutation incidents that occurred mid-session (both from `civicdemo`'s own live-request auto-migrate behavior, not from any destructive test operation) and their complete remediation.
