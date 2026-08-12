<?php

namespace Tests\Feature\Inventory;

use App\Models\Company;
use App\Models\Module;
use App\Models\Permission;
use App\Models\PermissionRole;
use App\Models\PermissionType;
use App\Models\Role;
use App\Models\User;
use App\Models\UserAuth;
use App\Models\UserPermission;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * hotfix/phase-1a-inventory-permission-provisioning
 * (docs/erp/phase-1/phase-1a-inventory-permission-provisioning.md).
 *
 * Reproduces and proves the fix for the real deployment defect found
 * during Phase 1A manual UI testing: Module::MODULE_LIST declares
 * `manage_inventory_settings`, but nothing ever inserted that row into
 * the live `permissions` table or backfilled it onto any company that
 * existed before Phase 1A shipped - so the Inventory Settings menu item
 * and every inventory-settings route were unreachable for every
 * pre-existing administrator, with no error.
 *
 * These tests run the real migration file's up()/down() directly - the
 * same technique PurchaseVendorItemsBackfillMigrationTest and
 * CompositeIndexMigrationGuardsTest already use in this repository - so
 * this is testing the actual migration, not a reimplementation of its
 * logic. Safe under DatabaseTransactions (unlike those two): this
 * migration is pure DML (firstOrCreate() calls), no DDL, so a rollback
 * genuinely undoes everything it does.
 *
 * By the time any test method here runs, this migration has already
 * been applied once as part of civicdemo_test's own baseline schema -
 * meaning the permission already exists for the whole test run. Each
 * test that needs to reproduce the "pre-existing tenant" gap does so
 * explicitly, by deleting the Module row (which cascades to Permission,
 * permission_role, and user_permissions for it - permissions.module_id
 * and permission_role/user_permissions.permission_id are all defined
 * ON DELETE CASCADE) before re-running the migration - reproducing
 * exactly the "before this migration ever ran" state for whichever
 * companies are involved in that specific test, without needing a full
 * migrate:fresh per test.
 */
class InventoryPermissionProvisioningTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION_PATH = __DIR__ . '/../../../database/migrations/'
        . '2026_08_12_090008_provision_inventory_settings_permission.php';

    private const PERMISSION_NAME = 'manage_inventory_settings';

    private function migration()
    {
        return require self::MIGRATION_PATH;
    }

    /**
     * Deletes the Module row (cascading to Permission, permission_role,
     * user_permissions), simulating "this migration has never run" -
     * regardless of how many companies/roles/users already exist.
     */
    private function eraseInventoryPermissionEntirely(): void
    {
        Module::withoutGlobalScopes()->where('module_name', 'inventory')->delete();

        $this->assertNull(
            Permission::where('name', self::PERMISSION_NAME)->first(),
            'Deleting the inventory Module row must cascade-delete its Permission row.'
        );
    }

    /**
     * Mirrors RestApiAuthenticationTest::createCompanyWithAdmin() - the
     * established pattern in this repository for a real, independent
     * second tenant in tests. Company::create() auto-provisions the
     * admin/employee/client roles via CompanyObserver::created(); the
     * admin User + UserAuth + role attachment are created explicitly
     * here, same as that precedent.
     */
    private function createCompanyWithAdmin(string $label): array
    {
        $company = Company::create([
            'company_name' => 'InvPermTest ' . $label . ' ' . uniqid(),
            'company_email' => 'inv-perm-' . strtolower($label) . '-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        $adminRole = Role::withoutGlobalScopes()->where('name', 'admin')->where('company_id', $company->id)->firstOrFail();

        $admin = new User();
        $admin->name = 'Admin ' . $label;
        $admin->company_id = $company->id;
        $admin->email = 'admin-' . strtolower($label) . '-' . uniqid() . '@example.com';
        $admin->gender = 'male';
        $admin->save();

        $userAuth = UserAuth::create(['email' => $admin->email, 'password' => bcrypt('123456')]);
        $admin->user_auth_id = $userAuth->id;
        $admin->saveQuietly();
        $admin->roles()->attach($adminRole->id);
        // Mirrors CompanyRegisterController::addUser()'s own post-attach
        // sync step - copies the role's current PermissionRole grants
        // onto this specific user's user_permissions rows. Without this,
        // roles()->attach() alone leaves user_permissions empty, which is
        // not how a real admin user ends up permissioned in this app.
        $admin->assignUserRolePermission($adminRole->id);

        return compact('company', 'admin', 'userAuth', 'adminRole');
    }

    private function addSecondAdmin(Company $company, Role $adminRole, string $label): User
    {
        $admin = new User();
        $admin->name = 'Second Admin ' . $label;
        $admin->company_id = $company->id;
        $admin->email = 'admin2-' . strtolower($label) . '-' . uniqid() . '@example.com';
        $admin->gender = 'male';
        $admin->save();

        $userAuth = UserAuth::create(['email' => $admin->email, 'password' => bcrypt('123456')]);
        $admin->user_auth_id = $userAuth->id;
        $admin->saveQuietly();
        $admin->roles()->attach($adminRole->id);
        $admin->assignUserRolePermission($adminRole->id);

        return $admin;
    }

    private function createEmployeeFor(Company $company, string $label): User
    {
        $employeeRole = Role::withoutGlobalScopes()->where('name', 'employee')->where('company_id', $company->id)->firstOrFail();

        $employee = new User();
        $employee->name = 'Employee ' . $label;
        $employee->company_id = $company->id;
        $employee->email = 'employee-' . strtolower($label) . '-' . uniqid() . '@example.com';
        $employee->gender = 'male';
        $employee->save();

        $userAuth = UserAuth::create(['email' => $employee->email, 'password' => bcrypt('123456')]);
        $employee->user_auth_id = $userAuth->id;
        $employee->saveQuietly();
        $employee->roles()->attach($employeeRole->id);
        $employee->assignUserRolePermission($employeeRole->id);

        return $employee;
    }

    private function grantedAll(int $permissionId, int $roleId): bool
    {
        return (int) PermissionRole::where('permission_id', $permissionId)
            ->where('role_id', $roleId)
            ->value('permission_type_id') === PermissionType::ALL;
    }

    private function userGrantedAll(int $permissionId, int $userId): bool
    {
        return (int) UserPermission::where('permission_id', $permissionId)
            ->where('user_id', $userId)
            ->value('permission_type_id') === PermissionType::ALL;
    }

    // --- 1. Upgrade from the current Phase 1A schema ---

    public function test_upgrade_from_current_schema_provisions_module_and_permission(): void
    {
        ['company' => $companyA, 'admin' => $adminA, 'adminRole' => $roleA] = $this->createCompanyWithAdmin('A');
        ['company' => $companyB, 'admin' => $adminB, 'adminRole' => $roleB] = $this->createCompanyWithAdmin('B');

        // Simulate "Phase 1A shipped, this hotfix has not run yet" -
        // erase every trace of the permission for every company,
        // including the two just created above.
        $this->eraseInventoryPermissionEntirely();

        $this->assertFalse($this->grantedAll(0, $roleA->id)); // sanity: nothing to find

        $this->migration()->up();

        $module = Module::withoutGlobalScopes()->where('module_name', 'inventory')->first();
        $this->assertNotNull($module, 'Migration must create the inventory Module row.');

        $permission = Permission::where('name', self::PERMISSION_NAME)->first();
        $this->assertNotNull($permission, 'Migration must create the manage_inventory_settings Permission row.');
        $this->assertSame($module->id, $permission->module_id);
        $this->assertSame(1, (int) $permission->is_custom);
        $this->assertSame(Permission::ALL_NONE, $permission->allowed_permissions);
        $this->assertSame('Manage Inventory Settings', $permission->display_name);

        $this->assertTrue($this->grantedAll($permission->id, $roleA->id));
        $this->assertTrue($this->grantedAll($permission->id, $roleB->id));
    }

    // --- 2. Every existing tenant admin receives the intended access ---

    public function test_every_existing_tenant_admin_receives_intended_access_including_multiple_admins(): void
    {
        ['company' => $company, 'admin' => $firstAdmin, 'adminRole' => $adminRole] = $this->createCompanyWithAdmin('Multi');
        $secondAdmin = $this->addSecondAdmin($company, $adminRole, 'Multi');

        $this->eraseInventoryPermissionEntirely();
        $this->migration()->up();

        $permission = Permission::where('name', self::PERMISSION_NAME)->firstOrFail();

        $this->assertTrue($this->grantedAll($permission->id, $adminRole->id));
        $this->assertTrue(
            $this->userGrantedAll($permission->id, $firstAdmin->id),
            'Do not assume a single administrator - the first admin user must be granted.'
        );
        $this->assertTrue(
            $this->userGrantedAll($permission->id, $secondAdmin->id),
            'Do not assume a single administrator - a second admin user on the same role must also be granted.'
        );
    }

    // --- 3. Two tenants are isolated ---

    public function test_two_tenants_are_isolated(): void
    {
        ['company' => $companyA, 'admin' => $adminA, 'adminRole' => $roleA] = $this->createCompanyWithAdmin('IsoA');
        ['company' => $companyB, 'admin' => $adminB, 'adminRole' => $roleB] = $this->createCompanyWithAdmin('IsoB');

        $this->eraseInventoryPermissionEntirely();
        $this->migration()->up();

        $permission = Permission::where('name', self::PERMISSION_NAME)->firstOrFail();

        $this->assertTrue($this->grantedAll($permission->id, $roleA->id));
        $this->assertTrue($this->grantedAll($permission->id, $roleB->id));

        $this->assertNotSame($roleA->id, $roleB->id);
        $this->assertNotSame($companyA->id, $companyB->id);

        // Company A's grant row must reference only company A's role, never company B's.
        $rowsForRoleA = PermissionRole::where('permission_id', $permission->id)->where('role_id', $roleA->id)->count();
        $rowsForRoleB = PermissionRole::where('permission_id', $permission->id)->where('role_id', $roleB->id)->count();
        $this->assertSame(1, $rowsForRoleA);
        $this->assertSame(1, $rowsForRoleB);

        $this->assertTrue($this->userGrantedAll($permission->id, $adminA->id));
        $this->assertTrue($this->userGrantedAll($permission->id, $adminB->id));
    }

    // --- 4. Rerunning is idempotent ---

    public function test_rerunning_the_migration_is_idempotent(): void
    {
        ['adminRole' => $adminRole, 'admin' => $admin] = $this->createCompanyWithAdmin('Idem');

        $this->eraseInventoryPermissionEntirely();

        $this->migration()->up();
        $permission = Permission::where('name', self::PERMISSION_NAME)->firstOrFail();
        $roleRowId = PermissionRole::where('permission_id', $permission->id)->where('role_id', $adminRole->id)->first();
        $userRowId = UserPermission::where('permission_id', $permission->id)->where('user_id', $admin->id)->value('id');

        $moduleCountAfterFirst = Module::withoutGlobalScopes()->where('module_name', 'inventory')->count();
        $permissionCountAfterFirst = Permission::where('name', self::PERMISSION_NAME)->count();

        $this->migration()->up();

        $this->assertSame($moduleCountAfterFirst, Module::withoutGlobalScopes()->where('module_name', 'inventory')->count());
        $this->assertSame($permissionCountAfterFirst, Permission::where('name', self::PERMISSION_NAME)->count());
        $this->assertSame(1, PermissionRole::where('permission_id', $permission->id)->where('role_id', $adminRole->id)->count());
        $this->assertSame(1, UserPermission::where('permission_id', $permission->id)->where('user_id', $admin->id)->count());

        // Same physical row, not deleted-and-recreated.
        $this->assertSame(
            $userRowId,
            UserPermission::where('permission_id', $permission->id)->where('user_id', $admin->id)->value('id')
        );
    }

    // --- 5. Customized permissions are preserved ---

    public function test_customized_permission_choices_are_preserved_across_a_rerun(): void
    {
        ['adminRole' => $adminRole, 'admin' => $admin] = $this->createCompanyWithAdmin('Custom');

        $this->eraseInventoryPermissionEntirely();
        $this->migration()->up();

        $permission = Permission::where('name', self::PERMISSION_NAME)->firstOrFail();

        // An operator deliberately revokes it for this one admin after
        // the first grant - this must never be silently reasserted.
        UserPermission::where('permission_id', $permission->id)->where('user_id', $admin->id)
            ->update(['permission_type_id' => PermissionType::NONE]);
        PermissionRole::where('permission_id', $permission->id)->where('role_id', $adminRole->id)
            ->update(['permission_type_id' => PermissionType::NONE]);

        $this->migration()->up();

        $this->assertSame(
            PermissionType::NONE,
            (int) UserPermission::where('permission_id', $permission->id)->where('user_id', $admin->id)->value('permission_type_id'),
            'A rerun must never overwrite a permission_type_id an operator changed after the first grant.'
        );
        $this->assertSame(
            PermissionType::NONE,
            (int) PermissionRole::where('permission_id', $permission->id)->where('role_id', $adminRole->id)->value('permission_type_id'),
            'A rerun must never overwrite a role-level permission_type_id an operator changed after the first grant.'
        );
    }

    // --- 6. New-company provisioning receives the permission ---

    public function test_new_company_provisioning_receives_the_permission_via_the_existing_company_observer_path(): void
    {
        // Deliberately does NOT call the migration here - only confirms
        // the permission row exists (it does, from civicdemo_test's own
        // baseline schema), then proves CompanyObserver::roles() alone -
        // completely unmodified by this hotfix - now grants it to a
        // brand-new company automatically, because it grants every
        // permission that already exists in the `permissions` table.
        $this->assertNotNull(Permission::where('name', self::PERMISSION_NAME)->first());

        ['adminRole' => $adminRole, 'admin' => $admin] = $this->createCompanyWithAdmin('NewCo');

        $permission = Permission::where('name', self::PERMISSION_NAME)->firstOrFail();

        $this->assertTrue(
            $this->grantedAll($permission->id, $adminRole->id),
            'A brand-new company\'s admin role must receive the permission automatically once the permission row exists - no extra migration work needed per company.'
        );
        $this->assertTrue($this->userGrantedAll($permission->id, $admin->id));
    }

    // --- 7. Non-admin roles do not receive access automatically ---

    public function test_non_admin_roles_do_not_receive_access_from_this_migration(): void
    {
        ['company' => $company] = $this->createCompanyWithAdmin('NonAdmin');

        $this->eraseInventoryPermissionEntirely();
        $this->migration()->up();

        $permission = Permission::where('name', self::PERMISSION_NAME)->firstOrFail();

        $employeeRole = Role::withoutGlobalScopes()->where('name', 'employee')->where('company_id', $company->id)->firstOrFail();
        $clientRole = Role::withoutGlobalScopes()->where('name', 'client')->where('company_id', $company->id)->firstOrFail();

        $this->assertFalse(
            PermissionRole::where('permission_id', $permission->id)->where('role_id', $employeeRole->id)->exists(),
            'This migration must never grant the permission to the employee role.'
        );
        $this->assertFalse(
            PermissionRole::where('permission_id', $permission->id)->where('role_id', $clientRole->id)->exists(),
            'This migration must never grant the permission to the client role.'
        );
    }

    // --- 8. Duplicate records are impossible ---

    public function test_duplicate_records_are_impossible(): void
    {
        ['adminRole' => $adminRole, 'admin' => $admin] = $this->createCompanyWithAdmin('Dup');

        $this->eraseInventoryPermissionEntirely();
        $this->migration()->up();
        $this->migration()->up();

        $permission = Permission::where('name', self::PERMISSION_NAME)->firstOrFail();

        $this->assertSame(1, Module::withoutGlobalScopes()->where('module_name', 'inventory')->count());
        $this->assertSame(1, Permission::where('name', self::PERMISSION_NAME)->count());
        $this->assertSame(1, PermissionRole::where('permission_id', $permission->id)->where('role_id', $adminRole->id)->count());
        $this->assertSame(1, UserPermission::where('permission_id', $permission->id)->where('user_id', $admin->id)->count());

        // Prove the guarantee is a real DB constraint, not just this
        // migration's own care: a raw duplicate insert must fail.
        $this->expectException(QueryException::class);
        DB::table('user_permissions')->insert([
            'user_id' => $admin->id,
            'permission_id' => $permission->id,
            'permission_type_id' => PermissionType::NONE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // --- 9. Menu/routes become visible and authorized through real middleware ---

    public function test_admin_gains_real_http_access_after_migration_runs(): void
    {
        ['admin' => $admin, 'userAuth' => $userAuth] = $this->createCompanyWithAdmin('Http');

        $this->eraseInventoryPermissionEntirely();

        // Before the fix: the route must reject even a real admin, because
        // the permission does not exist at all yet.
        $this->actingAs($userAuth)->get('/');
        $before = $this->get(route('inventory-settings.index', ['tab' => 'status']), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);
        $before->assertForbidden();

        $this->migration()->up();

        // Same session, same user, no other change - proves the fix is
        // the migration, not test setup.
        $after = $this->get(route('inventory-settings.index', ['tab' => 'status']), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);
        $after->assertOk();
        $after->assertJsonPath('status', 'success');

        // The Settings sidebar's inventory-settings link is gated by the
        // exact same permission() check - render it directly with this
        // now-authenticated session and confirm the link is present.
        $sidebarHtml = view('components.setting-sidebar', ['activeMenu' => null])->render();
        $this->assertStringContainsString(route('inventory-settings.index'), $sidebarHtml);
    }

    // --- 10. Unauthorized users remain blocked ---

    public function test_unauthorized_employee_remains_blocked_after_migration_runs(): void
    {
        ['company' => $company] = $this->createCompanyWithAdmin('Blocked');
        $employee = $this->createEmployeeFor($company, 'Blocked');
        $employeeUserAuth = UserAuth::findOrFail($employee->user_auth_id);

        $this->eraseInventoryPermissionEntirely();
        $this->migration()->up();

        $this->actingAs($employeeUserAuth)->get('/');
        $response = $this->get(route('inventory-settings.index', ['tab' => 'status']), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);

        $response->assertForbidden();
    }

    // --- 11. Rollback behavior matches documented policy ---

    public function test_down_is_a_documented_no_op(): void
    {
        ['adminRole' => $adminRole, 'admin' => $admin] = $this->createCompanyWithAdmin('Rollback');

        $this->eraseInventoryPermissionEntirely();
        $this->migration()->up();

        $permission = Permission::where('name', self::PERMISSION_NAME)->firstOrFail();
        $moduleId = $permission->module_id;

        $this->migration()->down();

        $this->assertNotNull(Module::withoutGlobalScopes()->find($moduleId), 'down() must be forward-only - it must not remove the module.');
        $this->assertNotNull(Permission::where('name', self::PERMISSION_NAME)->first(), 'down() must be forward-only - it must not remove the permission.');
        $this->assertTrue($this->grantedAll($permission->id, $adminRole->id), 'down() must not remove any role grant it is unable to prove it created.');
        $this->assertTrue($this->userGrantedAll($permission->id, $admin->id), 'down() must not remove any user grant it is unable to prove it created.');
    }

    public function test_down_does_not_revoke_a_grant_added_by_a_later_operator_managed_action(): void
    {
        ['company' => $company, 'adminRole' => $adminRole, 'admin' => $firstAdmin] = $this->createCompanyWithAdmin('LaterGrant');

        $this->eraseInventoryPermissionEntirely();
        $this->migration()->up();

        $permission = Permission::where('name', self::PERMISSION_NAME)->firstOrFail();

        // A second admin is attached to the company AFTER this
        // migration already ran, through the same real production path
        // (roles()->attach() + assignUserRolePermission()) - entirely
        // independent of this migration and everything it did.
        $laterAdmin = $this->addSecondAdmin($company, $adminRole, 'LaterGrant');
        $this->assertTrue($this->userGrantedAll($permission->id, $laterAdmin->id), 'Precondition: the later admin must actually be granted before down() runs.');

        $this->migration()->down();

        $this->assertTrue(
            $this->userGrantedAll($permission->id, $laterAdmin->id),
            'down() must not revoke a grant created by a later, independent action after this migration ran.'
        );
        $this->assertTrue($this->userGrantedAll($permission->id, $firstAdmin->id));
        $this->assertTrue($this->grantedAll($permission->id, $adminRole->id));
    }

    // --- 12. Provisioning is atomic ---

    public function test_a_failure_processing_any_company_rolls_back_the_entire_migration(): void
    {
        ['adminRole' => $roleA] = $this->createCompanyWithAdmin('AtomicA');
        ['adminRole' => $roleB] = $this->createCompanyWithAdmin('AtomicB');

        $this->eraseInventoryPermissionEntirely();

        // A surgical, PHP-level failure that fires only when a
        // permission_role row is about to be created for company B's
        // admin role - precisely simulating "processing succeeds for one
        // company, then fails for another, inside the same migration
        // run". Deliberately NOT a MySQL trigger/DDL: CREATE/DROP TRIGGER
        // auto-commit in MySQL/MariaDB regardless of any surrounding
        // transaction - found the hard way while writing this test, it
        // silently committed this test's own DatabaseTransactions-managed
        // transaction the moment the trigger was created, which both
        // broke the atomicity being tested (the migration's own
        // DB::transaction() was left as an orphaned SAVEPOINT against a
        // connection already back in autocommit mode) and leaked the
        // fixture companies/module row into civicdemo_test past
        // tearDown()'s rollback. A plain Eloquent `creating` listener
        // stays entirely within the PHP/Eloquent layer and issues no DDL,
        // so it cannot disturb the ambient transaction at all.
        $roleBId = (int) $roleB->id;

        PermissionRole::creating(function ($model) use ($roleBId) {
            if ((int) $model->role_id === $roleBId) {
                throw new \RuntimeException('Simulated failure for atomicity test');
            }
        });

        try {
            $threw = false;

            try {
                $this->migration()->up();
            } catch (\Throwable $e) {
                $threw = true;
            }

            $this->assertTrue($threw, 'The migration must propagate a failure that occurs while processing any company, not swallow it.');
        } finally {
            // Removes exactly the closure just registered above.
            // PermissionRoleObserver (app/Observers/PermissionRoleObserver.php)
            // is currently an empty class with no event methods at all, so
            // flushing and re-registering it is a safe, complete round
            // trip back to the app's normal boot state - not a permanent
            // change to global event listeners.
            PermissionRole::flushEventListeners();
            PermissionRole::observe(\App\Observers\PermissionRoleObserver::class);
        }

        // Nothing must survive - not company A's grant (inserted first,
        // inside the same transaction, before company B's insert threw),
        // not the module, not the permission itself. A partially-
        // provisioned outcome is exactly what this migration must never
        // produce.
        $this->assertNull(
            Module::withoutGlobalScopes()->where('module_name', 'inventory')->first(),
            'A failure processing any company must roll back the module row too - it must not be left behind from earlier in the same transaction.'
        );
        $this->assertNull(
            Permission::where('name', self::PERMISSION_NAME)->first(),
            'A failure processing any company must roll back the permission row too.'
        );
        $this->assertFalse(
            PermissionRole::where('role_id', $roleA->id)->whereHas('permission', fn ($q) => $q->where('name', self::PERMISSION_NAME))->exists(),
            'Company A\'s grant, even though it would have been inserted before company B\'s failure, must not survive the rollback.'
        );

        // Confirms the trigger itself is gone and a normal rerun now
        // succeeds cleanly - proving the failure was this test's own
        // injected trigger, not a side effect corrupting the schema.
        $this->migration()->up();
        $this->assertNotNull(Permission::where('name', self::PERMISSION_NAME)->first());
        $this->assertTrue($this->grantedAll(Permission::where('name', self::PERMISSION_NAME)->value('id'), $roleB->id));
    }
}
