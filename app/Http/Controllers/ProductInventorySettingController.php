<?php

namespace App\Http\Controllers;

use App\Helper\Reply;
use App\Http\Requests\ProductInventorySettingRequest;
use App\Models\Product;
use App\Models\ProductInventorySetting;
use App\Models\UnitType;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;

/**
 * Phase 1A. Minimal per-product inventory configuration - no stock
 * quantity, opening-balance, batch, or serial UI (none of those exist
 * in this phase). Explicitly re-validates that inventory_unit_id/
 * default_warehouse_id belong to the same company before writing,
 * never relying on the composite foreign key alone to catch a mistake -
 * a clean, specific error is better UX than a raw SQL exception, and
 * this is exactly the "defense in depth" standard the rest of Phase 1A
 * already holds itself to.
 */
class ProductInventorySettingController extends AccountBaseController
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

    private function requireProduct($productId): Product
    {
        $product = Product::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('id', (int) $productId)
            ->first();

        if ($product === null) {
            abort(404);
        }

        return $product;
    }

    public function edit($productId)
    {
        $this->authorizeManage();

        $this->product = $this->requireProduct($productId);
        $this->productInventorySetting = ProductInventorySetting::forCompany($this->company->id, $this->product->id);
        $this->warehouses = Warehouse::withoutGlobalScopes()->where('company_id', $this->company->id)->where('status', 'active')->get();
        $this->units = UnitType::withoutGlobalScopes()->where('company_id', $this->company->id)->get();

        return view('inventory-settings.ajax.product-inventory-setting-edit', $this->data);
    }

    public function update(ProductInventorySettingRequest $request, $productId)
    {
        $this->authorizeManage();

        $product = $this->requireProduct($productId);

        if ($request->inventory_unit_id !== null) {
            $unitBelongsToCompany = UnitType::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->where('id', $request->inventory_unit_id)
                ->exists();

            if (!$unitBelongsToCompany) {
                return Reply::error(__('messages.invalidData'));
            }
        }

        if ($request->default_warehouse_id !== null) {
            $warehouseBelongsToCompany = Warehouse::forCompany($this->company->id, (int) $request->default_warehouse_id);

            if ($warehouseBelongsToCompany === null) {
                return Reply::error(__('messages.invalidData'));
            }
        }

        try {
            ProductInventorySetting::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $this->company->id, 'product_id' => $product->id],
                [
                    'tracking_mode' => $request->tracking_mode,
                    'inventory_unit_id' => $request->inventory_unit_id,
                    'reorder_level' => $request->reorder_level,
                    'default_warehouse_id' => $request->default_warehouse_id,
                    'negative_stock_policy' => $request->negative_stock_policy,
                ]
            );
        } catch (QueryException $e) {
            // Defense-in-depth backstop: the chk_inventory_unit_required
            // CHECK constraint (docs/erp/phase-1/proposed-architecture.md
            // §10a) would reject tracking_mode != 'none' with a null
            // inventory_unit_id even if this request's own validation
            // were somehow bypassed - translated to a clean error rather
            // than a raw SQL exception.
            return Reply::error(__('messages.invalidData'));
        }

        return Reply::success(__('messages.updateSuccess'));
    }
}
