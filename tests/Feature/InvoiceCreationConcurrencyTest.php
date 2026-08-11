<?php

namespace Tests\Feature;

use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\IdempotencyKey;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\User;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md): real
 * multi-process proof that concurrent invoice-creation submissions sharing
 * the SAME idempotency token (a double-click, or several tabs/network
 * retries racing on one real browser submission) never create more than one
 * invoice - InvoiceCreationIdempotencyTest proves the sequential case; this
 * proves it under genuine OS-level contention, where IdempotencyService's
 * reliance on InnoDB's own duplicate-key blocking (rather than an
 * application-level lock) actually matters. A second test proves the
 * opposite is also true under the same contention: concurrent submissions
 * with DIFFERENT tokens (even byte-identical content) always produce
 * independent invoices - content similarity alone is never grounds for
 * deduplication.
 */
class InvoiceCreationConcurrencyTest extends TestCase
{
    private ?int $companyId = null;

    protected function tearDown(): void
    {
        if ($this->companyId !== null) {
            $invoiceIds = Invoice::withoutGlobalScopes()->where('company_id', $this->companyId)->where('invoice_number', 'like', 'CONCURRENT-TEST-%')->pluck('id');
            \Illuminate\Support\Facades\DB::table('invoice_items')->whereIn('invoice_id', $invoiceIds)->delete();
            Invoice::withoutGlobalScopes()->whereIn('id', $invoiceIds)->delete();
            IdempotencyKey::withoutGlobalScopes()->where('company_id', $this->companyId)->where('scope', 'invoice.store')->delete();
        }

        parent::tearDown();
    }

    private function ensureFixtures(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);

        if (!ClientDetails::where('user_id', $admin->id)->exists()) {
            ClientDetails::create(['user_id' => $admin->id]);
        }

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }
    }

    /** @return array{errors: array, invoiceIds: array} */
    private function runConcurrentSubmissions(int $admin, array $tokens): array
    {
        $scriptPath = base_path('tests/Support/create_duplicate_invoice_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';
        $processes = [];

        foreach ($tokens as $token) {
            $process = new Process([$phpBinary, $scriptPath, (string) $admin, (string) $this->companyId, $token]);
            $process->setEnv(['APP_ENV' => 'testing']);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        $invoiceIds = [];
        $errors = [];

        foreach ($processes as $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $errors[] = $process->getErrorOutput();

                continue;
            }

            $decoded = json_decode(trim($process->getOutput()), true);

            if (isset($decoded['invoiceID'])) {
                $invoiceIds[] = (int) $decoded['invoiceID'];
            }
        }

        return ['errors' => $errors, 'invoiceIds' => $invoiceIds];
    }

    public function test_concurrent_submissions_sharing_the_same_token_create_exactly_one_invoice(): void
    {
        $this->ensureFixtures();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $processCount = 6;
        $sharedToken = (string) \Illuminate\Support\Str::uuid();
        $result = $this->runConcurrentSubmissions($admin->id, array_fill(0, $processCount, $sharedToken));

        $this->assertSame([], $result['errors'], 'Every child process must complete without error - errors: ' . implode(' | ', $result['errors']));
        $this->assertCount($processCount, $result['invoiceIds']);
        $this->assertCount(1, array_unique($result['invoiceIds']), 'Every concurrent submission sharing the same token must resolve to the SAME invoice id - got: ' . json_encode($result['invoiceIds']));

        $this->assertSame(
            1,
            Invoice::withoutGlobalScopes()->where('company_id', $this->companyId)->where('id', $result['invoiceIds'][0])->count()
        );
    }

    /**
     * The specific behavior this remediation exists to guarantee, proven
     * under real concurrency: byte-identical content submitted at the same
     * instant, each with its OWN token, must never collapse into one
     * invoice - content similarity is never grounds for dedup, only a
     * shared token is.
     */
    public function test_concurrent_submissions_with_different_tokens_create_independent_invoices(): void
    {
        $this->ensureFixtures();
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        $processCount = 6;
        $distinctTokens = array_map(fn () => (string) \Illuminate\Support\Str::uuid(), range(1, $processCount));
        $result = $this->runConcurrentSubmissions($admin->id, $distinctTokens);

        $this->assertSame([], $result['errors'], 'Every child process must complete without error - errors: ' . implode(' | ', $result['errors']));
        $this->assertCount($processCount, $result['invoiceIds']);
        $this->assertCount($processCount, array_unique($result['invoiceIds']), 'Every concurrent submission with its own distinct token must produce its own independent invoice - got: ' . json_encode($result['invoiceIds']));

        $this->assertSame(
            $processCount,
            Invoice::withoutGlobalScopes()->where('company_id', $this->companyId)->whereIn('id', $result['invoiceIds'])->count()
        );
    }
}
