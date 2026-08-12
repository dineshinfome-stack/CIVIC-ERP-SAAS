<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 1B (docs/erp/phase-1b/ledger-schema-proposal.md §3). The
 * warehouse-level current-balance projection - one row per (company,
 * product, warehouse), created lazily on first posting against that
 * pair. Genuinely mutable, updated in place under lock by
 * InventoryPostingService/the reconciliation tooling only - the ledger
 * (StockMovement), not this table, is authoritative. No immutability
 * guard here by design: this is a derived projection, not history.
 */
class StockPosition extends BaseModel
{
    use HasCompany;

    protected $table = 'stock_positions';

    protected $fillable = [
        'company_id',
        'product_id',
        'warehouse_id',
        'quantity_on_hand',
        'last_movement_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'product_id' => 'integer',
        'warehouse_id' => 'integer',
        'quantity_on_hand' => 'decimal:4',
        'last_movement_id' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function lastMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'last_movement_id');
    }

    public static function forCompany(int $companyId, int $productId, int $warehouseId): ?self
    {
        return static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->first();
    }

    public function scopeForCompanyId(Builder $query, int $companyId): Builder
    {
        return $query->withoutGlobalScopes()->where('company_id', $companyId);
    }
}
