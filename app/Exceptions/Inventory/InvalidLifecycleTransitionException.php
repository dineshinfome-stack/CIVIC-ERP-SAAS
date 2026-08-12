<?php

namespace App\Exceptions\Inventory;

use RuntimeException;

/**
 * Phase 1A. Thrown by InventorySettingsLifecycleService when an
 * unsanctioned lifecycle_state transition is attempted (e.g.
 * active -> disabled) or when a sanctioned transition's own
 * preconditions are not met (e.g. preparing -> active without an
 * active default warehouse).
 */
class InvalidLifecycleTransitionException extends RuntimeException
{
}
