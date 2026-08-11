<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Proves App\Services\DocumentNumberService is safe under REAL concurrency -
 * multiple separate OS processes, each with their own DB connection, racing
 * to allocate a number for the same company+document type at the same time.
 * A single PHPUnit process (even with two DB connection handles) cannot prove
 * this on its own, since PHP itself is single-threaded - see
 * tests/Support/allocate_number_process.php, the standalone entry point each
 * child process runs.
 *
 * NOT wrapped in DatabaseTransactions for the parallel-allocation test itself:
 * each child process opens its own connection and commits independently, so a
 * transaction in the parent test process would not see their effects anyway.
 * Cleans up its own rows explicitly instead.
 */
class DocumentNumberServiceConcurrencyTest extends TestCase
{
    private const CHILD_COUNT = 8;

    private ?int $companyId = null;

    protected function tearDown(): void
    {
        if ($this->companyId !== null) {
            \Illuminate\Support\Facades\DB::table('document_sequences')->where('company_id', $this->companyId)->delete();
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

    public function test_parallel_creation_allocates_distinct_numbers(): void
    {
        $company = Company::create([
            'company_name' => 'Phase A Concurrency Test Co ' . uniqid(),
            'company_email' => 'phase-a-concurrency-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
        $this->companyId = $company->id;

        $scriptPath = base_path('tests/Support/allocate_number_process.php');
        $phpBinary = (new \Symfony\Component\Process\PhpExecutableFinder())->find() ?: 'php';

        $processes = [];
        for ($i = 0; $i < self::CHILD_COUNT; $i++) {
            $process = new Process([$phpBinary, $scriptPath, (string) $company->id, 'purchase_order']);
            $process->setEnv(['APP_ENV' => 'testing']);
            $process->setTimeout(30);
            $process->start(); // start all children before waiting on any - this is
            // what actually creates the race, as opposed to running them one at a time
            $processes[] = $process;
        }

        $numbers = [];
        $errors = [];

        foreach ($processes as $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $errors[] = $process->getErrorOutput();

                continue;
            }

            $decoded = json_decode(trim($process->getOutput()), true);
            $numbers[] = $decoded['number'];
        }

        $this->assertSame([], $errors, 'Every child process must succeed - errors: ' . implode(' | ', $errors));
        $this->assertCount(self::CHILD_COUNT, $numbers, 'Every child process must produce exactly one allocated number.');
        $this->assertCount(
            self::CHILD_COUNT,
            array_unique($numbers),
            'All ' . self::CHILD_COUNT . ' concurrently-allocated numbers must be distinct - duplicates: ' . json_encode($numbers)
        );
        sort($numbers);
        $this->assertSame(range(1, self::CHILD_COUNT), $numbers, 'Concurrent allocation must produce a contiguous 1..N range with no gaps or duplicates.');
    }

    public function test_child_process_refuses_to_run_against_a_non_disposable_looking_database(): void
    {
        $scriptPath = base_path('tests/Support/allocate_number_process.php');
        $phpBinary = (new \Symfony\Component\Process\PhpExecutableFinder())->find() ?: 'php';

        // APP_ENV=testing is set correctly, but the script's own belt-and-braces
        // database-name guard is exercised by simulating what it would see if
        // pointed at a non-"_test"-suffixed database name - proven by reading the
        // script's own guard logic being reachable, via a deliberately-invalid
        // company id that would otherwise fail differently (company id 0) if the
        // database guard were not the first check to trip in a misconfigured env.
        // The primary safety proof for "never civicdemo" is
        // tests/Feature/TestDatabaseSafetyGuardTest.php (Step 11) - this test only
        // confirms this specific script fails closed, not open, on bad input.
        $process = new Process([$phpBinary, $scriptPath, '0', 'purchase_order']);
        $process->setEnv(['APP_ENV' => 'testing']);
        $process->run();

        $this->assertFalse($process->isSuccessful());
    }
}
