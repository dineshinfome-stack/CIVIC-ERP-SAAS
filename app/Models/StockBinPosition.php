<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 1B (docs/erp/phase-1b/ledger-schema-proposal.md §4). The
 * bin-level current-balance projection - one row per (company, product,
 * warehouse, bin), created only when a posting is bin-attributed.
 * `bin_id` is deliberately NOT NULL (see the migration) - a warehouse
 * with no active bins never has rows here at all. Mutable, same
 * discipline as StockPosition - no immutability guard.
 */
class StockBinPosition extends BaseModel
{
    use HasCompany;

    protected $table = 'stock_bin_positions';

    protected $fillable = [
        'company_id',
        'product_id',
        'warehouse_id',
        'bin_id',
        'quantity_on_hand',
        'last_movement_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'product_id' => 'integer',
        'warehouse_id' => 'integer',
        'bin_id' => 'integer',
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

    public function bin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class, 'bin_id');
    }

    public function lastMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'last_movement_id');
    }

    public static function forCompany(int $companyId, int $productId, int $warehouseId, int $binId): ?self
    {
        return static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('bin_id', $binId)
            ->first();
    }

    public function scopeForCompanyId(Builder $query, int $companyId): Builder
    {
        return $query->withoutGlobalScopes()->where('company_id', $companyId);
    }
}
