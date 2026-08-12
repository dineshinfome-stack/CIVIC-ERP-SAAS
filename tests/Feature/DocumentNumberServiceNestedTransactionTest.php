<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DocumentSequence;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\PhpExecutableFinder;
use Tests\TestCase;

/**
 * Phase A Task 0: proves (rather than assumes) what happens when
 * DocumentNumberService::allocate() is called NESTED inside a caller's own
 * DB::transaction() - the exact shape every real call site uses
 * (OrderController::store already does this today; every Invoice call site in
 * Task 1 will too) - and a genuine multi-process deadlock occurs during that
 * nested call.
 *
 * DocumentNumberServiceConcurrencyTest only proves allocate() is safe when IT
 * owns the outer transaction. Laravel's nested transactions are SAVEPOINTs,
 * not real nested transactions, and MySQL's deadlock rollback aborts the
 * entire physical transaction, not just the innermost savepoint - so the
 * standalone test's result does not automatically transfer to the nested
 * case. This test forces the same real contention (many concurrent processes
 * racing to initialize the same sequence row, which reliably produced a real
 * SQLSTATE 40001 deadlock in the standalone test) while each process also
 * writes an unrelated "marker" row in the SAME outer transaction, so a silent
 * partial commit (marker written but number lost, or vice versa) is directly
 * observable, not just inferred.
 */
class DocumentNumberServiceNestedTransactionTest extends TestCase
{
    private const CHILD_COUNT = 8;

    private ?int $companyId = null;

    protected function tearDown(): void
    {
        if ($this->companyId !== null) {
            DocumentSequence::withoutGlobalScopes()->where('company_id', $this->companyId)->delete();
            // Company::delete() (not a raw query-builder delete) so
            // CompanyObserver::deleting() fires and cleans up the
            // inventory_settings row Phase 1A now creates for every
            // company - a raw DB::table('companies')->delete() bypasses
            // that observer and is rejected by inventory_settings'
            // RESTRICT foreign key (docs/erp/phase-1/proposed-architecture.md §14d).
            \App\Models\Company::withoutGlobalScopes()->find($this->companyId)?->delete();
        }

        parent::tearDown();
    }

    public function test_nested_allocation_under_deadlock_never_silently_partially_commits(): void
    {
        $company = Company::create([
            'company_name' => 'Phase A Nested Tx Test Co ' . uniqid(),
            'company_email' => 'phase-a-nested-tx-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
        $this->companyId = $company->id;

        $scriptPath = base_path('tests/Support/nested_allocate_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processes = [];
        $markerSeriesByProcess = [];

        for ($i = 0; $i < self::CHILD_COUNT; $i++) {
            $markerSeries = 'nested-marker-' . $i . '-' . uniqid();
            $markerSeriesByProcess[$i] = $markerSeries;

            $process = new Process([$phpBinary, $scriptPath, (string) $company->id, 'purchase_order', $markerSeries]);
            $process->setEnv(['APP_ENV' => 'testing']);
            $process->setTimeout(30);
            $process->start(); // start all children before waiting on any - required to
            // actually create the race, same as DocumentNumberServiceConcurrencyTest.
            $processes[] = $process;
        }

        $succeeded = [];
        $failed = [];

        foreach ($processes as $i => $process) {
            $process->wait();

            if ($process->isSuccessful()) {
                $succeeded[$i] = json_decode(trim($process->getOutput()), true);
            } else {
                $failed[$i] = $process->getErrorOutput();
            }
        }

        // The actual contract this test exists to prove: every process that
        // reported success must have a marker row that really exists (its
        // outer transaction genuinely committed, number allocation included),
        // and every process that reported failure must have NO marker row
        // (its outer transaction genuinely rolled back, in full - the marker
        // write was not silently kept while the allocation failed, or vice
        // versa). This is the concrete, checkable definition of "no silent
        // partial commit" - not just "most processes got a number."
        $existingMarkerSeries = DocumentSequence::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('document_type', 'phase_a_nested_marker_test')
            ->pluck('series')
            ->all();

        foreach ($succeeded as $i => $result) {
            $this->assertContains(
                $markerSeriesByProcess[$i],
                $existingMarkerSeries,
                "Process $i reported success (allocated number {$result['number']}) but its marker row is missing - the outer transaction partially committed (number allocation survived, the caller's own write did not)."
            );
        }

        foreach ($failed as $i => $errorOutput) {
            $this->assertNotContains(
                $markerSeriesByProcess[$i],
                $existingMarkerSeries,
                "Process $i reported failure ($errorOutput) but its marker row exists anyway - the outer transaction partially committed (the caller's own write survived a failed number allocation)."
            );
        }

        // Every number actually allocated (by a process that also, per the
        // checks above, genuinely committed its marker) must still be
        // distinct - the same core numbering guarantee as the standalone
        // test, now proven under nesting instead of assumed to transfer.
        $numbers = array_column($succeeded, 'number');
        $this->assertCount(
            count($numbers),
            array_unique($numbers),
            'All numbers allocated via a nested transaction must be distinct - duplicates: ' . json_encode($numbers)
        );

        // Record what actually happened for the human report this task
        // requires (docs/erp/phase-a/numbering-design.md) - not asserted
        // either way here, since a good outcome could legitimately be "all 8
        // succeeded" (retry-inside-nesting turned out safe) or "some failed
        // loudly, none partially committed" (retry-inside-nesting is unsafe
        // under a real deadlock and must be refactored per the plan's
        // mandatory condition 2) - both are compatible with every assertion
        // above; only a silent partial commit is not.
        fwrite(STDERR, sprintf(
            "\n[nested-transaction result] succeeded=%d failed=%d errors=%s\n",
            count($succeeded),
            count($failed),
            json_encode(array_values($failed))
        ));
    }
}
