<?php

namespace App\Models;

use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 1A (docs/erp/phase-1/proposed-schema.md). One row per company,
 * `company_id` is the primary key itself. Sole authoritative record of
 * a company's inventory-ledger lifecycle state and default warehouse.
 *
 * `lifecycle_state` must never be written directly - always through
 * App\Services\InventorySettingsLifecycleService, which is the only
 * class permitted to perform a transition (docs/erp/phase-1/proposed-architecture.md
 * §5). This model does not enforce that in PHP (no observer blocking a
 * raw ->save() with a changed lifecycle_state) because the service
 * itself is this phase's only caller of that write path by
 * construction - no controller or command in this phase's scope writes
 * lifecycle_state directly.
 */
class InventorySetting extends BaseModel
{
    use HasCompany;

    protected $table = 'inventory_settings';
    protected $primaryKey = 'company_id';
    public $incrementing = false;

    protected $fillable = [
        'company_id',
        'lifecycle_state',
        'negative_stock_policy',
        'default_warehouse_id',
        'cutover_at',
        'opening_balance_review_status',
        'activated_by',
        'activated_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'default_warehouse_id' => 'integer',
        'activated_by' => 'integer',
        'cutover_at' => 'datetime',
        'activated_at' => 'datetime',
    ];

    public const STATE_DISABLED = 'disabled';
    public const STATE_PREPARING = 'preparing';
    public const STATE_ACTIVE = 'active';
    public const STATE_SUSPENDED = 'suspended';

    public function defaultWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'default_warehouse_id');
    }

    public function activatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    public function isDisabled(): bool
    {
        return $this->lifecycle_state === self::STATE_DISABLED;
    }

    public function hasLedgerHistory(): bool
    {
        // No stock_movements table exists in Phase 1A - always false
        // here, by construction. Kept as an explicit method (not
        // inlined at every call site) so Phase 1B's implementation only
        // has to change this one place, and every Phase 1A caller
        // (CompanyObserver::deleting(), the lifecycle service) is
        // already written against the right question instead of
        // "is lifecycle_state active/suspended", which is a related but
        // not identical fact - see docs/erp/phase-1/proposed-architecture.md
        // §14d ("state and history existence are checked independently,
        // not assumed to always agree").
        return false;
    }

    public static function forCompany(int $companyId): ?self
    {
        return static::withoutGlobalScopes()->where('company_id', $companyId)->first();
    }
}
