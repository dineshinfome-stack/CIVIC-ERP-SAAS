<?php

namespace Tests\Feature;

use App\Models\ClientDetails;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A Task 4 item 2: real multi-process proof that
 * OrderController::completeOrderAtomically() cannot create two invoices or
 * two automatic payments for the same order under genuine simultaneous
 * completion requests (e.g. a double-click, or two browser tabs). Two real
 * OS processes, each with their own DB connection, race to complete the
 * SAME order at (as close to) the same instant - correct locking means
 * exactly one invoice and exactly one payment exist afterward, regardless of
 * which process "won."
 *
 * NOT wrapped in DatabaseTransactions: each child process commits
 * independently on its own connection. Cleans up its own rows in
 * tearDown().
 */
class OrderCompletionConcurrencyTest extends TestCase
{
    private const CHILD_COUNT = 6;

    private ?int $companyId = null;
    private ?int $orderId = null;

    protected function tearDown(): void
    {
        if ($this->orderId !== null) {
            Payment::where('order_id', $this->orderId)->delete();
            Invoice::withoutGlobalScopes()->where('order_id', $this->orderId)->delete();
            Order::where('id', $this->orderId)->delete();
        }

        parent::tearDown();
    }

    public function test_concurrent_completion_requests_for_the_same_order_never_create_more_than_one_invoice_or_payment(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        if (!ClientDetails::where('user_id', $admin->id)->exists()) {
            ClientDetails::create(['user_id' => $admin->id]);
        }

        $order = Order::create([
            'company_id' => $this->companyId,
            'client_id' => $admin->id,
            'currency_id' => Currency::first()->id,
            'order_date' => now()->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'pending',
        ]);
        $this->orderId = $order->id;

        $scriptPath = base_path('tests/Support/complete_order_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processes = [];

        for ($i = 0; $i < self::CHILD_COUNT; $i++) {
            $process = new Process([$phpBinary, $scriptPath, (string) $admin->id, (string) $this->companyId, (string) $order->id]);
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
            $invoiceIds[] = $decoded['invoice_id'];
        }

        $this->assertSame([], $errors, 'Every concurrent completion attempt must succeed (by creating or safely reusing the invoice), never crash - errors: ' . implode(' | ', $errors));
        $this->assertCount(self::CHILD_COUNT, $invoiceIds);
        $this->assertCount(
            1,
            array_unique($invoiceIds),
            'All ' . self::CHILD_COUNT . ' concurrent completion attempts must agree on the SAME single invoice id - got: ' . json_encode($invoiceIds)
        );

        // Verify the database, not just the process reports.
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('order_id', $order->id)->count(), 'Exactly one invoice may exist for this order after concurrent completion attempts.');
        $this->assertSame(1, Payment::where('idempotency_key', 'order-completion:' . $order->id)->count(), 'Exactly one automatic payment may exist for this order after concurrent completion attempts.');

        $order->refresh();
        $this->assertSame('completed', $order->status);
    }
}
