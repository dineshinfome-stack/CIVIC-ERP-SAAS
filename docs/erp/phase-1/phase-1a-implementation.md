# Phase 1A — Implementation Report

**Status: implemented.** This document records what Phase 1A actually built, as distinct from `proposed-architecture.md`/`proposed-schema.md` (the approved Revision 3 design). Where implementation deviated from the design, the deviation and reason are called out explicitly.

Branch: `feature/erp-phase-1-inventory-ledger-foundation`. Ancestor: `9a31d32`.

## 1. Scope actually implemented

Guarded composite tenant indexes; `warehouses`; `warehouse_bins`; `inventory_settings`; `product_inventory_settings`; models and relationships; `InventorySettingsLifecycleService`; `WarehouseService`/`WarehouseBinService`; guarded `inventory:prepare-company` command; company-provisioning integration (`CompanyObserver`); company-deletion handling (`CompanyInventoryCleanupService`); permissions, routes, requests, controllers, and a minimal usable warehouse/bin/product-inventory-setting configuration UI; tests; documentation.

Not implemented (unchanged from the design's explicit exclusions): stock movements, positions, opening balances, unit conversion, batches, serials, reservations, purchase integration, Delivery Challan, GST, accounting.

## 2. Migrations

All under `database/migrations/`, dated `2026_08_12_0900{01..07}`:

1. `090001_add_company_id_id_unique_index_to_products_table`
2. `090002_add_company_id_id_unique_index_to_unit_types_table`
3. `090003_add_company_id_id_unique_index_to_purchase_stock_adjustment_reasons_table`
4. `090004_create_warehouses_table`
5. `090005_create_warehouse_bins_table`
6. `090006_create_inventory_settings_table`
7. `090007_create_product_inventory_settings_table`

Migrations 1–3 each run 5 guards before mutating: column-type match, no null `company_id`, no orphaned `company_id`, no duplicate `(company_id, id)` identity, target index name not already in use — each throwing `RuntimeException` before any `ALTER TABLE`. `public $withinTransaction = false;` on all three (DDL auto-commits in MySQL regardless).

Schema highlights (full DDL in `proposed-schema.md`, confirmed matching via `SHOW CREATE TABLE` during implementation):
- `warehouses`: `UNIQUE(company_id, code)`, `UNIQUE(company_id, id)`. **No `is_default` column** — `inventory_settings.default_warehouse_id` is the sole authoritative default, per the design's explicit correction.
- `warehouse_bins`: `is_default_receiving`/`is_default_shipping` booleans, plus generated `default_receiving_key`/`default_shipping_key` columns (`GENERATED ALWAYS AS (CASE WHEN is_default_receiving = 1 THEN warehouse_id ELSE NULL END) STORED`), each backed by a `UNIQUE(company_id, default_*_key)` index — "at most one default per warehouse" enforced at the database layer via MariaDB's multiple-NULL-tolerance in unique indexes.
- `inventory_settings`: `company_id` is the **primary key itself** (one row per company). `lifecycle_state` enum `disabled|preparing|active|suspended`, default `disabled`.
- `product_inventory_settings`: CHECK constraints `chk_inventory_unit_required` (`tracking_mode = 'none' OR inventory_unit_id IS NOT NULL`) and `chk_reorder_level_non_negative` (`reorder_level IS NULL OR reorder_level >= 0`), confirmed enforced live against MariaDB 10.4.32 (see `phase-1a-test-report.md`).

Every Phase 1A table's FK back to `companies`/`warehouses` uses `RESTRICT` (deliberate reversal of this codebase's app-wide `ON DELETE CASCADE` convention) — see §5 for the operational consequence this had.

## 3. Models

`app/Models/{Warehouse,WarehouseBin,InventorySetting,ProductInventorySetting}.php`. Each has a static `forCompany(int $companyId, ...)` using explicit `withoutGlobalScopes()` — never inferring tenant identity from the `company()` session helper, so services work identically from web requests and console commands. `InventorySetting::hasLedgerHistory()` always returns `false` in Phase 1A (no `stock_movements` table exists yet) — a forward-compatible placeholder documented in its own docblock.

## 4. Services

- `InventorySettingsLifecycleService` — state machine: `disabled→preparing` (no gate), `preparing→active`/`suspended→active` (all activation gates must pass), `preparing→disabled` (cancel), `active→suspended`. Every other transition rejected. `checkActivationGates()` always includes a hardcoded `phase_1b_1c_tooling_available` gate that never passes in Phase 1A — `activate()`/`resume()` are structurally incapable of succeeding, by design (proven in `InventorySettingsLifecycleServiceTest`, not just asserted).
- `WarehouseService` — create/update/`setDefault()`/activate/deactivate/delete, all company-scoped, all under `DB::transaction()` with row locks.
- `WarehouseBinService` — create/update/`setDefaultReceiving()`/`setDefaultShipping()`/activate/deactivate/delete. `setDefaultFlag()` locks the target bin, flips every other bin in the warehouse off, then the target on, inside one transaction.
- `CompanyInventoryCleanupService` — see §5.

## 5. Company provisioning and deletion

**Provisioning**: `CompanyObserver::created()` calls a new private `inventorySettings()` method, `InventorySetting::updateOrCreate(['company_id' => $company->id], ['lifecycle_state' => 'disabled'])`. No warehouse or product settings are auto-created — schema migrations and provisioning are schema-only, per the design's explicit instruction; only the guarded `inventory:prepare-company` command creates those, as a separate, later, explicit action.

**Provisioning atomicity (corrected after a real incident — see `phase-1a-database-incident.md`)**. Three distinct paths reach this hook, each with different guarantees:

1. **The two supported production controller paths** — `SuperAdmin\CompanyController::store()` and `SuperAdmin\CompanyRegisterController::store()`. Both now wrap their entire body (the `Company::save()` call that fires this observer, through to `DB::commit()`) in `DB::beginTransaction()`/`catch (\Throwable $e) { DB::rollback(); ...; return Reply::error(__('messages.errorOccured')); }`. `CompanyController::store()` did not have this catch before this correction; it now matches `CompanyRegisterController::store()`'s pattern exactly, and both catch `\Throwable` (not just `\Exception`, so a `TypeError` or other `Error` rolls back identically), log the full exception server-side, and never expose `$e->getMessage()` in the response. A failure anywhere in company creation through either path — including in this `inventorySettings()` call — now rolls back the company and everything provisioned alongside it (roles, currencies, ...), leaving nothing partial. Proven behaviorally (real HTTP request, real `\TypeError`, real no-leaked-text assertions), not just read from source — see `CompanyCreationFailureHandlingTest`.
2. **Unsupported raw model/console creation** — a direct `Company::create()`/`new Company()` call from a script, a console command, or `php artisan tinker`, with no controller-owned transaction around it. This still fires the observer and still has no transaction boundary of its own (a pre-existing characteristic, unchanged by this phase). A failure here can leave a company with earlier steps (roles, currencies) committed and `inventory_settings` missing — exactly what happened once during this engagement's own review process (a `tinker` command run without `APP_ENV=testing`, not a supported creation path; see the incident report). This is a known, accepted limitation of using raw model creation outside the two real controllers, not a defect to be "fixed" by making the legacy `CompanyObserver::created()` method atomic in isolation (judged broad restructuring, out of Phase 1A's scope).
3. **The guarded preparation command** as the supported detection/recovery mechanism for gap #2: any company with roles/currencies but no `inventory_settings` row is detectable via a simple `LEFT JOIN`/`whereNull` query (documented and tested in `CompanyProvisioningAtomicityTest`), and recoverable by running `inventory:prepare-company <id>`, which backfills the missing row idempotently.

**Deletion**: `CompanyObserver::deleting()` calls `CompanyInventoryCleanupService::prepareForDeletion()` as its first line. Policy: no `inventory_settings` row → unaffected (legacy behavior unchanged); `disabled` + no ledger history → automatic cleanup (deletes `product_inventory_settings`, `inventory_settings`, `warehouse_bins`, `warehouses`, in that dependency-safe order, inside one transaction) then lets deletion proceed; `preparing` → rejected, must cancel first; `active`/`suspended` → rejected outright, no override. All four branches verified against a real `Company::delete()` call, not just read from source (`CompanyDeletionCompatibilityTest`).

**Operational consequence discovered during implementation, not anticipated in the design**: because every company now carries an `inventory_settings` row with a `RESTRICT` FK to `companies`, any pre-existing code that deletes a company via a raw/bulk query-builder statement (bypassing Eloquent's `deleting` event, e.g. `DB::table('companies')->delete()`) now fails outright. Four pre-existing test files used this pattern in their cleanup helpers; all four were fixed to delete via the Eloquent model instead (see `phase-1a-test-report.md` §4). No production code path uses this pattern (confirmed by search) — the RESTRICT FK's app-wide reach is currently confined to test fixtures, not shipped controllers.

## 6. Preparation command

`app/Console/Commands/PrepareCompanyForInventory.php` — `inventory:prepare-company {company} {--dry-run}`. Computes a plan (`buildPlan()`) shared by both dry-run reporting and the real transactional write, so the two can never disagree. Creates the `MAIN` warehouse (if absent), a `disabled` `inventory_settings` row (if absent), and `product_inventory_settings` rows for every currently stock-tracked product not already prepared — halting (skipping, not aborting the run) any product with a missing or cross-company `unit_id`. Idempotent: a second run is a no-op. Not gated by `DatabaseSafetyGuard` — it only ever creates rows, never destructive.

## 7. UI, routes, permissions

New permission `manage_inventory_settings` added to `App\Models\Module::MODULE_LIST` (seeded via the existing, already-idempotent `ModulePermissionSeeder`). Routes registered in `routes/web-settings.php` under the existing `account/settings` group: `inventory-settings.*`, `warehouses.*` (resource + activate/deactivate/set_default), `warehouse-bins.*` (nested under a warehouse, + set_default_receiving/shipping), `product-inventory-settings.{edit,update}`.

UI follows this app's established tab-switching AJAX settings-page pattern (matching `InvoiceSettingController`/`invoice-settings/index.blade.php`): `InventorySettingController::index()` serves three tabs (Status, Warehouses, Products) via `?tab=`, returning `{status, html, activeTab}` JSON on AJAX requests and a full page otherwise. Warehouse/bin CRUD and product-inventory-setting editing use modal forms matching the existing `x-form`/`$.easyAjax`/`$.ajaxModal` conventions used throughout the rest of the settings area. New views under `resources/views/inventory-settings/`. New sidebar entry added to `resources/views/components/setting-sidebar.blade.php`, gated on the new permission. No stock-quantity, opening-balance, batch/serial, or GST/location-registration UI exists, per the explicit exclusions.

## 8. Deviations from the original design, and why

- **`WarehouseBinService::setDefaultFlag()` and `WarehouseService::setDefault()` now pass a retry-attempts count to `DB::transaction()`** (5, matching `DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS`). Not in the original design. Discovered via real multi-process concurrency testing: `setDefaultFlag()`'s "lock target bin, then bulk-update every other bin in the warehouse" shape is a textbook InnoDB lock-ordering deadlock when two calls target different bins in the same warehouse concurrently — confirmed reproducible under real load, fixed, and re-verified stable across 4 subsequent runs. See `phase-1a-test-report.md` §3.
- **Four pre-existing test files' cleanup helpers changed** from raw/bulk company deletion to Eloquent-model deletion, per §5 above.
- Everything else matches the approved Revision 3 design as implemented; no other functional deviations.

## 9. Known MariaDB behavior discovered during implementation

A real, reproducible MariaDB 10.4.32 InnoDB quirk: bulk-deleting rows from a table with `ON DELETE CASCADE` to `companies` (e.g. `DELETE FROM currencies WHERE company_id IN (...)`) can spuriously fail with SQLSTATE 23000/error 1451 ("cannot delete a parent row"), misattributed to an unrelated `RESTRICT` foreign key on a *different* child table of `companies` (e.g. `inventory_settings`/`warehouses`), even though `companies` itself is never touched. Confirmed **not** to affect deletion by primary key (`Currency::destroy($id)`, the real `CurrencySettingController::destroy()` code path, and `Company::delete()` itself both work correctly) — only bulk deletes filtered by the foreign-key column itself are affected, a pattern real application code does not use but some test cleanup helpers did. Documented in `PurchaseVendorItemsBackfillMigrationTest.php`'s tearDown() comment and in `phase-1a-test-report.md` §4.
