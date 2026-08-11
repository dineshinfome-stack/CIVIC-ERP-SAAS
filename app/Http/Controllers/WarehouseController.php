<?php

namespace App\Http\Controllers;

use App\Exceptions\Inventory\InventoryValidationException;
use App\Helper\Reply;
use App\Http\Requests\StoreWarehouseRequest;
use App\Models\Warehouse;
use App\Services\WarehouseService;

/**
 * Phase 1A. Minimal, usable warehouse master management - company-scoped
 * throughout, never trusting a client-supplied company_id, matching this
 * app's existing AJAX/Reply conventions.
 */
class WarehouseController extends AccountBaseController
{
    public function __construct()
    {
        parent::__construct();
        $this->pageTitle = 'app.menu.inventorySettings';
    }

    private function authorizeManage(): void
    {
        $permission = user()->permission('manage_inventory_settings');
        abort_403(!in_array($permission, ['all', 'added'], true));
    }

    public function index()
    {
        $this->authorizeManage();

        $this->warehouses = Warehouse::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->orderByDesc('id')
            ->get();

        return view('inventory-settings.ajax.warehouses', $this->data);
    }

    public function create()
    {
        $this->authorizeManage();

        return view('inventory-settings.ajax.warehouse-create');
    }

    public function store(StoreWarehouseRequest $request, WarehouseService $warehouseService)
    {
        $this->authorizeManage();

        try {
            $warehouse = $warehouseService->create($this->company->id, [
                'code' => $request->code,
                'name' => $request->name,
                'address_line' => $request->address_line,
            ], user()->id);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::successWithData(__('messages.recordSaved'), ['id' => $warehouse->id]);
    }

    public function edit($id)
    {
        $this->authorizeManage();

        $this->warehouse = Warehouse::forCompany($this->company->id, (int) $id);

        if ($this->warehouse === null) {
            abort(404);
        }

        return view('inventory-settings.ajax.warehouse-edit', $this->data);
    }

    public function update(StoreWarehouseRequest $request, $id, WarehouseService $warehouseService)
    {
        $this->authorizeManage();

        $warehouse = Warehouse::forCompany($this->company->id, (int) $id);

        if ($warehouse === null) {
            abort(404);
        }

        try {
            $warehouseService->update($warehouse, [
                'code' => $request->code,
                'name' => $request->name,
                'address_line' => $request->address_line,
            ], user()->id);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }

    public function destroy($id, WarehouseService $warehouseService)
    {
        $this->authorizeManage();

        $warehouse = Warehouse::forCompany($this->company->id, (int) $id);

        if ($warehouse === null) {
            abort(404);
        }

        try {
            $warehouseService->delete($warehouse);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.deleteSuccess'));
    }

    public function activate($id, WarehouseService $warehouseService)
    {
        $this->authorizeManage();

        $warehouse = Warehouse::forCompany($this->company->id, (int) $id);

        if ($warehouse === null) {
            abort(404);
        }

        $warehouseService->activate($warehouse);

        return Reply::success(__('messages.updateSuccess'));
    }

    public function deactivate($id, WarehouseService $warehouseService)
    {
        $this->authorizeManage();

        $warehouse = Warehouse::forCompany($this->company->id, (int) $id);

        if ($warehouse === null) {
            abort(404);
        }

        try {
            $warehouseService->deactivate($warehouse);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }

    public function setDefault($id, WarehouseService $warehouseService)
    {
        $this->authorizeManage();

        try {
            $warehouseService->setDefault($this->company->id, (int) $id);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }
}
