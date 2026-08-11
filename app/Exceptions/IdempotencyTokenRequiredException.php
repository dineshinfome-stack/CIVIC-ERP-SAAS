<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md "Fail
 * closed"): thrown by IdempotencyService::resolveToken() when a financial
 * endpoint's request carries no usable idempotency token - neither the
 * `Idempotency-Key` header nor the `idempotency_token` hidden form field is
 * present ($reason = 'missing'), or the supplied value fails length/
 * character validation ($reason = 'malformed'). Caught by every Mechanism-B
 * call site and converted into a validation-style Reply::error() - no
 * financial record is created either way, since this is thrown before
 * IdempotencyService::handle()'s transaction ever opens.
 */
class IdempotencyTokenRequiredException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct(sprintf(
            'A valid idempotency token is required (%s).',
            $reason
        ));
    }
}
