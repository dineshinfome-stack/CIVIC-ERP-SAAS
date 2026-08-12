<?php

namespace App\Support\Inventory;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md). Immutable
 * request for InventoryPostingService::postReceipt()/postIssue()/
 * postAdjustment(). $quantity is always an unsigned magnitude - the
 * calling post*() method applies the correct sign when constructing the
 * `stock_movements` row; a negative magnitude is rejected here,
 * fail-fast, before any service logic runs. `posting_leg` is never a
 * field here - it is derived entirely by the service from which method
 * is called, the same "service-computed, never caller-supplied"
 * discipline already established for `posting_key`.
 */
final class PostingRequest
{
    public function __construct(
        public readonly int $companyId,
        public readonly int $productId,
        public readonly int $warehouseId,
        public readonly ?int $binId,
        public readonly int $unitId,
        public readonly BigDecimal $quantity,
        public readonly string $sourceDocumentType,
        public readonly int $sourceDocumentId,
        public readonly string $sourceLineType,
        public readonly int $sourceLineId,
        public readonly \DateTimeImmutable $occurredAt,
        public readonly ?int $reasonId = null,
        public readonly ?int $actorUserId = null,
        public readonly ?string $note = null,
    ) {
        if ($this->quantity->isNegative()) {
            throw new InvalidArgumentException('PostingRequest::$quantity must be an unsigned magnitude - never negative.');
        }

        if ($this->quantity->isZero()) {
            throw new InvalidArgumentException('PostingRequest::$quantity must not be zero.');
        }

        if (trim($this->sourceDocumentType) === '' || trim($this->sourceLineType) === '') {
            throw new InvalidArgumentException('PostingRequest source identity fields (sourceDocumentType, sourceLineType) must not be blank.');
        }
    }
}
