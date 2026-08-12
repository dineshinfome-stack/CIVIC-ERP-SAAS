<?php

namespace App\Exceptions\Inventory;

use RuntimeException;

/**
 * Phase 1A. A controlled, user-facing validation failure raised by the
 * warehouse/bin services (e.g. "cannot deactivate the default
 * warehouse", "code already in use") - always caught by the
 * controllers that call these services and turned into a normal
 * Reply::error() response, never allowed to surface as a raw SQL
 * exception.
 */
class InventoryValidationException extends RuntimeException
{
}
