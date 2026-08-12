# Phase 1A — Inventory Settings Permission Provisioning (hotfix)

Branch: `hotfix/phase-1a-inventory-permission-provisioning`, branched from `main` at `fcdb55a` (the Phase 1A merge commit). Fixes a real deployment defect found during Phase 1A manual UI testing: the Inventory Settings menu item and every inventory-settings route were unreachable for every company administrator, on every company, with no error message anywhere.

## 1. Root cause

`app/Models/Module.php`'s `Module::MODULE_LIST` declares a `manage_inventory_settings` permission under an `inventory` module entry. `App\Observers\CompanyObserver::roles()` grants every permission **currently present in the live `permissions` table** to a brand-new company's admin role automatically, at `PermissionType::ALL`. Combining those two facts, the intended mechanism was: once the permission row exists, every new company picks it up automatically, no per-company code required.

The gap: **nothing ever inserted the `permissions` row itself.** `Module::MODULE_LIST` is only ever read by `database/seeders/ModulePermissionSeeder.php`, which is not idempotent in a way safe to rerun against a live database (it unconditionally re-inserts the five `permission_types` rows with a plain `insert()`, not `firstOrCreate()`/`updateOrCreate()` — rerunning it would duplicate that table). No migration ever called it, and no dedicated migration ever inserted the `manage_inventory_settings` permission row directly. Consequences:

- Every company that existed **before** Phase 1A shipped never had the permission row to grant in the first place — `CompanyObserver::roles()` only grants what already exists at the moment a company is created, and cannot retroactively grant a permission that didn't exist yet when that company was created.
- `user()->permission('manage_inventory_settings')` (the check gating the sidebar link and every inventory-settings route, `InventorySettingController::authorizeManage()` and its siblings) queries `user_permissions` joined to `permissions` by name — with no `permissions` row at all, the query finds nothing and the check fails closed, identically to a user who was correctly denied access. There is no error, no log entry, no distinguishing signal between "denied by design" and "the permission was never provisioned."

This was discovered manually: an administrator on a pre-existing company could not see the Inventory Settings menu item at all.

## 2. Canonical permission/grant model

Established by auditing the existing seeders, migrations, and controllers (not assumed):

- `permissions.name` is **globally UNIQUE** (`2026_04_16_071509_optimize_user_permissions_table.php`) — a permission's identity is its name, not its `(module_id, name)` pair.
- `permission_role` has a composite **PRIMARY KEY** `(permission_id, role_id)` — one grant row per role, structurally.
- `user_permissions` has a **UNIQUE KEY** `(user_id, permission_id)` (`2026_04_16_072203_optimize_user_permissions_table_step_2.php`) — one grant row per user, structurally.
- Administrator roles are identified by `roles.name = 'admin'`, scoped by `company_id` — never by a literal role ID. Used identically by `CompanyObserver::roles()`, `EmployeePermissionSeeder`, `PermissionRole::insertModuleRolePermission()`, and the closest real precedent for backfilling an existing permission onto existing companies: `Modules/Purchase/Database/Migrations/2023_05_03_112230_add_role_and_permission_in_permission_table.php`.
- `App\Models\User::allAdmins($companyId)` is the application's own established "every admin user of a company" lookup (`withRole('admin')` scoped by `company_id`) — used by that same Purchase precedent. It correctly returns more than one user when a company has more than one administrator.
- `PermissionType::ALL` (id 4) is a pre-existing, ubiquitous convention across the whole codebase, not something this hotfix introduces.
- Package/module availability (`ModuleSetting`, `user_modules()`) does **not** gate this permission — every inventory-settings controller and the sidebar link check `manage_inventory_settings` only. No `ModuleSetting` rows are relevant here.

## 3. Migration behavior

`database/migrations/2026_08_12_090008_provision_inventory_settings_permission.php` — additive, data-only, no schema change.

**Historically deterministic, not read from `Module::MODULE_LIST` at runtime.** The module/permission definition (module name `inventory`; permission name `manage_inventory_settings`; display name `Manage Inventory Settings`; `is_custom = 1`; `allowed_permissions = '{"all":4, "none":5}'`) is snapshotted as literal class constants inside the migration itself. A migration's behavior must be a historical fact: if `Module::MODULE_LIST` is ever edited later (renamed, reworded, given a different `allowed_permissions` value), this already-applied migration must keep doing exactly what it always did. It never reads that array and never silently no-ops if a "definition" is missing, because there is no external definition to be missing.

**Identity is validated, not assumed.** Because `permissions.name` is globally unique, a pre-existing permission row named `manage_inventory_settings` can only ever belong to the module this migration resolves — but the migration checks this explicitly and throws a `RuntimeException` (aborting, rolling back) rather than silently granting against a mismatched module if that invariant is ever violated. The resolved `inventory` module row's `is_superadmin` flag is checked the same way.

**up(), in order:**

1. Resolve (or create) the `inventory` `Module` row.
2. Resolve (or create) the `manage_inventory_settings` `Permission` row under it.
3. For every `Company`, for every `admin`-named `Role` on it, for every admin `User` (`User::allAdmins()`): grant `PermissionType::ALL` via `firstOrCreate()` against the real unique keys above — never touches a row that already exists.

**down()** is intentionally a no-op — see §7.

## 4. Existing-company and future-company behavior

**Existing companies** (created before this migration runs, the actual defect being fixed): the migration iterates every `Company` row and grants the permission to its `admin` role and every admin user on it. Proven behaviorally by deleting the `Module` row (which cascades away `Permission`/`permission_role`/`user_permissions` for it, reproducing "this migration has never run") for real, pre-existing companies with real admin users, then re-running the migration and confirming the grant reappears — including a company with two administrators, proving neither a single administrator nor a specific company is assumed.

**Future companies**: no additional code is needed, and this migration adds none. Once the `permissions` row exists, the **already-existing, unmodified** `CompanyObserver::roles()` grants every permission currently in the `permissions` table — including this one — to a brand-new company's admin role automatically, the same way it already does for every other permission in the system. Proven by creating a new company (via the same `Company::create()` path used everywhere else in this codebase's tests) *without* invoking this migration and confirming its admin is granted automatically.

## 5. Idempotency and custom-grant preservation

Backed by real database constraints, not just application-level care: `firstOrCreate()` against `permissions.name` (unique), `permission_role`'s composite primary key, and `user_permissions`' unique key means a rerun finds any already-existing row and does not touch it. Consequences, each proven directly:

- Rerunning the migration twice produces identical row counts and the *same* physical row IDs (not deleted-and-recreated).
- If an operator deliberately changes a grant's `permission_type_id` after the first run (e.g. revoking access for one specific admin), a later rerun leaves that value exactly as the operator set it — the migration never resets it back.
- A raw, direct duplicate `INSERT` into `user_permissions` for the same `(user_id, permission_id)` pair is rejected by the database's own unique constraint (`QueryException`), independent of the migration's own care.

## 6. Transaction and failure behavior

The entirety of `up()` — module resolution, permission resolution, and every company's role/user grants — runs inside a single `DB::transaction()`. A failure processing any one company rolls back everything else that run already did in the same transaction, including the module and permission rows themselves: never a partially-provisioned outcome where some companies got the grant and others (or the permission row itself) did not.

Proven directly: a PHP-level `Eloquent::creating` listener injects a failure that fires only when a `permission_role` row is about to be created for one specific company's admin role (deliberately not a MySQL `TRIGGER` — `CREATE`/`DROP TRIGGER` are DDL and auto-commit in MySQL/MariaDB regardless of any surrounding transaction, which was found to silently break the *test's own* transactional isolation during development of this fix, not the migration's actual transaction boundary; see the test file's inline comment for the full account). With that listener installed, one company is processed successfully first, the second company's grant then throws, and after catching the propagated exception, neither company has any grant and neither the module nor the permission row exists — proving the earlier, already-"successful" work in the same transaction was rolled back too, not just the failing company's own insert.

**Cache invalidation happens strictly after a successful commit.** `up()` collects the IDs of all affected admin users during the transaction (every admin user processed for every company, whether this run created their grant or `firstOrCreate()` found it already present), then — only once `DB::transaction()` has returned normally, which cannot happen unless it committed — clears each of their two established permission-cache keys (`permission-manage_inventory_settings-{id}`, `sidebar_user_perms_{id}`). If the transaction rolls back, this code is never reached, so a rolled-back run can never clear (or imply) a cache entry for a grant that was never actually persisted.

## 7. Forward-only rollback rationale

`down()` is intentionally a no-op. There is no column or flag anywhere in `permission_role`/`user_permissions` distinguishing "granted by this migration" from "granted by any other path" — an operator may have since revoked the grant for one admin, customised it, or added a new administrator who was granted it by the ordinary `CompanyObserver::roles()` path instead of by this migration. An automated rollback cannot safely tell those apart, so it cannot identify what it alone is responsible for undoing without risking the deletion of a grant it did not create. Removing the `permission`/`module` rows themselves would be worse: it would silently revoke access for every administrator on every company, including ones who never depended on this migration at all.

Proven directly, two ways: (1) calling `down()` after `up()` leaves the module, permission, and every grant it created fully intact; (2) a second administrator is attached to a company **after** this migration already ran (through the same real production path, entirely independent of this migration), and calling `down()` afterward leaves that later, independently-created grant untouched as well — proving `down()`'s no-op behavior is not merely "does nothing to what I created" but genuinely "does nothing at all," regardless of what else may have touched the same permission since.

If this grant must ever be undone, it must be done explicitly and deliberately as a reviewed, company-scoped operation — never via `migrate:rollback`.

## 8. Deployment and verification steps

1. Review and merge this hotfix separately from any other in-progress branch.
2. Update local `main`.
3. Take a database backup of `civicdemo`.
4. `php artisan migrate --force` — an explicit CLI action against `civicdemo`'s real environment. Never triggered automatically from an HTTP request (see `docs/erp/phase-1/phase-1a-database-incident.md` for why that specific failure mode is a Phase 1A exit blocker already closed).
5. Read-only verification: confirm the `inventory` module row, the `manage_inventory_settings` permission row, and an `all`-type `permission_role`/`user_permissions` grant exist for every company's admin role and every admin user.
6. Clear the application permission cache through the supported command (`php artisan cache:clear`, the same mechanism `RolePermissionController::store()` already uses after a role-permission change).
7. A controlled UI smoke test as a real authenticated administrator: confirm the Inventory Settings menu item is visible and its routes are reachable.
8. Recreate/rebase the Phase 1B branch from the updated `main`.

## 9. Test evidence

`tests/Feature/Inventory/InventoryPermissionProvisioningTest.php` runs the real migration file's `up()`/`down()` directly (the same technique `PurchaseVendorItemsBackfillMigrationTest` and `CompositeIndexMigrationGuardsTest` already use in this repository), covering: upgrade-from-current-schema, multi-admin grant, two-tenant isolation, idempotent rerun, customization preservation, new-company auto-provisioning via the unmodified `CompanyObserver`, non-admin-role exclusion, database-level duplicate impossibility, atomic all-or-nothing failure behavior, a real HTTP 403→200 authorization transition through the actual middleware and routing stack (including the sidebar link itself appearing in rendered HTML), an unauthorized user remaining blocked, forward-only rollback, and rollback not disturbing a later, independently-created grant. See the hotfix's final report for exact pass counts and the full repository regression results.
