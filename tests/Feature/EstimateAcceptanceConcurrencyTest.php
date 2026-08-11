<?php

namespace Tests\Feature;

use App\Models\AcceptEstimate;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Estimate;
use App\Models\EstimateItem;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\User;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A Task 4 item 7 (docs/erp/phase-a/posting-audit.md): real
 * multi-process proof that PublicUrlController::estimateAccept() - public,
 * unauthenticated, reachable with no rate limiting, previously
 * DB::beginTransaction()/DB::commit() with an unlocked "already signed"
 * check - cannot be double-submitted into two AcceptEstimate rows or two
 * invoices for the same estimate.
 *
 * NOT wrapped in DatabaseTransactions: each child process opens its own
 * connection and commits independently. Cleans up its own rows in
 * tearDown().
 */
class EstimateAcceptanceConcurrencyTest extends TestCase
{
    private ?int $companyId = null;
    private ?int $estimateId = null;

    protected function tearDown(): void
    {
        if ($this->estimateId !== null) {
            AcceptEstimate::where('estimate_id', $this->estimateId)->delete();
            Invoice::withoutGlobalScopes()->where('estimate_id', $this->estimateId)->delete();
            EstimateItem::where('estimate_id', $this->estimateId)->delete();
            Estimate::where('id', $this->estimateId)->delete();
        }

        parent::tearDown();
    }

    public function test_concurrent_public_acceptances_of_the_same_estimate_never_create_more_than_one_invoice(): void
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

        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $estimate = Estimate::create([
            'company_id' => $this->companyId,
            'client_id' => $admin->id,
            'estimate_number' => 'EST-CONC-TEST-' . uniqid(),
            'valid_till' => now()->addDays(30)->toDateString(),
            'sub_total' => 100,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 100,
            'currency_id' => $currencyId,
            'status' => 'sent',
        ]);
        $this->estimateId = $estimate->id;

        EstimateItem::create([
            'estimate_id' => $estimate->id,
            'item_name' => 'Concurrency Test Item',
            'type' => 'item',
            'quantity' => 1,
            'unit_price' => 100,
            'amount' => 100,
        ]);

        $scriptPath = base_path('tests/Support/accept_estimate_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processCount = 6;
        $processes = [];

        for ($i = 0; $i < $processCount; $i++) {
            $process = new Process([$phpBinary, $scriptPath, (string) $estimate->id]);
            $process->setEnv(['APP_ENV' => 'testing']);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        $statuses = [];
        $errors = [];

        foreach ($processes as $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $errors[] = $process->getErrorOutput();

                continue;
            }

            $decoded = json_decode(trim($process->getOutput()), true);
            $statuses[] = $decoded['status'] ?? 'unknown';
        }

        $this->assertSame([], $errors, 'Every child process must run to completion - errors: ' . implode(' | ', $errors));
        $this->assertCount($processCount, $statuses);

        // Phase A Task 5: every concurrent submission now resolves to
        // "success" (the winner by actually creating the acceptance, every
        // loser by resolving to that same already-existing result) - see
        // PublicUrlController::estimateAccept()'s docblock. The real proof
        // the race was closed is the DATABASE state below: many reported
        // successes, but only ever one underlying document.
        $this->assertSame(
            $processCount,
            count(array_filter($statuses, fn ($s) => $s === 'success')),
            'Every concurrent acceptance must resolve to success (either as the real winner, or by resolving to the winner\'s result) - got statuses: ' . json_encode($statuses)
        );

        $this->assertSame(1, AcceptEstimate::where('estimate_id', $estimate->id)->count(), 'Exactly one AcceptEstimate row may exist - more would mean the race was not closed.');
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('estimate_id', $estimate->id)->count(), 'Exactly one invoice may exist for this estimate.');
    }
}
