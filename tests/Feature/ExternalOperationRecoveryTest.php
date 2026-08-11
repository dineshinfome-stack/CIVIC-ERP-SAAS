<?php

namespace Tests\Feature;

use App\Console\Commands\RecoverExternalOperations;
use App\Models\Company;
use App\Models\ExternalOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Phase A outbox-recovery correction (docs/erp/phase-a/outbox-recovery.md):
 * proves App\Console\Commands\RecoverExternalOperations closes the gap
 * Task 8/9's review found - a durable external_operations row whose
 * ->afterCommit() job dispatch never happened (process died in the gap
 * between the owning transaction committing and the dispatch actually
 * running) previously sat at status='pending' forever, since nothing
 * revisits a `jobs` row that was never created. These tests exercise the
 * recovery command directly against hand-built external_operations rows
 * (not through the full controller/observer pipeline, which is already
 * covered by PaymentReceiptUploadTest, InvoiceExternalIntegrationsTest, and
 * PurchaseOrderFileProcessing(Retry)Test) - this file is about the
 * recovery layer's own claim/backoff/exhaustion logic, at the layer where
 * it actually lives.
 *
 * DatabaseTransactions (not DatabaseTransactions-avoiding, unlike
 * PaymentReceiptUploadTest): the recovery command's own job dispatch calls
 * ->onConnection('database') WITHOUT ->afterCommit() (there is no
 * application transaction for it to defer past - the claim UPDATE is
 * already a standalone, immediately-committed statement), so the resulting
 * `jobs` row is visible to assertions within the same wrapped test
 * transaction exactly like any other write; auto-rollback cleans up safely
 * so no manual teardown bookkeeping is needed.
 */
class ExternalOperationRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyAId;
    private User $admin;
    private ?Company $companyB = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyAId = $this->admin->company_id;
        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyAId)]);

        DB::table('external_operations')->delete();
        DB::table('jobs')->delete();
    }

    private function makeCompanyB(): Company
    {
        return $this->companyB ??= Company::create([
            'company_name' => 'Outbox Recovery Company B ' . uniqid(),
            'company_email' => 'outbox-recovery-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
    }

    /** @return array{id:int} */
    private function makeOperation(array $overrides = []): object
    {
        $id = DB::table('external_operations')->insertGetId(array_merge([
            'company_id' => $this->companyAId,
            'operation' => ExternalOperation::OPERATION_PAYMENT_RECEIPT_UPLOAD,
            'subject_type' => 'payment',
            'subject_id' => random_int(100000, 999999),
            'status' => ExternalOperation::STATUS_PENDING,
            'attempts' => 0,
            'recovery_attempts' => 0,
            'available_at' => now()->subMinute(),
            'locked_at' => null,
            'locked_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return (object) ['id' => $id];
    }

    private function runRecovery(): void
    {
        Artisan::call('external-operations:recover');
    }

    private function dispatchedJobDisplayNames(): array
    {
        return DB::table('jobs')->get()->map(
            fn ($row) => json_decode($row->payload, true)['displayName']
        )->all();
    }

    private function fresh(int $id): object
    {
        return DB::table('external_operations')->find($id);
    }

    // --- 1. A committed operation with no queue job is recovered ---

    public function test_an_orphaned_pending_operation_with_no_queue_job_is_recovered(): void
    {
        $operation = $this->makeOperation();

        $this->assertSame(0, DB::table('jobs')->count(), 'Precondition: no queue job exists for this operation yet - simulating the crash-before-dispatch gap.');

        $this->runRecovery();

        $this->assertSame(1, DB::table('jobs')->count(), 'The recovery sweep must dispatch exactly one job for the orphaned operation.');
        $this->assertSame(['App\\Jobs\\UploadPaymentReceiptJob'], $this->dispatchedJobDisplayNames());

        $row = $this->fresh($operation->id);
        $this->assertSame(1, (int) $row->recovery_attempts, 'recovery_attempts must be incremented exactly once for the one claim that occurred.');
        $this->assertNull($row->locked_at, 'The claim lock must be released immediately after a successful dispatch.');
        $this->assertNull($row->locked_by);
        $this->assertGreaterThan(now()->toDateTimeString(), $row->available_at, 'Backoff must push available_at into the future so this row is not immediately re-claimed.');
        $this->assertSame(ExternalOperation::STATUS_PENDING, $row->status, 'Recovery only ever dispatches - it never itself flips status to succeeded/failed, that remains the job\'s own responsibility.');
    }

    public function test_a_failed_operation_under_the_recovery_cap_is_also_redispatched(): void
    {
        $operation = $this->makeOperation(['status' => ExternalOperation::STATUS_FAILED, 'last_error' => 'boom', 'attempts' => 3]);

        $this->runRecovery();

        $this->assertSame(1, DB::table('jobs')->count());
        $row = $this->fresh($operation->id);
        $this->assertSame(1, (int) $row->recovery_attempts);
    }

    public function test_an_operation_not_yet_past_its_grace_period_is_left_alone(): void
    {
        $operation = $this->makeOperation(['available_at' => now()->addMinutes(ExternalOperation::RECOVERY_GRACE_MINUTES)]);

        $this->runRecovery();

        $this->assertSame(0, DB::table('jobs')->count(), 'A freshly created row still inside its creation grace period must never be claimed - it may still be mid-flight on the normal afterCommit path.');
        $row = $this->fresh($operation->id);
        $this->assertSame(0, (int) $row->recovery_attempts);
    }

    // --- 2. (Concurrency proven separately, in ExternalOperationRecoveryConcurrencyTest) ---

    // --- 3. Succeeded operations are skipped ---

    public function test_a_succeeded_operation_is_never_redispatched(): void
    {
        $operation = $this->makeOperation(['status' => ExternalOperation::STATUS_SUCCEEDED, 'external_id' => 'file.pdf']);

        $this->runRecovery();

        $this->assertSame(0, DB::table('jobs')->count(), 'A succeeded operation must never be redispatched, regardless of how long ago it succeeded.');
        $row = $this->fresh($operation->id);
        $this->assertSame(0, (int) $row->recovery_attempts, 'A succeeded row must be completely untouched by the recovery sweep.');
    }

    public function test_an_exhausted_operation_is_never_redispatched(): void
    {
        $operation = $this->makeOperation([
            'status' => ExternalOperation::STATUS_EXHAUSTED,
            'recovery_attempts' => RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS,
        ]);

        $this->runRecovery();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(ExternalOperation::STATUS_EXHAUSTED, $this->fresh($operation->id)->status);
    }

    // --- 4. Retry/backoff behavior ---

    public function test_backoff_prevents_immediate_reclaim_and_widens_on_each_recovery_attempt(): void
    {
        $operation = $this->makeOperation();

        $this->runRecovery();
        $afterFirst = $this->fresh($operation->id);
        $this->assertSame(1, (int) $afterFirst->recovery_attempts);
        $firstAvailableAt = $afterFirst->available_at;

        // Immediately re-running must not reclaim it - available_at is now
        // in the future (5-minute first backoff step).
        $this->runRecovery();
        $this->assertSame(1, DB::table('jobs')->count(), 'A second sweep before the backoff window elapses must not dispatch a second job.');
        $this->assertSame(1, (int) $this->fresh($operation->id)->recovery_attempts);

        // Simulate the backoff window having elapsed (the job failed again
        // in the meantime) and confirm the SECOND recovery attempt widens
        // the backoff further (15 minutes > 5 minutes).
        DB::table('external_operations')->where('id', $operation->id)->update([
            'status' => ExternalOperation::STATUS_FAILED,
            'available_at' => now()->subMinute(),
        ]);
        $this->runRecovery();

        $afterSecond = $this->fresh($operation->id);
        $this->assertSame(2, (int) $afterSecond->recovery_attempts);
        $this->assertGreaterThan($firstAvailableAt, $afterSecond->available_at, 'Each successive recovery attempt must push available_at further out (widening backoff), not reuse the same short interval.');
        $this->assertSame(2, DB::table('jobs')->count());
    }

    public function test_a_stale_claim_from_a_crashed_recovery_process_becomes_reclaimable(): void
    {
        $operation = $this->makeOperation([
            'locked_at' => now()->subMinutes(RecoverExternalOperations::STALE_CLAIM_MINUTES + 1),
            'locked_by' => 'a-recovery-process-that-crashed-mid-claim',
        ]);

        $this->runRecovery();

        $this->assertSame(1, DB::table('jobs')->count(), 'A lock older than the stale-claim threshold must be treated as abandoned and reclaimed.');
        $this->assertNull($this->fresh($operation->id)->locked_by);
    }

    public function test_a_fresh_claim_still_within_the_stale_window_is_not_stolen(): void
    {
        $this->makeOperation([
            'locked_at' => now()->subMinutes(1),
            'locked_by' => 'a-recovery-process-that-is-still-legitimately-running',
        ]);

        $this->runRecovery();

        $this->assertSame(0, DB::table('jobs')->count(), 'A lock well within the stale-claim window must not be reclaimed by a concurrent/subsequent sweep.');
    }

    // --- 5. Terminal failures remain operationally visible ---

    public function test_reaching_the_recovery_attempt_cap_marks_the_operation_exhausted_not_silently_dropped(): void
    {
        $operation = $this->makeOperation([
            'status' => ExternalOperation::STATUS_FAILED,
            'recovery_attempts' => RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS,
            'last_error' => 'external API permanently unreachable in this test',
        ]);

        Log::shouldReceive('critical')->once()->withArgs(fn (string $message) => str_contains($message, (string) $operation->id));

        $this->runRecovery();

        $row = $this->fresh($operation->id);
        $this->assertSame(ExternalOperation::STATUS_EXHAUSTED, $row->status, 'An operation that has exhausted its recovery attempts must be marked with a distinct, queryable terminal status.');
        $this->assertSame(0, DB::table('jobs')->count(), 'An already-exhausted operation must not receive one more dispatch on the same sweep that exhausts it.');
        $this->assertNotNull($row->last_error, 'The last known error must remain readable for operator diagnosis even once terminal.');

        $stillQueryable = DB::table('external_operations')->where('status', ExternalOperation::STATUS_EXHAUSTED)->where('id', $operation->id)->exists();
        $this->assertTrue($stillQueryable, 'Exhausted operations must remain queryable by status - that is what "operationally visible" means in practice.');
    }

    /**
     * Regression test for the markExhausted() race (docs/erp/phase-a/
     * outbox-recovery.md "Correction: succeeded is terminal under
     * concurrency"): the original implementation SELECTed candidate ids and
     * then ran one bulk UPDATE ... WHERE id IN (ids) with no re-check of
     * status at write time - a row that reached 'succeeded' between the
     * SELECT and the UPDATE would have been blindly overwritten to
     * 'exhausted'. This proves the specific, literal requirement (never
     * change a succeeded operation to exhausted) holds even when the row
     * also satisfies every OTHER exhaustion condition (status history aside,
     * recovery_attempts is already at the cap) - the fixed per-row atomic
     * conditional UPDATE re-checks status itself, not just infers safety
     * from recovery_attempts. See
     * ExternalOperationRecoveryConcurrencyTest::
     * test_a_row_that_succeeds_mid_sweep_is_never_overwritten_to_exhausted
     * for the real multi-process proof of the actual race window this
     * guards against.
     */
    public function test_a_succeeded_operation_at_the_exhaustion_cap_is_never_overwritten_to_exhausted(): void
    {
        $operation = $this->makeOperation([
            'status' => ExternalOperation::STATUS_SUCCEEDED,
            'recovery_attempts' => RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS,
            'external_id' => 'already-uploaded.pdf',
        ]);

        Log::shouldReceive('critical')->never();

        $this->runRecovery();

        $row = $this->fresh($operation->id);
        $this->assertSame(ExternalOperation::STATUS_SUCCEEDED, $row->status, 'A succeeded operation must never be overwritten to exhausted, even though it also satisfies the recovery_attempts >= cap condition.');
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_row_under_an_active_claim_at_the_exhaustion_cap_is_not_exhausted_out_from_under_it(): void
    {
        $operation = $this->makeOperation([
            'status' => ExternalOperation::STATUS_FAILED,
            'recovery_attempts' => RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS,
            'locked_at' => now()->subMinute(),
            'locked_by' => 'a-recovery-process-currently-mid-dispatch',
        ]);

        Log::shouldReceive('critical')->never();

        $this->runRecovery();

        $row = $this->fresh($operation->id);
        $this->assertSame(ExternalOperation::STATUS_FAILED, $row->status, 'A row currently protected by an active (non-stale) claim must not be exhausted out from under whatever that claim is doing.');
        $this->assertNotNull($row->locked_at, 'The active claim itself must be left untouched by the exhaustion sweep.');

        // Once the claim goes stale (the process holding it presumably
        // crashed too), the row is no longer protected and correctly
        // becomes exhausted on the next sweep.
        DB::table('external_operations')->where('id', $operation->id)->update([
            'locked_at' => now()->subMinutes(RecoverExternalOperations::STALE_CLAIM_MINUTES + 1),
        ]);

        Log::shouldReceive('critical')->once();
        $this->runRecovery();

        $this->assertSame(ExternalOperation::STATUS_EXHAUSTED, $this->fresh($operation->id)->status);
    }

    public function test_exhaustion_logs_exactly_once_per_row_actually_transitioned(): void
    {
        $opOne = $this->makeOperation(['status' => ExternalOperation::STATUS_FAILED, 'recovery_attempts' => RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS]);
        $opTwo = $this->makeOperation(['status' => ExternalOperation::STATUS_PENDING, 'recovery_attempts' => RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS]);
        // A third, already-exhausted row must not be re-logged on a later sweep.
        $opThree = $this->makeOperation(['status' => ExternalOperation::STATUS_EXHAUSTED, 'recovery_attempts' => RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS]);

        Log::shouldReceive('critical')->once()->withArgs(fn (string $m) => str_contains($m, (string) $opOne->id));
        Log::shouldReceive('critical')->once()->withArgs(fn (string $m) => str_contains($m, (string) $opTwo->id));

        $this->runRecovery();

        $this->assertSame(ExternalOperation::STATUS_EXHAUSTED, $this->fresh($opOne->id)->status);
        $this->assertSame(ExternalOperation::STATUS_EXHAUSTED, $this->fresh($opTwo->id)->status);
        $this->assertSame(ExternalOperation::STATUS_EXHAUSTED, $this->fresh($opThree->id)->status);
    }

    public function test_an_operation_one_attempt_under_the_cap_is_still_retried_not_exhausted(): void
    {
        $operation = $this->makeOperation([
            'status' => ExternalOperation::STATUS_FAILED,
            'recovery_attempts' => RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS - 1,
        ]);

        $this->runRecovery();

        $row = $this->fresh($operation->id);
        $this->assertSame(ExternalOperation::STATUS_FAILED, $row->status, 'One attempt below the cap must still be genuinely retried, not preemptively marked terminal.');
        $this->assertSame(RecoverExternalOperations::MAX_RECOVERY_ATTEMPTS, (int) $row->recovery_attempts);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    // --- 6. Tenant scoping is enforced ---

    public function test_operations_from_two_different_companies_are_each_recovered_independently_and_correctly(): void
    {
        $companyB = $this->makeCompanyB();

        $opA = $this->makeOperation([
            'company_id' => $this->companyAId,
            'operation' => ExternalOperation::OPERATION_PURCHASE_ORDER_ITEM_IMAGE_UPLOAD,
            'subject_type' => 'purchase_item',
            'subject_id' => 111111,
        ]);

        $opB = $this->makeOperation([
            'company_id' => $companyB->id,
            'operation' => ExternalOperation::OPERATION_INVOICE_CALENDAR_SYNC,
            'subject_type' => 'invoice',
            'subject_id' => 222222,
        ]);

        $this->runRecovery();

        $this->assertSame(2, DB::table('jobs')->count());

        $names = $this->dispatchedJobDisplayNames();
        sort($names);
        $this->assertSame(['App\\Jobs\\SyncInvoiceCalendarJob', 'Modules\\Purchase\\Jobs\\UploadPurchaseOrderItemImageJob'], $names, 'Each company\'s operation must be routed to the job class matching ITS OWN operation type, never the other company\'s.');

        // company_id/subject_id/subject_type are never mutated by recovery -
        // only status/lock/backoff bookkeeping columns are.
        $rowA = $this->fresh($opA->id);
        $this->assertSame($this->companyAId, (int) $rowA->company_id);
        $this->assertSame(111111, (int) $rowA->subject_id);

        $rowB = $this->fresh($opB->id);
        $this->assertSame($companyB->id, (int) $rowB->company_id);
        $this->assertSame(222222, (int) $rowB->subject_id);

        // The exact constructor argument the calendar job was dispatched
        // with must be company B's own invoice id, never company A's
        // purchase item id or any other cross-wired value.
        $payloads = DB::table('jobs')->pluck('payload');
        $calendarPayload = $payloads->first(fn ($p) => str_contains($p, 'SyncInvoiceCalendarJob'));
        $this->assertMatchesRegularExpression('/invoiceId\\\\?";i:222222;/', $calendarPayload, 'The recovered calendar-sync job must carry company B\'s own invoice id, not a cross-tenant value.');
    }

    public function test_a_mixed_batch_across_companies_claims_each_row_independently(): void
    {
        $companyB = $this->makeCompanyB();

        for ($i = 0; $i < 3; $i++) {
            $this->makeOperation(['company_id' => $this->companyAId, 'subject_id' => 300000 + $i]);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->makeOperation(['company_id' => $companyB->id, 'subject_id' => 400000 + $i]);
        }

        $this->runRecovery();

        $this->assertSame(5, DB::table('jobs')->count(), 'Every eligible operation across every company must be claimed and dispatched in one sweep, up to --limit.');
    }
}
