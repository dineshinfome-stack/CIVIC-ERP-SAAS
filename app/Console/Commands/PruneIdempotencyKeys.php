<?php

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use Illuminate\Console\Command;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md
 * "Lifecycle" / "Permanent financial tombstone"): retention/cleanup for the
 * idempotency_keys table, with three DIFFERENT retention rules for three
 * different pieces of data in the same table:
 *
 * 1. Completed rows (the tombstone: company_id, scope, idempotency_key,
 *    payload_fingerprint, subject_type, subject_id) - NEVER deleted. This
 *    is what makes the UNIQUE(company_id, scope, idempotency_key)
 *    constraint a PERMANENT guarantee that a given financial token can
 *    never be reused to create a second document, no matter how long after
 *    the original request a replay arrives.
 * 2. The `response` JSON body on a completed row - cleared (set to NULL)
 *    once `response_expires_at` passes. This is the only thing actually
 *    pruned for a completed row - a non-essential, reconstructable
 *    convenience payload (IdempotencyService::handle() rebuilds a minimal
 *    response from subject_type/subject_id when this is null), never the
 *    row's identity or uniqueness guarantee.
 * 3. Processing rows - deleted once older than ABANDONED_PROCESSING_HOURS.
 *    By construction (IdempotencyService::handle() creates the tracking
 *    row and marks it 'completed' inside ONE DB transaction), a
 *    'processing' row is never actually visible to another request after
 *    a normal commit - either the transaction reaches 'completed' and
 *    commits together, or it fails and the WHOLE transaction (row
 *    included) rolls back. A row stuck at 'processing' therefore indicates
 *    a genuinely abnormal event, rare enough that the threshold is
 *    generous, but real enough that a permanently stuck row would
 *    otherwise block that key from ever being retried again (a fresh
 *    attempt with the same token hits the unique constraint, finds a
 *    non-'completed' row, and fails loudly - see IdempotencyService::
 *    handle()'s defensive RuntimeException branch). Deleting an abandoned
 *    'processing' row is safe: it never represented a completed financial
 *    document in the first place, so recovering it for a future retry
 *    does not violate the "used token never becomes reusable" guarantee.
 */
class PruneIdempotencyKeys extends Command
{
    private const ABANDONED_PROCESSING_HOURS = 1;

    protected $signature = 'idempotency:prune';

    protected $description = 'Clear expired cached responses and recover abandoned processing keys - completed tombstones are never deleted';

    public function handle(): int
    {
        $clearedResponses = IdempotencyKey::withoutGlobalScopes()
            ->where('status', 'completed')
            ->whereNotNull('response')
            ->whereNotNull('response_expires_at')
            ->where('response_expires_at', '<', now())
            ->update(['response' => null]);

        $abandonedProcessing = IdempotencyKey::withoutGlobalScopes()
            ->where('status', 'processing')
            ->where('created_at', '<', now()->subHours(self::ABANDONED_PROCESSING_HOURS))
            ->delete();

        $this->info("Cleared {$clearedResponses} expired cached response(s) and recovered {$abandonedProcessing} abandoned processing key(s). Completed tombstones are retained permanently.");

        return Command::SUCCESS;
    }
}
