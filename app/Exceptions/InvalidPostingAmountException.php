<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a posting workflow would apply/allocate more than is actually
 * available (a vendor credit's remaining balance, a bill's outstanding due
 * amount, a payment's own total) - always computed AFTER the relevant rows
 * are locked, never from a client-submitted total. See
 * docs/erp/phase-a/posting-audit.md items 1 and 3. Caught by the calling
 * controller and converted into a user-facing Reply::error(), never allowed
 * to surface as an uncaught 500 - an over-application attempt is an ordinary
 * validation failure, not a server error.
 */
class InvalidPostingAmountException extends RuntimeException
{
    public function __construct(string $subject, float $requested, float $available)
    {
        parent::__construct(sprintf(
            'Refusing to apply %.2f against %s - only %.2f is actually available.',
            $requested,
            $subject,
            $available
        ));
    }
}
