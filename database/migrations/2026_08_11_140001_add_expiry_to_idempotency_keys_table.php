<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md
 * "Permanent financial tombstone"): REVISED. Originally named `expires_at`
 * and read (by an earlier version of PruneIdempotencyKeys) as "when the
 * whole row may be deleted." That was wrong for a financial idempotency
 * key: deleting the row lets the UNIQUE(company_id, scope, idempotency_key)
 * constraint release the token, meaning a replay after the retention window
 * could create a SECOND financial document under the same token - exactly
 * what idempotency protection exists to prevent.
 *
 * Renamed to `response_expires_at` and its meaning narrowed: it now governs
 * only the cached `response` JSON body (a non-essential, reconstructable
 * convenience payload - see IdempotencyService::handle()'s duplicate-key
 * branch, which reconstructs a minimal response from subject_type/
 * subject_id when `response` has been cleared). The row itself - company_id,
 * scope, idempotency_key, payload_fingerprint, subject_type, subject_id -
 * is never deleted once completed; see PruneIdempotencyKeys.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('idempotency_keys', 'expires_at') && !Schema::hasColumn('idempotency_keys', 'response_expires_at')) {
            Schema::table('idempotency_keys', function (Blueprint $table) {
                $table->renameColumn('expires_at', 'response_expires_at');
            });

            return;
        }

        if (!Schema::hasColumn('idempotency_keys', 'response_expires_at')) {
            Schema::table('idempotency_keys', function (Blueprint $table) {
                $table->timestamp('response_expires_at')->nullable()->after('response');
                $table->index('response_expires_at');
            });
        }
    }

    public function down(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $table) {
            $table->dropIndex(['response_expires_at']);
            $table->dropColumn('response_expires_at');
        });
    }
};
