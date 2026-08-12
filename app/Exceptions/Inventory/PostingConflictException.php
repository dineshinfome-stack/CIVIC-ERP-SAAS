<?php

namespace App\Exceptions\Inventory;

use App\Models\StockMovement;
use App\Support\Inventory\PostingGroupResult;
use RuntimeException;

/**
 * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md "Exact retry
 * vs. conflicting retry", revision round 3). The only exception a
 * source-identity collision can raise - thrown when the incoming
 * request's canonical payload differs from the row(s) an earlier call
 * already produced. An exact retry (canonical payload matches) is not an
 * error at all: the service method returns the existing row/result
 * normally. `DuplicatePostingException` does not exist in this design -
 * a unique-constraint collision that turns out to be an exact retry is
 * resolved entirely inside the service, never surfaced to the caller.
 *
 * Carries the existing row/result and the list of canonical-payload
 * field names that differed - not their values, so this exception's own
 * message never becomes a place sensitive posting data leaks into logs
 * beyond what the caller already had.
 */
class PostingConflictException extends RuntimeException
{
    /**
     * @param string[] $differingFields
     */
    public function __construct(
        string $message,
        private readonly StockMovement|PostingGroupResult $existing,
        private readonly array $differingFields,
    ) {
        parent::__construct($message);
    }

    public function existing(): StockMovement|PostingGroupResult
    {
        return $this->existing;
    }

    /**
     * @return string[]
     */
    public function differingFields(): array
    {
        return $this->differingFields;
    }
}
