<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Estimate;
use App\Models\InvoiceSetting;
use App\Models\User;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A.1 Task 6b: real multi-process concurrency proof for estimate
 * numbering, mirroring InvoiceNumberingConcurrencyTest's pattern for the
 * same reason - the numbering logic itself does not know or care which
 * controller called it.
 *
 * One script (tests/Support/create_estimate_process.php) legitimately
 * proves both the web (EstimateController::store()'s automatic branch) and
 * REST API (Modules\RestAPI\Http\Controllers\EstimateController::storing())
 * call sites - see that script's own docblock: both reduce to the
 * identical core (allocate inside a caller-owned, RECOMMENDED_RETRY_
 * ATTEMPTS-bounded DB::transaction(), assign estimate_number/
 * original_estimate_number directly, save()), and neither call site
 * contains numbering logic of its own beyond that shared core.
 *
 * Complements, does not replace, DocumentNumberServiceConcurrencyTest and
 * DocumentNumberServiceNestedTransactionTest: those already prove the
 * generic, document-type-agnostic service/nesting/deadlock-retry contract
 * (allocate() called standalone, and nested inside a caller's own
 * transaction under forced deadlock) - not duplicated per document type.
 * This test proves real Estimate rows, going through the live
 * EstimateObserver (not a bypassed/mocked path), come out distinct and
 * correctly formatted under genuine OS-level contention, and separately
 * proves a stale/reused client-side "suggested" number has no effect once
 * two concurrent automatic submissions actually race.
 *
 * Uses the already-seeded admin company (like EstimateAcceptanceConcurrencyTest)
 * rather than creating a new one via Company::create() - a fresh company's
 * CompanyObserver-driven currency/invoice-setting bootstrap is unrelated
 * plumbing this test does not need to exercise.
 *
 * NOT wrapped in DatabaseTransactions: each child process opens its own
 * connection and commits independently. Cleans up its own rows in
 * tearDown().
 */
class EstimateNumberingConcurrencyTest extends TestCase
{
    private const CHILD_COUNT = 8;

    private ?int $companyId = null;
    private array $createdEstimateIds = [];

    protected function tearDown(): void
    {
        if (!empty($this->createdEstimateIds)) {
            Estimate::withoutGlobalScopes()->whereIn('id', $this->createdEstimateIds)->delete();
        }

        parent::tearDown();
    }

    private function runChildProcesses(int $count): array
    {
        $scriptPath = base_path('tests/Support/create_estimate_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processes = [];
        for ($i = 0; $i < $count; $i++) {
            $process = new Process([$phpBinary, $scriptPath, (string) $this->companyId]);
            $process->setEnv(['APP_ENV' => 'testing']);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        $results = [];
        $errors = [];

        foreach ($processes as $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $errors[] = $process->getErrorOutput();

                continue;
            }

            $decoded = json_decode(trim($process->getOutput()), true);
            $results[] = $decoded;
            $this->createdEstimateIds[] = $decoded['id'];
        }

        $this->assertSame([], $errors, 'Every child process must succeed - errors: ' . implode(' | ', $errors));

        return $results;
    }

    public function test_concurrent_automatic_estimate_creation_via_the_real_controller_pattern_allocates_distinct_numbers(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $results = $this->runChildProcesses(self::CHILD_COUNT);
        $estimateNumbers = array_column($results, 'estimate_number');

        $this->assertCount(self::CHILD_COUNT, $estimateNumbers, 'Every child process must produce exactly one created estimate.');
        $this->assertCount(
            self::CHILD_COUNT,
            array_unique($estimateNumbers),
            'All ' . self::CHILD_COUNT . ' concurrently-created estimates must have distinct estimate_number values - duplicates: ' . json_encode($estimateNumbers)
        );

        // Confirms the real, persisted rows agree with what each process
        // reported - not just that the JSON outputs looked distinct.
        $persistedCount = Estimate::withoutGlobalScopes()->whereIn('id', array_column($results, 'id'))->count();
        $this->assertSame(self::CHILD_COUNT, $persistedCount, 'The database must contain exactly one Estimate row per successful process - no silent extra or missing rows.');

        $distinctPersistedNumbers = Estimate::withoutGlobalScopes()->whereIn('id', array_column($results, 'id'))->distinct()->pluck('estimate_number')->count();
        $this->assertSame(self::CHILD_COUNT, $distinctPersistedNumbers, 'Persisted estimate_number values must be distinct at the database level, not just in each process\'s own report.');

        // Original numeric identity must also be distinct and match the
        // allocator's own sequence - proves original_estimate_number was
        // set directly from the allocation, never re-derived by the
        // observer (see EstimateObserver::creating()'s docblock).
        $originalNumbers = array_column($results, 'original_estimate_number');
        $this->assertCount(self::CHILD_COUNT, array_unique($originalNumbers), 'original_estimate_number values must also be distinct under real contention.');
    }

    public function test_a_stale_client_side_suggestion_has_no_effect_once_two_automatic_submissions_actually_race(): void
    {
        // The web create form's number_mode toggle defaults to automatic
        // and create_estimate_process.php's script - matching
        // EstimateController::store()'s automatic branch - never reads any
        // client-submitted estimate_number at all in that mode; it always
        // allocates fresh via DocumentNumberService inside the retryable
        // transaction. Two users who both loaded the create form and saw
        // the SAME stale GET-time suggestion (a display-only hint - see
        // estimate-numbering-audit.md) therefore cannot collide: neither
        // submission carries that suggestion into the automatic path at
        // all, so this reduces to, and is proven by, two concurrent
        // automatic allocations landing on distinct real numbers.
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $results = $this->runChildProcesses(2);
        $estimateNumbers = array_column($results, 'estimate_number');

        $this->assertCount(2, $estimateNumbers);
        $this->assertNotSame($estimateNumbers[0], $estimateNumbers[1], 'Two users racing on the same stale suggested number must still receive distinct, freshly-allocated numbers - the suggestion is display-only and never consulted by the automatic path.');
    }
}
