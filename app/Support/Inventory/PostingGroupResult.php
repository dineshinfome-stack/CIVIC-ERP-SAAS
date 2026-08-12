<?php

namespace App\Support\Inventory;

use App\Models\StockMovement;
use App\Models\StockPostingGroup;

/**
 * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md). Result of
 * InventoryPostingService::postTransfer()/reverseTransferGroup() - the
 * group header plus both legs, named by direction rather than
 * "original"/"reversal" so the same shape serves both callers.
 */
final class PostingGroupResult
{
    public function __construct(
        public readonly StockPostingGroup $group,
        public readonly StockMovement $outboundMovement,
        public readonly StockMovement $inboundMovement,
    ) {
    }
}
