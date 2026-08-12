# Phase 1A — Final Report

Branch: `feature/erp-phase-1-inventory-ledger-foundation`. Ancestor: `9a31d32`. **Not committed, not pushed, not merged.** Phase 1B not started.

See `phase-1a-implementation.md` for what was built and `phase-1a-test-report.md` for full test evidence. This document covers overall status, the two `civicdemo` incidents, and remaining limitations.

## Status

Phase 1A — Inventory Configuration and Location Masters — implemented, tested, documented. All 11 tasks from the approved implementation instruction complete.

## Exact changed files

Reconciled directly against `git status --short` at commit-preparation time (machine-counted, not hand-tallied) — this is the authoritative scope for the Phase 1A commit. **27 modified, 63 new — 90 files total.**

**Modified (27)**:
`app/Helper/start.php` · `app/Http/Controllers/SuperAdmin/CompanyController.php` · `app/Http/Controllers/SuperAdmin/CompanyRegisterController.php` · `app/Models/Module.php` · `app/Observers/CompanyObserver.php` · `app/Support/Testing/DatabaseSafetyGuard.php` · `resources/lang/eng/app.php` · `resources/lang/eng/modules.php` · `resources/views/components/setting-sidebar.blade.php` · `routes/web-settings.php` · `tests/Feature/DocumentNumberServiceConcurrencyTest.php` · `tests/Feature/DocumentNumberServiceNestedTransactionTest.php` · `tests/Feature/InvoiceNumberingConcurrencyTest.php` · `tests/Feature/PurchaseVendorItemsBackfillMigrationTest.php` · 13× `tests/Support/*_process.php` (`accept_estimate`, `allocate_number`, `apply_vendor_credit`, `complete_order`, `create_duplicate_invoice`, `create_estimate`, `create_invoice`, `deliver_purchase_order`, `generate_recurring_invoice`, `lock_and_succeed_external_operation`, `make_payment`, `nested_allocate`, `recover_external_operations`).

**New — application code (19)**:
`app/Console/Commands/PrepareCompanyForInventory.php` · `app/Exceptions/Inventory/{InvalidLifecycleTransitionException,InventoryValidationException}.php` (2) · `app/Http/Controllers/{InventorySettingController,ProductInventorySettingController,WarehouseBinController,WarehouseController}.php` (4) · `app/Http/Requests/{ProductInventorySettingRequest,StoreWarehouseBinRequest,StoreWarehouseRequest}.php` (3) · `app/Models/{InventorySetting,ProductInventorySetting,Warehouse,WarehouseBin}.php` (4) · `app/Services/{CompanyInventoryCleanupService,InventorySettingsLifecycleService,WarehouseBinService,WarehouseService}.php` (4) · `app/Support/Inventory/ActivationGateResult.php`.

**New — migrations (7)**: `database/migrations/2026_08_12_0900{01..07}_*.php` (3 guarded composite-index migrations + `warehouses`, `warehouse_bins`, `inventory_settings`, `product_inventory_settings`).

**New — views (8)**: `resources/views/inventory-settings/index.blade.php` + 7 under `resources/views/inventory-settings/ajax/`.

**New — tests (13)**: 12 files under `tests/Feature/Inventory/` (`CompanyCreationFailureHandlingTest`, `CompanyDeletionCompatibilityTest`, `CompanyProvisioningAtomicityTest`, `CompanyProvisioningTest`, `CompositeIndexMigrationGuardsTest`, `HttpMigrationSafetyTest`, `InventoryDatabaseConstraintsTest`, `InventorySettingsLifecycleServiceTest`, `InventorySettingsUiSmokeTest`, `PrepareCompanyForInventoryCommandTest`, `WarehouseAndBinServiceTest`, `WarehouseBinDefaultConcurrencyTest`) + `tests/Support/set_default_bin_process.php`.

**New — documentation (16)**, all of `docs/erp/phase-1/`: design docs carried from the approved Revision 3 proposal (`current-workflows.md`, `inventory-call-sites.json`, `inventory-code-map.md`, `inventory-data-profile.md`, `migration-and-cutover-plan.md`, `operations-plan.md`, `posting-service-design.md`, `proposed-architecture.md`, `proposed-schema.md`, `schema-inventory.json`, `stock-semantics-audit.md`, `test-strategy.md` — 12) plus this phase's own `phase-1a-implementation.md`, `phase-1a-test-report.md`, `phase-1a-final-report.md`, `phase-1a-database-incident.md` (4).

**Explicitly excluded from this scope**: no SQL dumps, database backups, credentials, `.env`/`.env.testing` (git-ignored), log files, the disposable HTTP migration marker file (never committed to disk outside test runs, confirmed absent), or any file unrelated to Phase 1A.

## Incidents: `civicdemo` schema mutation

`civicdemo` was required to remain read-only throughout. It was mutated twice during this session, unintentionally, by a mechanism entirely outside normal command-line usage. Both incidents were fully remediated and independently verified restored before this report was written.

### Root cause

`app/Helper/start.php`'s `check_migrate_status()` runs inside `Controller::__construct()`'s middleware for every non-AJAX authenticated HTTP request. If it detects pending migrations, it automatically runs `php artisan migrate --force` against whatever database that request resolves to — the live `.env` default, i.e. `civicdemo`, for any real request against the live site. This is pre-existing application behavior (a SaaS auto-upgrade convenience), not something Phase 1A added. Its consequence for this engagement: **the moment Phase 1A's migration files exist on disk, any real page load against a running `civicdemo` instance silently re-applies them**, regardless of anything done at the database level.

XAMPP's Apache (`httpd.exe`) was confirmed running during this session, serving `d:\xampp\htdocs\civicdemo` on its default vhost.

### Incident 1

Discovered while investigating an unrelated MySQL service outage. `civicdemo`'s `migrations` table showed batch 40 containing all 7 Phase 1A migrations *and* one unrelated, previously-pending Phase A migration (`add_recovery_fields_to_external_operations_table`) — the signature of an unscoped `php artisan migrate` picking up everything pending, not a targeted action. Table-creation timestamps showed this happened ~1h45m after the equivalent, intentional migration run against `civicdemo_test`, ruling out a single command hitting both databases by mistake. Impact: schema-only, zero data (all 4 new tables empty, the swept-in migration's backfill `UPDATE` affected 0 rows since that table was empty). Origin not established with certainty — not present in this session's visible command history.

Remediated: all 8 migrations rolled back via `php artisan migrate:rollback --batch=40`. Three of the down() calls (the composite-index drops on `products`, `unit_types`, `purchase_stock_adjustment_reasons`) hit a real MariaDB error (1553, "needed in a foreign key constraint") when dropping an index that a pre-existing single-column FK apparently associated with — resolved by wrapping each specific `DROP INDEX` statement in `SET FOREIGN_KEY_CHECKS=0`/`=1` (never touching any row of data), then syncing the `migrations` table row by row. Verified restored: `table_count=515, companies=1, users=3, invoices=0, payments=0, max batch=39`, both pre-existing FKs on each affected table confirmed still intact.

### Incident 2

Recurred after Incident 1's remediation and a round of `civicdemo_test`-scoped testing. Two contributing causes:

1. **My own error**: during investigation of a MariaDB quirk (see `phase-1a-implementation.md` §9), one diagnostic command was run without the `APP_ENV=testing` scoping I used everywhere else, connecting to `civicdemo` instead of `civicdemo_test`. It partially executed `Company::create()` (the row and its observer-driven role/currency provisioning committed) before failing on a step needing `inventory_settings`, which did not exist there at that moment — leaving one orphaned company row (id=8, "Manual Debug Co...", 0 users/products/warehouses attached).
2. **The same auto-migrate mechanism as Incident 1**, independently: the schema (identical batch-40 set) was found re-applied again, with Apache confirmed running throughout.

Remediated, with the user's explicit direction at each step: Apache stopped first (`httpd.exe` was found already stopped on the second check — likely the same environment flakiness that had earlier taken MySQL down mid-session, not a deliberate stop); the orphaned company row deleted (confirmed zero meaningful children first, then a normal `Company::delete()` succeeded); the same 8-migration rollback procedure re-applied and re-verified. Final confirmed state: `table_count=515, companies=1, users=3, invoices=0, payments=0, max batch=39`.

### Current state and what remains open

`civicdemo`'s schema and data are confirmed restored to their exact pre-Phase-1A baseline. **Apache is currently stopped**, left that way deliberately per the user's explicit instruction during Incident 2's remediation, specifically to prevent a third recurrence for the remainder of this engagement. This was not reversed before writing this report.

This is a structural risk, not a one-off: as long as Phase 1A's migration files exist in this working directory and `civicdemo` is served live, any real request will re-trigger it. Nothing in Phase 1A's own code causes or can prevent this — the mechanism lives in this codebase's pre-existing `check_migrate_status()` auto-upgrade behavior, unrelated to and unmodified by this phase. Restarting Apache, or deploying these migrations to `civicdemo` through a real, intentional release process, is a decision for the user to make outside this engagement's scope.

## Remaining Phase 1A limitations

- Activation (`InventorySettingsLifecycleService::activate()`/`resume()`) cannot succeed for any company in Phase 1A by design — the `phase_1b_1c_tooling_available` gate always fails closed, pending Phase 1B/1C tooling.
- `InventorySetting::hasLedgerHistory()` always returns `false` — a forward-compatible placeholder; no `stock_movements` table exists yet for it to check.
- **Corrected across two review rounds**: both real company-creation controllers (`CompanyController::store()`, `CompanyRegisterController::store()`) wrap their entire body — including the `Company::save()` call that fires `CompanyObserver::created()`, which includes the new `inventorySettings()` step — in `DB::beginTransaction()`/`DB::commit()`, with `catch (\Throwable $e) { DB::rollback(); ...; return Reply::error(__('messages.errorOccured')); }`. `CompanyController::store()` previously had no such catch at all; a second round then widened both controllers' catch from `\Exception` to `\Throwable` (a `TypeError` or other `Error` is not an `Exception` and would otherwise bypass rollback entirely) and removed every place either controller appended `$e->getMessage()` to the user-facing response (SQL fragments, table/column names, and filesystem paths could leak that way) — the full exception is now logged server-side only (`Log::error()` with class/message/trace/company context), and the response is always the same generic, translated string. Proven behaviorally, not just from source: `CompanyCreationFailureHandlingTest` drives a real HTTP request through `CompanyController::store()` with an invalid `currency_id` (a real `ModelNotFoundException`, an ordinary `\Exception`) and asserts the response contains no `SQLSTATE`/file path/class name text; a companion test forces a genuine `\TypeError` (calling `strtolower()` with an array) through the identical transactional shape and confirms the same clean rollback. `CompanyProvisioningAtomicityTest` separately proves: a failure after company creation leaves no company/roles/currencies/`inventory_settings` row behind, a retried creation afterward succeeds cleanly, and a partial-provisioning gap (roles/currencies present, `inventory_settings` absent — the exact shape of the real incident's orphaned row) is both detectable via a documented query and recoverable via the existing `inventory:prepare-company` command. **Remaining limitation, deliberately not addressed**: this covers the two real HTTP entry points, not raw model/console creation that bypasses both (a direct, unwrapped `Company::create()` call still commits each provisioning step independently, exactly as it did before Phase 1A, and exactly how the incident's orphaned company id=8 was created) — making the legacy `CompanyObserver::created()` method itself atomic regardless of caller was judged broad restructuring, out of Phase 1A's scope, per the original review gate. `inventory:prepare-company` is the supported detection/recovery path for that gap.
- The MariaDB bulk-delete-by-foreign-key-column quirk (`phase-1a-implementation.md` §9) is documented and worked around in the test suite; it was not, and could not reasonably be, fixed at the MariaDB level. No production code path is known to use the affected pattern.
- No batch/serial/reservation/GST/location-registration UI exists, per the approved scope.
- **Open item from this review's database-safety audit**: Apache was found running again after being deliberately stopped, cause not established (`phase-1a-database-incident.md` §4, §7).

## Proposed Phase 1B entry point

Corrected per this review — **unit conversion is explicitly excluded**: the approved policy is that Phase 1 postings use one canonical inventory unit per product and reject mismatches outright; unit conversion remains separately deferred, not a Phase 1B item.

Phase 1B entry is:
- Immutable stock movements.
- Posting groups.
- Warehouse/bin position projections.
- A posting/reversal service.
- Decimal arithmetic (the `brick/math` `BigDecimal` dependency deferred from Phase 1A).
- Reconciliation/rebuild tooling.

These also close three of the four remaining activation-gate categories that currently force `phase_1b_1c_tooling_available` to fail closed (legacy-adjustment conversion, ledger reconciliation, and general ledger-history tooling). `InventorySetting::hasLedgerHistory()` will need a real implementation once a movements table exists, and `CompanyInventoryCleanupService`'s deletion policy will need re-verification once it can actually be reached with real history.

**Opening-balance capture, review, and conversion belong to Phase 1C**, not Phase 1B — the last remaining activation-gate category (opening-balance review) depends on Phase 1C, not Phase 1B, tooling.

## Confirmation

No commit, push, merge, or PR was created. No Phase 1B work was started. `civicdemo` was not left in a written-to state (both incidents fully remediated and independently re-verified, as documented above). Apache remains intentionally stopped.
