<?php

use App\Models\Company;
use App\Models\Module;
use App\Models\Permission;
use App\Models\PermissionRole;
use App\Models\PermissionType;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPermission;
use App\Scopes\CompanyScope;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1A deployment defect
 * (docs/erp/phase-1/phase-1a-inventory-permission-provisioning.md):
 * `manage_inventory_settings` was added to Module::MODULE_LIST
 * (app/Models/Module.php) so that new companies pick it up automatically
 * via CompanyObserver::roles() - which grants every row currently
 * present in the `permissions` table to a brand-new company's admin
 * role - but no migration or seeder ever inserted the `permissions` row
 * itself, or backfilled it onto companies that already existed before
 * Phase 1A shipped. The Inventory Settings menu item and every
 * inventory-settings route were therefore unreachable for every
 * pre-existing company's administrator, with no error - the permission
 * simply never existed to check against.
 *
 * Deliberately data-only (no schema change). Deliberately does NOT read
 * its module/permission definition from Module::MODULE_LIST at runtime -
 * the constants below are a point-in-time snapshot of that entry as it
 * existed when this migration was written. A migration's behavior must
 * be a historical fact: if Module::MODULE_LIST is ever edited or removed
 * later (a rename, a display_name wording change, a different
 * allowed_permissions value), this already-applied migration must keep
 * doing exactly what it always did - never silently reinterpret itself
 * against a changed source of truth, and never silently return/no-op
 * just because that source changed shape.
 *
 * Idempotency and duplicate-prevention are backed by real DB constraints,
 * not just application-level checks:
 * - permissions.name is UNIQUE (2026_04_16_071509_optimize_user_permissions_table.php)
 * - permission_role has a composite PRIMARY KEY on (permission_id, role_id)
 * - user_permissions has a UNIQUE KEY on (user_id, permission_id)
 *   (2026_04_16_072203_optimize_user_permissions_table_step_2.php)
 * `firstOrCreate()` against each of those natural keys means a rerun
 * finds the existing row and does not touch it - so a role or user whose
 * permission_type_id was deliberately changed after this migration's
 * first run (e.g. an operator later revoking access for one admin) is
 * never overwritten by a later rerun.
 *
 * Atomicity: the whole of up() - module resolution, permission
 * resolution, and every company's role/user grants - runs inside a
 * single DB::transaction(). A failure processing any one company (a
 * constraint violation, a data anomaly) rolls back everything else this
 * run already did in the same transaction, including the module/
 * permission rows themselves - never a partially-provisioned outcome.
 * Cache invalidation happens strictly after that transaction returns
 * (i.e. after a successful commit - an exception inside never reaches
 * this code at all), so a rolled-back grant can never leave a cache
 * entry claiming access that was never actually persisted.
 *
 * Grant model (see phase-1a-inventory-permission-provisioning.md for the
 * full audit trail): mirrors the same shape CompanyObserver::roles()
 * already uses for brand-new companies, and the same shape
 * Modules/Purchase's own
 * 2023_05_03_112230_add_role_and_permission_in_permission_table.php used
 * to backfill an existing permission onto existing companies - grant
 * `all` on the company's `admin`-named Role (there can be more than one
 * administrator user attached to it - App\Models\User::allAdmins() is
 * the app's own established lookup for "every admin user of a company",
 * already reused by that same Purchase precedent). Employee/client roles
 * are deliberately left untouched: nothing in the existing "grant a new
 * permission to admin" precedent grants it to them, and doing so is not
 * needed to fix the reported defect. No company, role, user,
 * permission-type, or module ID is ever hardcoded - every ID used is
 * resolved by name/relationship at runtime.
 */
return new class extends Migration
{
    // --- Snapshot of app/Models/Module.php's 'inventory' MODULE_LIST
    // entry as it existed when this migration was written. See the
    // class docblock above for why this is a literal snapshot, not a
    // runtime read of Module::MODULE_LIST. ---
    private const MODULE_NAME = 'inventory';

    private const MODULE_DESCRIPTION = null;

    private const MODULE_IS_SUPERADMIN = 0;

    private const PERMISSION_NAME = 'manage_inventory_settings';

    private const PERMISSION_DISPLAY_NAME = 'Manage Inventory Settings';

    private const PERMISSION_IS_CUSTOM = 1;

    // Literal snapshot of Permission::ALL_NONE's value at the time this
    // migration was written (app/Models/Module.php's own inventory entry
    // uses that same constant) - not a reference to the constant itself,
    // so a future change to Permission::ALL_NONE cannot alter what this
    // already-applied migration is recorded as having done.
    private const PERMISSION_ALLOWED_PERMISSIONS = '{"all":4, "none":5}';

    public function up(): void
    {
        $grantedUserIds = [];

        DB::transaction(function () use (&$grantedUserIds) {
            $module = $this->resolveModule();
            $permission = $this->resolvePermission($module);

            foreach (Company::all() as $company) {
                $grantedUserIds = array_merge(
                    $grantedUserIds,
                    $this->grantToCompanyAdministrators($company, $permission)
                );
            }
        });

        // Cache invalidation only after the transaction above has
        // returned - which only happens on a successful commit; an
        // exception inside it propagates out of DB::transaction() and
        // this code is never reached, so a rolled-back run never clears
        // (or claims) a cache entry for a grant that was not persisted.
        foreach (array_unique($grantedUserIds) as $userId) {
            cache()->forget('permission-' . self::PERMISSION_NAME . '-' . $userId);
            cache()->forget('sidebar_user_perms_' . $userId);
        }
    }

    private function resolveModule(): Module
    {
        $module = Module::withoutGlobalScopes()->firstOrCreate(
            ['module_name' => self::MODULE_NAME],
            [
                'description' => self::MODULE_DESCRIPTION,
                'is_superadmin' => self::MODULE_IS_SUPERADMIN,
            ]
        );

        if ((int) $module->is_superadmin !== self::MODULE_IS_SUPERADMIN) {
            throw new RuntimeException(sprintf(
                'Module "%s" already exists with is_superadmin=%d, expected %d. Refusing to provision automatically - resolve the module identity mismatch first.',
                self::MODULE_NAME,
                $module->is_superadmin,
                self::MODULE_IS_SUPERADMIN
            ));
        }

        return $module;
    }

    private function resolvePermission(Module $module): Permission
    {
        $permission = Permission::firstOrCreate(
            ['name' => self::PERMISSION_NAME],
            [
                'module_id' => $module->id,
                'display_name' => self::PERMISSION_DISPLAY_NAME,
                'is_custom' => self::PERMISSION_IS_CUSTOM,
                'allowed_permissions' => self::PERMISSION_ALLOWED_PERMISSIONS,
            ]
        );

        // permissions.name is globally unique, so a pre-existing row can
        // only ever belong to the module we just resolved above - but
        // never silently assume that; fail loudly rather than grant
        // against the wrong module if this invariant is ever broken.
        if ((int) $permission->module_id !== (int) $module->id) {
            throw new RuntimeException(sprintf(
                'Permission "%s" already exists under module_id %d, not the resolved "%s" module_id %d. Refusing to grant automatically - resolve the module/permission mismatch first.',
                self::PERMISSION_NAME,
                $permission->module_id,
                self::MODULE_NAME,
                $module->id
            ));
        }

        return $permission;
    }

    /**
     * @return int[] admin user IDs granted (or already holding) the
     *               permission - returned so up() can clear their
     *               permission caches once, strictly after commit.
     */
    private function grantToCompanyAdministrators(Company $company, Permission $permission): array
    {
        // withoutGlobalScope(CompanyScope::class): required in migration
        // context - see the standing warning in app/Scopes/CompanyScope.php
        // ("We need to be extra careful with migrations...").
        $adminRoles = Role::withoutGlobalScope(CompanyScope::class)
            ->where('name', 'admin')
            ->where('company_id', $company->id)
            ->get();

        foreach ($adminRoles as $adminRole) {
            PermissionRole::firstOrCreate(
                ['permission_id' => $permission->id, 'role_id' => $adminRole->id],
                ['permission_type_id' => PermissionType::ALL]
            );
        }

        // User::allAdmins() - the app's own established "every admin user
        // of a company" lookup (App\Models\User), not a single assumed
        // administrator or a hardcoded email.
        $grantedUserIds = [];

        foreach (User::allAdmins($company->id) as $adminUser) {
            UserPermission::firstOrCreate(
                ['permission_id' => $permission->id, 'user_id' => $adminUser->id],
                ['permission_type_id' => PermissionType::ALL]
            );

            $grantedUserIds[] = $adminUser->id;
        }

        return $grantedUserIds;
    }

    /**
     * Intentionally forward-only. Reversing this migration would mean
     * deciding, for every company, whether its admin role's current
     * `manage_inventory_settings` grant is still exactly what this
     * migration created - but an operator may have since revoked it for
     * one admin, customised it, or added a new admin user who was
     * granted it by the normal CompanyObserver::roles() path instead of
     * by this migration. There is no column or flag anywhere in
     * permission_role/user_permissions distinguishing "granted by this
     * migration" from "granted by any other path", so any automated
     * rollback would risk deleting a grant this migration did not create
     * and can no longer prove it created. Removing the permission/module
     * rows themselves would be worse - it would silently revoke access
     * for every admin, including ones who never depended on this
     * migration, and including admins added by entirely separate,
     * later, operator-managed actions. If this grant must ever be
     * undone, do it explicitly and deliberately (a reviewed,
     * company-scoped operation), not via `migrate:rollback`.
     */
    public function down(): void
    {
    }
};
