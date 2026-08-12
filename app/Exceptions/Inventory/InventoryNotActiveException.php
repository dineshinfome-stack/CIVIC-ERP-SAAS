<?php

namespace App\Exceptions\Inventory;

use RuntimeException;

/**
 * Phase 1B (docs/erp/phase-1b/posting-service-proposal.md). Thrown by
 * every InventoryPostingService public method's first check inside the
 * transaction, when the request's company's `inventory_settings.lifecycle_state`
 * is not `active` (including when no `inventory_settings` row exists at
 * all - treated identically, not as a special/different error). Always
 * the first thing checked once inside the locked transaction, before any
 * other validation - an inactive company should never leak information
 * about whether the rest of a request would otherwise have been valid.
 */
class InventoryNotActiveException extends RuntimeException
{
}
