<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A outbox-recovery correction (docs/erp/phase-a/outbox-recovery.md):
 * the durable external_operations row and the afterCommit()-dispatched queue
 * job are two separate writes. If the PHP process dies between the owning
 * transaction committing (the external_operations row is now durable) and
 * the afterCommit callback actually pushing the job onto the `jobs` table,
 * the row is stuck at status='pending' with attempts=0 forever - nothing
 * re-checks it, because Laravel's own queue retry machinery only ever
 * revisits rows that already exist in the `jobs` table. This migration adds
 * the columns App\Console\Commands\RecoverExternalOperations needs to find
 * and safely re-dispatch these orphaned rows without relying on
 * withoutOverlapping() or a cache lock (see that command's own docblock for
 * the full concurrency-safe claim design):
 *
 * - available_at: the row is not eligible for recovery consideration before
 *   this time. Set to now()+grace on creation (see ExternalOperation::
 *   RECOVERY_GRACE_MINUTES) so recovery never races the normal, still-alive
 *   in-process afterCommit dispatch; pushed further into the future (backoff)
 *   each time recovery claims and redispatches the row, comfortably past the
 *   dispatched job's own $tries=3/backoff=[10,60,300] window so recovery
 *   never redispatches while the job's own queue-level retries are still
 *   legitimately in flight.
 * - locked_at / locked_by: a database-backed claim, not a cache lock -
 *   acquired via a single atomic conditional UPDATE (WHERE ... affected-rows
 *   check), released immediately after a successful dispatch. A claim older
 *   than RecoverExternalOperations::STALE_CLAIM_MINUTES is treated as
 *   abandoned (the recovery process that took it presumably crashed too) and
 *   becomes claimable again - stale-claim recovery, so a crash during
 *   recovery itself cannot permanently strand a row.
 * - recovery_attempts: how many times the RECOVERY command (not the queued
 *   job's own internal retry) has redispatched this row. Distinct from the
 *   existing `attempts` column, which the job itself increments on every
 *   handle() invocation regardless of who dispatched it.
 *
 * status gains a fourth value, 'exhausted': once recovery_attempts reaches
 * RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS without the row ever
 * reaching 'succeeded', the recovery command marks it 'exhausted' and never
 * touches it again - a terminal, operationally-visible state distinct from
 * 'failed' (which the job's own failed() hook still sets after its own
 * $tries are exhausted, and which recovery WILL still retry, up to the cap).
 * Existing rows keep their current status unchanged; only the column
 * definition widens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_operations', function (Blueprint $table) {
            $table->timestamp('available_at')->nullable()->after('payload');
            $table->timestamp('locked_at')->nullable()->after('available_at');
            $table->string('locked_by', 64)->nullable()->after('locked_at');
            $table->unsignedInteger('recovery_attempts')->default(0)->after('locked_by');

            $table->index(['status', 'available_at'], 'external_operations_recovery_scan_index');
        });

        // Raw ALTER (not Blueprint::change()) to widen the enum in place -
        // the most portable, explicit way to add one value to a MySQL/
        // MariaDB ENUM without a doctrine/dbal enum-type workaround.
        DB::statement("ALTER TABLE external_operations MODIFY status ENUM('pending', 'succeeded', 'failed', 'exhausted') NOT NULL DEFAULT 'pending'");

        // Backfill: every existing row (all created moments ago, in the same
        // Phase A session, none of them recovery-eligible until this
        // migration exists) becomes immediately eligible rather than
        // permanently unrecoverable for lack of a value.
        DB::table('external_operations')->whereNull('available_at')->update(['available_at' => now()]);
    }

    public function down(): void
    {
        // Narrow 'exhausted' back to 'failed' before dropping the enum value,
        // so down() never leaves a row holding a status value the reverted
        // schema no longer declares.
        DB::table('external_operations')->where('status', 'exhausted')->update(['status' => 'failed']);
        DB::statement("ALTER TABLE external_operations MODIFY status ENUM('pending', 'succeeded', 'failed') NOT NULL DEFAULT 'pending'");

        Schema::table('external_operations', function (Blueprint $table) {
            $table->dropIndex('external_operations_recovery_scan_index');
            $table->dropColumn(['available_at', 'locked_at', 'locked_by', 'recovery_attempts']);
        });
    }
};
