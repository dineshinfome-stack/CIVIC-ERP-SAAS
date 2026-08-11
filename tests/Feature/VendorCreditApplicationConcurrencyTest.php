<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Purchase\Entities\PurchaseBill;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchasePaymentBill;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Entities\PurchaseVendorCredit;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A Task 4 item 1: real multi-process proof that
 * VendorCreditController::applyBillCredit() cannot double-spend the same
 * vendor credit under genuine concurrency - the specific guarantee the
 * credit-note row lock exists to provide. Two real OS processes, each with
 * their own DB connection, both try to apply more credit to the same bill
 * than the credit note can support combined (60 + 70 = 130, against a
 * credit note that only has 100 total) - correct locking means exactly one
 * succeeds and the other is cleanly rejected, never both succeeding (which
 * would silently overdraw the credit) and never neither succeeding.
 *
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
 * apply_vendor_credit_process.php does not pass an idempotency_token, so
 * each child process gets its own fresh, distinct token via
 * IdempotencyService::resolveToken()'s fallback - two genuinely concurrent
 * applications are never merged by IdempotencyService regardless of
 * content (a token-based identity has no such collapsing behavior at all,
 * unlike this test's original content-derived-key design). The two amounts
 * (60 and 70) stay deliberately different anyway, to keep this test's
 * actual subject - the row-locked over-application check - unambiguous
 * (two DIFFERENT real applications racing to overdraw the same credit,
 * not a question of whether they're "the same request").
 *
 * NOT wrapped in DatabaseTransactions: each child process opens its own
 * connection and commits independently, so a transaction in the parent test
 * process would not see their effects. Cleans up its own rows in tearDown().
 */
class VendorCreditApplicationConcurrencyTest extends TestCase
{
    private ?int $companyId = null;
    private ?int $vendorId = null;
    private ?int $creditId = null;
    private ?int $billId = null;
    private ?int $orderId = null;

    protected function tearDown(): void
    {
        if ($this->creditId !== null) {
            PurchasePaymentBill::where('purchase_vendor_credits_id', $this->creditId)->delete();
            PurchaseVendorCredit::where('id', $this->creditId)->delete();
        }

        if ($this->billId !== null) {
            PurchaseBill::where('id', $this->billId)->delete();
        }

        if ($this->orderId !== null) {
            PurchaseOrder::where('id', $this->orderId)->delete();
        }

        if ($this->vendorId !== null) {
            PurchaseVendor::where('id', $this->vendorId)->delete();
        }

        parent::tearDown();
    }

    public function test_two_concurrent_applications_against_the_same_credit_cannot_both_succeed_when_they_would_overdraw_it(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        $company = Company::findOrFail($this->companyId);

        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $vendor = PurchaseVendor::create([
            'company_id' => $this->companyId,
            'primary_name' => 'Task 4 Concurrency Vendor ' . uniqid(),
            'currency_id' => $currencyId,
        ]);
        $this->vendorId = $vendor->id;

        $order = PurchaseOrder::create(['company_id' => $this->companyId, 'vendor_id' => $vendor->id]);
        $this->orderId = $order->id;

        $bill = PurchaseBill::create([
            'company_id' => $this->companyId,
            'purchase_bill_number' => random_int(100000, 999999),
            'purchase_vendor_id' => $vendor->id,
            'purchase_order_id' => $order->id,
            'total' => 200,
            'status' => 'open',
            'due_amount' => 200,
        ]);
        $this->billId = $bill->id;

        $credit = PurchaseVendorCredit::create([
            'company_id' => $this->companyId,
            'vendor_id' => $vendor->id,
            'currency_id' => $currencyId,
            'sub_total' => 100,
            'total' => 100,
            'status' => 'open',
        ]);
        $this->creditId = $credit->id;

        $scriptPath = base_path('tests/Support/apply_vendor_credit_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processes = [];

        foreach (['60', '70'] as $amount) {
            $process = new Process([$phpBinary, $scriptPath, (string) $admin->id, (string) $this->companyId, (string) $credit->id, (string) $bill->id, $amount]);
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

        $this->assertSame([], $errors, 'Every child process must run to completion (success or a clean rejection, never a crash) - errors: ' . implode(' | ', $errors));
        $this->assertCount(2, $statuses);
        $this->assertSame(
            1,
            count(array_filter($statuses, fn ($s) => $s === 'success')),
            'Exactly one of the two concurrent 60/70-against-100 applications must succeed - got statuses: ' . json_encode($statuses)
        );
        $this->assertSame(
            1,
            count(array_filter($statuses, fn ($s) => $s === 'fail')),
            'Exactly one of the two concurrent applications must be cleanly rejected, not silently allowed to overdraw the credit - got statuses: ' . json_encode($statuses)
        );

        // Verify the DATABASE state agrees with the process-level result -
        // this is the actual proof against a silent double-spend, not just
        // that one process self-reported failure. Which one (60 or 70) won
        // the race is inherently non-deterministic, so check consistency
        // between the paid amount and the remaining balance rather than a
        // fixed expected winner.
        $paidRows = PurchasePaymentBill::where('purchase_vendor_credits_id', $credit->id)->get();
        $this->assertCount(1, $paidRows, 'Exactly one payment-bill row may exist - two would mean the credit was overdrawn.');
        $winningAmount = (float) $paidRows->first()->total_paid;
        $this->assertContains($winningAmount, [60.0, 70.0]);

        $credit->refresh();
        $this->assertSame(100.0 - $winningAmount, $credit->creditAmountRemaining(), 'The remaining balance must reflect exactly the one application that actually won.');
    }
}
