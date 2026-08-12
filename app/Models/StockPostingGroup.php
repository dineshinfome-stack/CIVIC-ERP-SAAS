<?php

namespace App\Models;

use App\Exceptions\Inventory\LedgerMovementImmutableException;
use App\Scopes\CompanyScope;
use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1B (docs/erp/phase-1b/ledger-schema-proposal.md §1). Groups a
 * transfer's two `stock_movements` legs (or reverseTransferGroup()'s two
 * compensating legs) as one logical operation. `group_type` is a closed,
 * single-value enum today - see the migration for why.
 *
 * Immutable once persisted (docs/erp/phase-1b/immutability-design.md
 * Layer 1): `updating`/`deleting` model events reject any attempt to
 * change or remove an existing row, covering both `->update([...])` and
 * `->attribute = $x; ->save();` uniformly. The database trigger layer
 * (see the 090010 migration) is what closes the gap this layer cannot -
 * a raw query-builder/SQL statement bypassing Eloquent entirely.
 *
 * `reverses_posting_group_id`'s "a group can never reverse itself"
 * invariant cannot be a database CHECK on MariaDB (it would reference the
 * AUTO_INCREMENT `id` column, which MariaDB rejects outright, errno
 * 1901) - enforced instead by auto-increment insert ordering plus a
 * narrowly-scoped BEFORE INSERT trigger (see the 090010 migration for
 * the full three-mechanism explanation). This model never accepts a
 * caller-supplied `id`, so it can never even attempt to construct a
 * self-referencing row - `id` is deliberately absent from $fillable.
 */
class StockPostingGroup extends BaseModel
{
    use HasCompany;

    protected $table = 'stock_posting_groups';

    public $timestamps = false;

    public const GROUP_TYPE_TRANSFER = 'transfer';

    protected $fillable = [
        'company_id',
        'group_type',
        'group_key',
        'reverses_posting_group_id',
        'source_document_type',
        'source_document_id',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'reverses_posting_group_id' => 'integer',
        'source_document_id' => 'integer',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // HasCompany's own booted() (CompanyScope registration) is not
        // automatically merged with this class's booted() override - see
        // the identical note in StockMovement::booted().
        static::addGlobalScope(new CompanyScope());

        static::updating(function (self $group) {
            if (self::maintenanceModeActive()) {
                return;
            }

            throw new LedgerMovementImmutableException('stock_posting_groups rows cannot be updated.');
        });

        static::deleting(function (self $group) {
            if (self::maintenanceModeActive()) {
                return;
            }

            throw new LedgerMovementImmutableException('stock_posting_groups rows cannot be deleted.');
        });
    }

    /** Same bypass check as StockMovement::maintenanceModeActive() - see that method's docblock. */
    private static function maintenanceModeActive(): bool
    {
        return (int) (DB::selectOne('SELECT @stock_movements_maintenance_mode as v')->v ?? 0) === 1;
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'posting_group_id');
    }

    public function isTransfer(): bool
    {
        return $this->group_type === self::GROUP_TYPE_TRANSFER;
    }

    public function isReversal(): bool
    {
        return $this->reverses_posting_group_id !== null;
    }

    public static function forCompany(int $companyId, int $id): ?self
    {
        return static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('id', $id)
            ->first();
    }

    public function scopeForCompanyId(Builder $query, int $companyId): Builder
    {
        return $query->withoutGlobalScopes()->where('company_id', $companyId);
    }
}
