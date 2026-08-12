<?php

namespace App\Support\Inventory;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md). Immutable
 * request for InventoryPostingService::postTransfer(). $quantity is an
 * unsigned magnitude applying to both legs.
 */
final class TransferRequest
{
    public function __construct(
        public readonly int $companyId,
        public readonly int $productId,
        public readonly int $unitId,
        public readonly BigDecimal $quantity,
        public readonly int $fromWarehouseId,
        public readonly ?int $fromBinId,
        public readonly int $toWarehouseId,
        public readonly ?int $toBinId,
        public readonly string $sourceDocumentType,
        public readonly int $sourceDocumentId,
        public readonly string $sourceLineType,
        public readonly int $sourceLineId,
        public readonly \DateTimeImmutable $occurredAt,
        public readonly ?int $actorUserId = null,
        public readonly ?string $note = null,
    ) {
        if ($this->quantity->isNegative()) {
            throw new InvalidArgumentException('TransferRequest::$quantity must be an unsigned magnitude - never negative.');
        }

        if ($this->quantity->isZero()) {
            throw new InvalidArgumentException('TransferRequest::$quantity must not be zero.');
        }

        if (trim($this->sourceDocumentType) === '' || trim($this->sourceLineType) === '') {
            throw new InvalidArgumentException('TransferRequest source identity fields (sourceDocumentType, sourceLineType) must not be blank.');
        }
    }
}
