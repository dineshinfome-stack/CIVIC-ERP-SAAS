<?php

namespace Tests\Feature\Inventory;

use App\Models\Permission;
use App\Models\PermissionType;
use App\Models\Product;
use App\Models\User;
use App\Models\UserAuth;
use App\Models\UserPermission;
use Database\Seeders\ModulePermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Phase 1A Task 9 (docs/erp/phase-1/proposed-architecture.md). End-to-end
 * proof that the new inventory-settings UI/routes/permission wiring
 * actually works over real HTTP requests, not just "the controller
 * compiles" - every tab, every warehouse/bin CRUD action, and the
 * permission gate itself are exercised against a rendered response.
 *
 * Known, pre-existing, unrelated limitation: AccountBaseController's
 * constructor only sets $currentRouteName (read by sections/menu.blade.php,
 * the main authenticated sidebar) when app()->runningInConsole() is
 * false. Laravel's runningInConsole() checks PHP_SAPI === 'cli', which
 * is true for the entire `php artisan test` process even while
 * simulating an HTTP GET via $this->get() - so a *direct, non-AJAX*
 * full-page load of ANY settings page (verified identically reproducible
 * against the pre-existing, unrelated `taxes.index` route) fails under
 * this test runner. Real (non-CLI) requests are unaffected - PHP_SAPI is
 * 'fpm-fcgi'/'cli-server' there, not 'cli'. Fixing this would mean
 * editing AccountBaseController, a widely shared base class well outside
 * warehouse/inventory-settings UI, so it is deliberately left alone and
 * reported as a Phase 1A limitation rather than worked around here. This
 * suite instead verifies every tab through the same AJAX code path the
 * app's own tab-switching JS uses after the first load (see
 * inventory-settings/index.blade.php's `#editSettings .nav a` handler).
 */
class InventorySettingsUiSmokeTest extends TestCase
{
    use DatabaseTransactions;

    private function grantInventoryPermission(User $user): void
    {
        (new ModulePermissionSeeder())->run();

        $permission = Permission::where('name', 'manage_inventory_settings')->firstOrFail();

        UserPermission::updateOrCreate(
            ['user_id' => $user->id, 'permission_id' => $permission->id],
            ['permission_type_id' => PermissionType::ALL]
        );

        cache()->forget('permission-manage_inventory_settings-' . $user->id);
    }

    private function revokeInventoryPermission(User $user): void
    {
        $permission = Permission::where('name', 'manage_inventory_settings')->first();

        if ($permission !== null) {
            UserPermission::where('user_id', $user->id)->where('permission_id', $permission->id)->delete();
        }

        cache()->forget('permission-manage_inventory_settings-' . $user->id);
    }

    private function actingAsAdminWithInventoryPermission(): User
    {
        $adminUser = User::where('email', 'admin@example.com')->firstOrFail();
        $adminUserAuth = UserAuth::findOrFail($adminUser->user_auth_id);

        $this->grantInventoryPermission($adminUser);

        // This fixture company predates Phase 1A, so it has no
        // inventory_settings row yet - exactly the real-world situation
        // Task 6's guarded, idempotent preparation command exists for.
        Artisan::call('inventory:prepare-company', ['company' => $adminUser->company_id]);

        $this->actingAs($adminUserAuth)->get('/');

        return $adminUser;
    }

    public function test_status_tab_loads_via_ajax_for_authorized_user(): void
    {
        $this->actingAsAdminWithInventoryPermission();

        $response = $this->get(route('inventory-settings.index', ['tab' => 'status']), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('activeTab', 'status');
        $this->assertStringContainsString('preparing', strtolower($response->json('html')));
    }

    public function test_warehouses_tab_loads_via_ajax_for_authorized_user(): void
    {
        $this->actingAsAdminWithInventoryPermission();

        $response = $this->get(route('inventory-settings.index', ['tab' => 'warehouses']), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('activeTab', 'warehouses');
    }

    public function test_products_tab_loads_via_ajax_for_authorized_user(): void
    {
        $this->actingAsAdminWithInventoryPermission();

        $response = $this->get(route('inventory-settings.index', ['tab' => 'products']), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('activeTab', 'products');
    }

    public function test_full_warehouse_and_bin_management_flow(): void
    {
        $this->actingAsAdminWithInventoryPermission();

        $storeResponse = $this->post(route('warehouses.store'), [
            'code' => 'WH-UI-TEST',
            'name' => 'UI Test Warehouse',
            'address_line' => 'Test address',
        ]);
        $storeResponse->assertOk();
        $storeResponse->assertJsonPath('status', 'success');

        $warehouseId = $storeResponse->json('id');
        $this->assertNotNull($warehouseId);

        $editResponse = $this->get(route('warehouses.edit', $warehouseId));
        $editResponse->assertOk();

        $updateResponse = $this->put(route('warehouses.update', $warehouseId), [
            'code' => 'WH-UI-TEST',
            'name' => 'UI Test Warehouse Updated',
        ]);
        $updateResponse->assertOk();
        $updateResponse->assertJsonPath('status', 'success');

        $binIndexResponse = $this->get(route('warehouse-bins.index', $warehouseId));
        $binIndexResponse->assertOk();

        $binStoreResponse = $this->post(route('warehouse-bins.store', $warehouseId), [
            'code' => 'BIN-1',
            'name' => 'Bin One',
        ]);
        $binStoreResponse->assertOk();
        $binStoreResponse->assertJsonPath('status', 'success');

        $binId = $binStoreResponse->json('id');
        $this->assertNotNull($binId);

        $setReceivingResponse = $this->post(route('warehouse-bins.set_default_receiving', [$warehouseId, $binId]));
        $setReceivingResponse->assertOk();
        $setReceivingResponse->assertJsonPath('status', 'success');

        $setShippingResponse = $this->post(route('warehouse-bins.set_default_shipping', [$warehouseId, $binId]));
        $setShippingResponse->assertOk();
        $setShippingResponse->assertJsonPath('status', 'success');

        $setDefaultWarehouseResponse = $this->post(route('warehouses.set_default', $warehouseId));
        $setDefaultWarehouseResponse->assertOk();
        $setDefaultWarehouseResponse->assertJsonPath('status', 'success');

        // A default warehouse cannot be deactivated - WarehouseService::deactivate() blocks it.
        $deactivateDefaultResponse = $this->post(route('warehouses.deactivate', $warehouseId));
        $deactivateDefaultResponse->assertOk();
        $deactivateDefaultResponse->assertJsonPath('status', 'fail');

        $warehousesTabResponse = $this->get(route('inventory-settings.index', ['tab' => 'warehouses']), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);
        $warehousesTabResponse->assertOk();
        $this->assertStringContainsString('WH-UI-TEST', $warehousesTabResponse->json('html'));
    }

    public function test_product_inventory_setting_edit_and_update_flow(): void
    {
        $adminUser = $this->actingAsAdminWithInventoryPermission();

        $product = Product::withoutGlobalScopes()
            ->where('company_id', $adminUser->company_id)
            ->first();

        if ($product === null) {
            $this->markTestSkipped('No product fixture available in this company to exercise the edit flow against.');
        }

        $editResponse = $this->get(route('product-inventory-settings.edit', $product->id));
        $editResponse->assertOk();

        $updateResponse = $this->put(route('product-inventory-settings.update', $product->id), [
            'tracking_mode' => 'none',
            'negative_stock_policy' => 'inherit_company',
        ]);
        $updateResponse->assertOk();
        $updateResponse->assertJsonPath('status', 'success');
    }

    public function test_routes_are_blocked_for_user_without_permission(): void
    {
        $adminUser = User::where('email', 'admin@example.com')->firstOrFail();
        $adminUserAuth = UserAuth::findOrFail($adminUser->user_auth_id);

        $this->revokeInventoryPermission($adminUser);

        $this->actingAs($adminUserAuth)->get('/');

        $response = $this->get(route('inventory-settings.index', ['tab' => 'status']), [
            'X-Requested-With' => 'XMLHttpRequest',
        ]);

        $response->assertForbidden();

        $storeResponse = $this->post(route('warehouses.store'), [
            'code' => 'WH-SHOULD-FAIL',
            'name' => 'Should Not Be Created',
        ]);
        $storeResponse->assertForbidden();
    }
}
