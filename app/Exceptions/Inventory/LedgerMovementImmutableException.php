<?php

namespace App\Exceptions\Inventory;

use RuntimeException;

/**
 * Phase 1B (docs/erp/phase-1b/immutability-design.md, Layer 1). Thrown by
 * StockMovement/StockPostingGroup when any code path attempts to update
 * or delete an already-persisted row - via Eloquent's `updating`/
 * `deleting` model events, which cover both `->update([...])` and
 * `->attribute = $x; ->save();`, not just the former. The database
 * trigger layer (Layer 3) is what actually closes the gap this layer
 * cannot reach on its own - a raw `DB::table(...)->update(...)`/
 * `DB::statement('UPDATE ...')` bypasses Eloquent entirely and is
 * rejected there instead, with its own distinct SQLSTATE 45000 error.
 */
class LedgerMovementImmutableException extends RuntimeException
{
}
