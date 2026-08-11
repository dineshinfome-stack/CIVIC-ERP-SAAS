<?php

namespace Tests\Feature;

use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\RecurringInvoice;
use App\Models\User;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md): real
 * multi-process proof that two "scheduler workers" (or a manual
 * "generate now" racing a scheduled run) generating the SAME occurrence of
 * the SAME recurring profile at the same time never produce two invoices -
 * RecurringInvoiceIdempotencyTest proves the sequential case; this proves
 * it under genuine OS-level contention, where the RecurringInvoice row
 * lock in AutoCreateRecurringInvoices::invoiceCreate() actually matters.
 */
class RecurringInvoiceConcurrencyTest extends TestCase
{
    private ?int $companyId = null;
    private ?int $recurringId = null;

    protected function tearDown(): void
    {
        if ($this->recurringId !== null) {
            Invoice::withoutGlobalScopes()->where('invoice_recurring_id', $this->recurringId)->delete();
            RecurringInvoice::withoutGlobalScopes()->where('id', $this->recurringId)->delete();
        }

        parent::tearDown();
    }

    public function test_concurrent_generation_of_the_same_occurrence_creates_exactly_one_invoice(): void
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

        $recurring = RecurringInvoice::create([
            'client_id' => $admin->id,
            'issue_date' => now()->format('Y-m-d'),
            'due_date' => now()->addDays(15)->format('Y-m-d'),
            'sub_total' => 100,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 100,
            'currency_id' => $currencyId,
            'rotation' => 'monthly',
            'unlimited_recurring' => 1,
            'status' => 'active',
            'show_shipping_address' => 0,
        ]);
        $this->recurringId = $recurring->id;

        $scriptPath = base_path('tests/Support/generate_recurring_invoice_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processCount = 6;
        $processes = [];

        for ($i = 0; $i < $processCount; $i++) {
            $process = new Process([$phpBinary, $scriptPath, (string) $admin->id, (string) $this->companyId, (string) $recurring->id]);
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

        $this->assertSame([], $errors, 'Every child process must complete without error - errors: ' . implode(' | ', $errors));
        $this->assertCount($processCount, $invoiceIds);
        $this->assertCount(1, array_unique($invoiceIds), 'Every concurrent generation attempt must resolve to the SAME invoice id - got: ' . json_encode($invoiceIds));

        $this->assertSame(
            1,
            Invoice::withoutGlobalScopes()->where('invoice_recurring_id', $recurring->id)->count()
        );
    }
}
