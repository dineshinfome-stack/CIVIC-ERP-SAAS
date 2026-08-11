<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when an estimate-acceptance transaction discovers, under the row
 * lock, that the estimate has already been signed - the second of two
 * concurrent submissions of the same public acceptance link, or a
 * double-click. See docs/erp/phase-a/posting-audit.md item 7. Always thrown
 * from inside PublicUrlController::estimateAccept() /
 * EstimateController::accept()'s locked transaction, never from the
 * unlocked pre-check (that one returns Reply::error() directly, matching
 * existing behavior for the ordinary, non-racing case). Caught by the same
 * controller and converted into a user-facing Reply::error(), never allowed
 * to surface as an uncaught 500.
 */
class EstimateAlreadyAcceptedException extends RuntimeException
{
    public function __construct(int $estimateId)
    {
        parent::__construct(sprintf('Estimate #%d has already been accepted.', $estimateId));
    }
}
