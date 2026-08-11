<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 1A (docs/erp/phase-1/proposed-schema.md). Company- and
 * warehouse-scoped bin master. `default_receiving_key`/
 * `default_shipping_key` are database-generated columns (read-only from
 * PHP's perspective - never assigned directly, always the
 * `is_default_receiving`/`is_default_shipping` flags' own reflection).
 */
class WarehouseBin extends BaseModel
{
    use HasCompany;

    protected $table = 'warehouse_bins';

    protected $fillable = [
        'company_id',
        'warehouse_id',
        'code',
        'name',
        'is_default_receiving',
        'is_default_shipping',
        'status',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'warehouse_id' => 'integer',
        'is_default_receiving' => 'boolean',
        'is_default_shipping' => 'boolean',
    ];

    // default_receiving_key/default_shipping_key are database-generated
    // (MariaDB STORED columns) and deliberately absent from $fillable
    // above - Laravel's mass-assignment guard already makes any
    // attempted write to them a silent no-op, consistent with the fact
    // that MariaDB itself would reject a direct write to a generated
    // column outright.

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public static function forCompany(int $companyId, int $binId): ?self
    {
        return static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('id', $binId)
            ->first();
    }

    public function scopeForCompanyId(Builder $query, int $companyId): Builder
    {
        return $query->withoutGlobalScopes()->where('company_id', $companyId);
    }
}
