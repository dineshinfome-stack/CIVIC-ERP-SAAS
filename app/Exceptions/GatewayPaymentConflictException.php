<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Phase A Task 5 remediation, item 4 (docs/erp/phase-a/idempotency-design.md
 * "Gateway replay conflict"): thrown by MakePaymentTrait::makePayment() when
 * a gateway callback's transaction_id/event_id matches an EXISTING payment
 * row, but one or more material/immutable fields (company, gateway,
 * invoice/order association, currency, amount) disagree with that existing
 * row, or the incoming status represents a disallowed transition (e.g.
 * regressing an already-'complete' payment).
 *
 * This is treated as a security-relevant event, not an ordinary validation
 * failure: a real gateway never legitimately reuses a transaction/event id
 * for a different payment, so a conflicting replay is either a client bug,
 * a misconfigured integration, or a deliberate replay/tampering attempt.
 * The existing payment is never modified and no new payment is ever
 * created - see MakePaymentTrait's class docblock for the full contract.
 *
 * Caught globally by App\Exceptions\Handler (not by each of the ~9 gateway
 * controllers individually - they all share this one code path) and
 * converted into a safe, generic failure response.
 */
class GatewayPaymentConflictException extends RuntimeException
{
    public function __construct(string $gateway, string $identifier, array $conflicts)
    {
        parent::__construct(sprintf(
            'Gateway payment replay conflict for %s transaction/event "%s": %s',
            $gateway,
            $identifier,
            implode(', ', $conflicts)
        ));
    }
}
