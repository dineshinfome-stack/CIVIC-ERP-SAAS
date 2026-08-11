<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 1A (docs/erp/phase-1/proposed-schema.md). One row per
 * (company, product) tracked product. `inventory_unit_id` is required
 * once `tracking_mode != 'none'`, enforced by a database CHECK
 * constraint (chk_inventory_unit_required) - not merely application
 * validation, though that is retained too as defense in depth (see
 * App\Http\Requests\ProductInventorySettingRequest).
 */
class ProductInventorySetting extends BaseModel
{
    use HasCompany;

    protected $table = 'product_inventory_settings';

    protected $fillable = [
        'company_id',
        'product_id',
        'tracking_mode',
        'valuation_method',
        'inventory_unit_id',
        'reorder_level',
        'default_warehouse_id',
        'negative_stock_policy',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'product_id' => 'integer',
        'inventory_unit_id' => 'integer',
        'default_warehouse_id' => 'integer',
        'reorder_level' => 'decimal:4',
    ];

    public const TRACKING_NONE = 'none';
    public const TRACKING_QUANTITY_ONLY = 'quantity_only';
    public const TRACKING_BATCH = 'batch';
    public const TRACKING_SERIAL = 'serial';

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function inventoryUnit(): BelongsTo
    {
        return $this->belongsTo(UnitType::class, 'inventory_unit_id');
    }

    public function defaultWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'default_warehouse_id');
    }

    public function isTracked(): bool
    {
        return $this->tracking_mode !== self::TRACKING_NONE;
    }

    /**
     * Resolves the effective negative-stock policy for this product,
     * falling through to the company-level default when set to
     * 'inherit_company' - never resolved ad hoc at each call site.
     */
    public function resolveNegativeStockPolicy(InventorySetting $companySettings): string
    {
        if ($this->negative_stock_policy === 'inherit_company') {
            return $companySettings->negative_stock_policy;
        }

        return $this->negative_stock_policy;
    }

    public static function forCompany(int $companyId, int $productId): ?self
    {
        return static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->first();
    }
}
