<?php

namespace App\Http\Controllers;

use App\Exceptions\Inventory\InventoryValidationException;
use App\Helper\Reply;
use App\Http\Requests\StoreWarehouseBinRequest;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Services\WarehouseBinService;

/**
 * Phase 1A. Minimal, usable bin master management, nested under a
 * warehouse the current company actually owns - never trusting a
 * client-supplied warehouse_id/company_id pairing (Warehouse::forCompany()
 * is the explicit tenant-aware lookup, not a route-model-bound
 * global-scope-only resolution).
 */
class WarehouseBinController extends AccountBaseController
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

    private function requireWarehouse($warehouseId): Warehouse
    {
        $warehouse = Warehouse::forCompany($this->company->id, (int) $warehouseId);

        if ($warehouse === null) {
            abort(404);
        }

        return $warehouse;
    }

    private function requireBin($warehouseId, $binId): WarehouseBin
    {
        $warehouse = $this->requireWarehouse($warehouseId);

        $bin = WarehouseBin::forCompany($this->company->id, (int) $binId);

        if ($bin === null || $bin->warehouse_id !== $warehouse->id) {
            abort(404);
        }

        return $bin;
    }

    public function index($warehouseId)
    {
        $this->authorizeManage();

        $this->warehouse = $this->requireWarehouse($warehouseId);
        $this->bins = WarehouseBin::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->orderByDesc('id')
            ->get();

        return view('inventory-settings.ajax.warehouse-bins', $this->data);
    }

    public function store(StoreWarehouseBinRequest $request, $warehouseId, WarehouseBinService $binService)
    {
        $this->authorizeManage();

        try {
            $bin = $binService->create($this->company->id, (int) $warehouseId, [
                'code' => $request->code,
                'name' => $request->name,
            ]);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::successWithData(__('messages.recordSaved'), ['id' => $bin->id]);
    }

    public function update(StoreWarehouseBinRequest $request, $warehouseId, $binId, WarehouseBinService $binService)
    {
        $this->authorizeManage();

        $bin = $this->requireBin($warehouseId, $binId);

        try {
            $binService->update($bin, [
                'code' => $request->code,
                'name' => $request->name,
            ]);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }

    public function destroy($warehouseId, $binId, WarehouseBinService $binService)
    {
        $this->authorizeManage();

        $bin = $this->requireBin($warehouseId, $binId);

        try {
            $binService->delete($bin);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.deleteSuccess'));
    }

    public function activate($warehouseId, $binId, WarehouseBinService $binService)
    {
        $this->authorizeManage();

        $bin = $this->requireBin($warehouseId, $binId);

        try {
            $binService->activate($bin);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }

    public function deactivate($warehouseId, $binId, WarehouseBinService $binService)
    {
        $this->authorizeManage();

        $bin = $this->requireBin($warehouseId, $binId);

        try {
            $binService->deactivate($bin);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }

    public function setDefaultReceiving($warehouseId, $binId, WarehouseBinService $binService)
    {
        $this->authorizeManage();

        $this->requireBin($warehouseId, $binId);

        try {
            $binService->setDefaultReceiving($this->company->id, (int) $binId);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }

    public function setDefaultShipping($warehouseId, $binId, WarehouseBinService $binService)
    {
        $this->authorizeManage();

        $this->requireBin($warehouseId, $binId);

        try {
            $binService->setDefaultShipping($this->company->id, (int) $binId);
        } catch (InventoryValidationException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::success(__('messages.updateSuccess'));
    }
}
