<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when an idempotency key is reused with a materially different
 * payload - e.g. resubmitting an invoice-creation form with the same
 * dedup key but different line items. See
 * docs/erp/phase-a/idempotency-design.md. Caught by the calling controller
 * and converted into a user-facing Reply::error(), never allowed to
 * surface as an uncaught 500.
 */
class IdempotencyConflictException extends RuntimeException
{
    public function __construct(string $scope, string $idempotencyKey)
    {
        parent::__construct(sprintf(
            'Idempotency key conflict for scope "%s": key "%s" was already used with a different payload.',
            $scope,
            $idempotencyKey
        ));
    }
}
