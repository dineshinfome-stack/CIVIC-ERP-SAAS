<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phase 1A (docs/erp/phase-1/proposed-schema.md). Company-scoped
 * warehouse master. No `is_default` field - the company's single
 * authoritative default is `InventorySetting::default_warehouse_id`
 * (see docs/erp/phase-1/proposed-architecture.md §5a).
 */
class Warehouse extends BaseModel
{
    use HasCompany;

    protected $table = 'warehouses';

    protected $fillable = [
        'company_id',
        'code',
        'name',
        'address_line',
        'gst_registration_id',
        'status',
        'bin_tracking_enabled',
        'added_by',
        'last_updated_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'gst_registration_id' => 'integer',
        'bin_tracking_enabled' => 'boolean',
        'added_by' => 'integer',
        'last_updated_by' => 'integer',
    ];

    public function bins(): HasMany
    {
        return $this->hasMany(WarehouseBin::class, 'warehouse_id');
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md "Bin
     * requirement"). Read directly off this row - InventoryPostingService
     * always calls this only after locking the row via lockForUpdate(),
     * never before, so the value it sees is always authoritative for the
     * transaction currently running, not a value read earlier and
     * trusted.
     */
    public function isBinTrackingEnabled(): bool
    {
        return (bool) $this->bin_tracking_enabled;
    }

    /**
     * Explicit tenant-aware lookup - does not rely solely on
     * CompanyScope (which only auto-applies when auth()->hasUser()
     * resolves). Used by services/console commands that may run outside
     * a normal authenticated web request.
     */
    public static function forCompany(int $companyId, int $warehouseId): ?self
    {
        return static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('id', $warehouseId)
            ->first();
    }

    public function scopeForCompanyId(Builder $query, int $companyId): Builder
    {
        return $query->withoutGlobalScopes()->where('company_id', $companyId);
    }
}
