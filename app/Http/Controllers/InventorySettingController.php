<?php

namespace App\Http\Controllers;

use App\Exceptions\Inventory\InvalidLifecycleTransitionException;
use App\Helper\Reply;
use App\Models\InventorySetting;
use App\Models\Product;
use App\Models\ProductInventorySetting;
use App\Models\Warehouse;
use App\Services\InventorySettingsLifecycleService;

/**
 * Phase 1A. Minimal lifecycle/configuration status, warehouse, and
 * product-tracking overview, following the same tab-switching AJAX
 * pattern already used by InvoiceSettingController::index() (a "tab"
 * query param selects the partial, an AJAX request gets back
 * {status, html, activeTab} instead of a full page).
 *
 * No "activate" action is exposed - activation can never succeed in
 * Phase 1A (InventorySettingsLifecycleService::checkActivationGates()
 * always fails closed on the Phase 1B/1C tooling gate), so offering a
 * button that can only ever show a rejection would be misleading UI,
 * not useful UI. The gate-status view still shows exactly why, for
 * transparency.
 */
class InventorySettingController extends AccountBaseController
{
    public function __construct()
    {
        parent::__construct();
        $this->pageTitle = 'app.menu.inventorySettings';
        $this->activeSettingMenu = 'inventory_settings';
    }

    private function authorizeManage(): void
    {
        $permission = user()->permission('manage_inventory_settings');
        abort_403(!in_array($permission, ['all', 'added'], true));
    }

    public function index(InventorySettingsLifecycleService $lifecycleService)
    {
        $this->authorizeManage();

        $tab = request('tab', 'status');

        switch ($tab) {
            case 'warehouses':
                $this->warehouses = Warehouse::withoutGlobalScopes()
                    ->where('company_id', $this->company->id)
                    ->orderByDesc('id')
                    ->get();
                $this->view = 'inventory-settings.ajax.warehouses';
                break;

            case 'products':
                $this->products = Product::withoutGlobalScopes()
                    ->where('company_id', $this->company->id)
                    ->orderBy('name')
                    ->get();
                $this->productInventorySettings = ProductInventorySetting::withoutGlobalScopes()
                    ->where('company_id', $this->company->id)
                    ->get()
                    ->keyBy('product_id');
                $this->view = 'inventory-settings.ajax.products';
                break;

            default:
                $tab = 'status';
                $this->settings = InventorySetting::forCompany($this->company->id);
                $this->gateResult = $this->settings !== null
                    ? $lifecycleService->checkActivationGates($this->company->id, $this->settings)
                    : null;
                $this->view = 'inventory-settings.ajax.status';
                break;
        }

        $this->activeTab = $tab;

        if (request()->ajax()) {
            $html = view($this->view, $this->data)->render();

            return Reply::dataOnly(['status' => 'success', 'html' => $html, 'title' => $this->pageTitle, 'activeTab' => $this->activeTab]);
        }

        return view('inventory-settings.index', $this->data);
    }

    public function startPreparing(InventorySettingsLifecycleService $lifecycleService)
    {
        $this->authorizeManage();

        try {
            $lifecycleService->startPreparing($this->company->id);
        } catch (InvalidLifecycleTransitionException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }

    public function cancelPreparing(InventorySettingsLifecycleService $lifecycleService)
    {
        $this->authorizeManage();

        try {
            $lifecycleService->cancelPreparing($this->company->id);
        } catch (InvalidLifecycleTransitionException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }
}
