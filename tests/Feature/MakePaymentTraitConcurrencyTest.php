<?php

namespace Tests\Feature;

use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md), item 11: real
 * multi-process proof that two concurrent deliveries of the SAME gateway
 * callback (identical transaction id - a genuine webhook retry/duplicate
 * delivery) never produce two payment rows for the same invoice, and that
 * the losing request resolves cleanly to the winner's row instead of
 * surfacing an unhandled duplicate-key error (see MakePaymentTrait's
 * updated docblock for why this race is reachable even with the lookup
 * query in place).
 */
class MakePaymentTraitConcurrencyTest extends TestCase
{
    private ?int $companyId = null;
    private ?int $invoiceId = null;

    protected function tearDown(): void
    {
        if ($this->invoiceId !== null) {
            Payment::withoutGlobalScopes()->where('invoice_id', $this->invoiceId)->delete();
            Invoice::withoutGlobalScopes()->where('id', $this->invoiceId)->delete();
        }

        parent::tearDown();
    }

    public function test_concurrent_gateway_callbacks_with_the_same_transaction_id_create_exactly_one_payment(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);

        $clientDetails = ClientDetails::where('company_id', $this->companyId)->first();
        $currency = Currency::where('company_id', $this->companyId)->firstOrFail();

        $invoice = Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $this->companyId,
            'client_id' => $clientDetails?->user_id ?? $admin->id,
            'currency_id' => $currency->id,
            'invoice_number' => 'TASK5-GATEWAY-TEST-' . uniqid(),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));
        $this->invoiceId = $invoice->id;

        $transactionId = 'TASK5-TXN-' . uniqid();

        $scriptPath = base_path('tests/Support/make_payment_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processCount = 6;
        $processes = [];

        for ($i = 0; $i < $processCount; $i++) {
            $process = new Process([$phpBinary, $scriptPath, (string) $admin->id, (string) $this->companyId, (string) $invoice->id, $transactionId]);
            $process->setEnv(['APP_ENV' => 'testing']);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        $paymentIds = [];
        $errors = [];

        foreach ($processes as $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $errors[] = $process->getErrorOutput();

                continue;
            }

            $decoded = json_decode(trim($process->getOutput()), true);

            if (isset($decoded['paymentId'])) {
                $paymentIds[] = (int) $decoded['paymentId'];
            }
        }

        $this->assertSame([], $errors, 'Every child process must complete without error - errors: ' . implode(' | ', $errors));
        $this->assertCount($processCount, $paymentIds);
        $this->assertCount(1, array_unique($paymentIds), 'Every concurrent callback delivery must resolve to the SAME payment id - got: ' . json_encode($paymentIds));

        $this->assertSame(
            1,
            Payment::withoutGlobalScopes()->where('invoice_id', $invoice->id)->where('transaction_id', $transactionId)->count()
        );
    }
}
