<?php

namespace App\Models;

use App\Exceptions\Inventory\LedgerMovementImmutableException;
use App\Scopes\CompanyScope;
use App\Traits\HasCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1B (docs/erp/phase-1b/ledger-schema-proposal.md §2). The
 * immutable ledger - the single authoritative source of every
 * stock-affecting fact InventoryPostingService records.
 *
 * `movement_type` is the reporting-meaning column (five values); to keep
 * a single source line from creating multiple unrelated stock effects
 * merely by which post*() method a caller uses, `posting_leg` (not
 * `movement_type`) is what the idempotency identity is keyed on - see
 * `source_posting_identity` below and
 * docs/erp/phase-1b/posting-service-proposal.md "Exact retry vs.
 * conflicting retry".
 *
 * Immutable once persisted (docs/erp/phase-1b/immutability-design.md
 * Layer 1): `updating`/`deleting` model events reject any attempt to
 * change or remove an existing row, covering both `->update([...])` and
 * `->attribute = $x; ->save();` uniformly - not just one of the two, per
 * a real gap found and closed during implementation (Eloquent's `save()`
 * calls `performUpdate()` directly, never the public `update()` method,
 * so overriding only `update()` would have left `->attr = $x; ->save();`
 * unprotected). The database trigger layer (see the 090011 migration) is
 * what closes the remaining gap this layer cannot reach at all - a raw
 * query-builder/SQL statement bypassing Eloquent entirely.
 */
class StockMovement extends BaseModel
{
    use HasCompany;

    protected $table = 'stock_movements';

    public $timestamps = false;

    public const TYPE_RECEIPT = 'receipt';
    public const TYPE_ISSUE = 'issue';
    public const TYPE_ADJUSTMENT = 'adjustment';
    public const TYPE_TRANSFER = 'transfer';
    public const TYPE_REVERSAL = 'reversal';

    public const LEG_SINGLE = 'single';
    public const LEG_OUTBOUND = 'outbound';
    public const LEG_INBOUND = 'inbound';
    public const LEG_REVERSAL = 'reversal';

    protected $fillable = [
        'company_id',
        'movement_type',
        'posting_leg',
        'product_id',
        'warehouse_id',
        'bin_id',
        'unit_id',
        'reason_id',
        'quantity',
        'source_document_type',
        'source_document_id',
        'source_line_type',
        'source_line_id',
        'posting_group_id',
        'posting_key',
        'reverses_movement_id',
        'occurred_at',
        'posted_at',
        'posted_by',
        'note',
    ];

    // source_posting_identity is a database-generated (MariaDB STORED)
    // column, deliberately absent from $fillable above - Laravel's
    // mass-assignment guard already makes any attempted write to it a
    // silent no-op, matching WarehouseBin's own precedent for its two
    // generated columns.

    protected $casts = [
        'company_id' => 'integer',
        'product_id' => 'integer',
        'warehouse_id' => 'integer',
        'bin_id' => 'integer',
        'unit_id' => 'integer',
        'reason_id' => 'integer',
        'quantity' => 'decimal:4',
        'source_document_id' => 'integer',
        'source_line_id' => 'integer',
        'posting_group_id' => 'integer',
        'reverses_movement_id' => 'integer',
        'occurred_at' => 'date',
        'posted_at' => 'datetime',
        'posted_by' => 'integer',
    ];

    protected static function booted(): void
    {
        // HasCompany's own booted() (which registers CompanyScope) is
        // NOT automatically merged with this class's booted() - PHP
        // gives a class's own method priority over a trait's method of
        // the same name, so it must be called explicitly here or the
        // tenant scope silently stops applying to this model. Found and
        // fixed during implementation, not assumed safe from the trait's
        // own convention.
        static::addGlobalScope(new CompanyScope());

        static::updating(function (self $movement) {
            if (self::maintenanceModeActive()) {
                return;
            }

            throw new LedgerMovementImmutableException('stock_movements rows cannot be updated.');
        });

        static::deleting(function (self $movement) {
            if (self::maintenanceModeActive()) {
                return;
            }

            throw new LedgerMovementImmutableException('stock_movements rows cannot be deleted.');
        });
    }

    /**
     * Checks the same per-connection session variable the database
     * trigger layer gates on (see the 090011 migration and
     * Tests\Support\LedgerMaintenanceMode), so one bypass switch covers
     * both the Eloquent-level guard here and the trigger - a caller never
     * needs two separately-triggered escape hatches. Never true outside
     * a call to LedgerMaintenanceMode::withBypass(), which itself is
     * gated by DatabaseSafetyGuard and lives under tests/Support/, not
     * app/ - unreachable from any production code path.
     */
    private static function maintenanceModeActive(): bool
    {
        return (int) (DB::selectOne('SELECT @stock_movements_maintenance_mode as v')->v ?? 0) === 1;
    }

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

    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitType::class, 'unit_id');
    }

    public function postingGroup(): BelongsTo
    {
        return $this->belongsTo(StockPostingGroup::class, 'posting_group_id');
    }

    public function reversedMovement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_movement_id');
    }

    public function reversal(): HasMany
    {
        return $this->hasMany(self::class, 'reverses_movement_id');
    }

    public function postedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function isReversal(): bool
    {
        return $this->movement_type === self::TYPE_REVERSAL;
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
