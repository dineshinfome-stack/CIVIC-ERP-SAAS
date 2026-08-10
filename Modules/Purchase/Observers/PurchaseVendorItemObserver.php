<?php

namespace Modules\Purchase\Observers;

use Modules\Purchase\Entities\PurchaseVendorItem;

/**
 * Stamps company_id on every new purchase_vendor_items row. This is the model-level
 * enforcement half of the Phase 0 tenant-isolation fix (see
 * docs/erp/phase-0/tenant-isolation-audit.md, finding C1) - company_id is guarded
 * against mass assignment on PurchaseVendorItem itself (never trusted from request
 * data), so this observer is the only place it's ever set.
 */
class PurchaseVendorItemObserver
{

    public function creating(PurchaseVendorItem $item)
    {
        // Only stamp when company_id hasn't already been explicitly set - never
        // unconditionally overwrite it. company_id is guarded against mass
        // assignment (see the model), so an explicit value here only ever comes
        // from deliberate direct property assignment/forceFill (e.g. a console
        // tool or data-repair script operating on a specific company regardless
        // of whatever company() the current session happens to resolve to).
        // Blindly overwriting that would silently corrupt an intentionally-set
        // value - exactly the class of bug this fix exists to prevent.
        if (is_null($item->company_id) && company()) {
            $item->company_id = company()->id;
        }

        // Defensive integrity check, not just a convenience default: if the item
        // is being attached to a vendor credit at creation time, that credit's
        // own company_id is the actual source of truth (matches how
        // PurchaseVendorCreditObserver stamps its own company_id). A mismatch
        // here would mean the currently-active company() session doesn't match
        // the parent record being written to - exactly the kind of bug this
        // fix exists to catch, so it fails loudly instead of silently creating
        // a wrongly-scoped row.
        if ($item->credit_id) {
            $parentCompanyId = \Modules\Purchase\Entities\PurchaseVendorCredit::withoutGlobalScopes()
                ->where('id', $item->credit_id)
                ->value('company_id');

            if ($parentCompanyId !== null && (int) $parentCompanyId !== (int) $item->company_id) {
                throw new \RuntimeException(
                    'Refusing to create a purchase_vendor_items row whose resolved company_id ' .
                    '(' . $item->company_id . ') does not match its parent purchase_vendor_credits ' .
                    'row (id=' . $item->credit_id . ", company_id={$parentCompanyId})."
                );
            }
        }
    }

}
