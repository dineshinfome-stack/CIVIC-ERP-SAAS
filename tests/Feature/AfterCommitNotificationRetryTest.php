<?php

namespace Tests\Feature;

use App\Events\NewCreditNoteEvent;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\CreditNotes;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Phase A Task 4 item 5: real, genuinely top-level proof that a transaction
 * retry cannot duplicate a DB::afterCommit()-deferred notification.
 *
 * Deliberately does NOT use DatabaseTransactions (same reasoning as
 * tests/Feature/DocumentNumberServiceRetryContractTest.php and
 * tests/Feature/PurchaseOrderFileProcessingRetryTest.php): that trait nests
 * this test's own DB::transaction() call, which - per Task 0's own finding -
 * changes how a deadlock is handled entirely (thrown straight out, not
 * retried locally). This needs to be top-level to exercise Laravel's native
 * $attempts retry the way a real, non-nested controller transaction does.
 */
class AfterCommitNotificationRetryTest extends TestCase
{
    private ?int $creditNoteId = null;
    private ?int $invoiceId = null;

    protected function tearDown(): void
    {
        $this->setRunningInConsole(true);

        if ($this->creditNoteId !== null) {
            CreditNotes::withoutGlobalScopes()->where('id', $this->creditNoteId)->forceDelete();
        }

        if ($this->invoiceId !== null) {
            Invoice::withoutGlobalScopes()->where('id', $this->invoiceId)->delete();
        }

        parent::tearDown();
    }

    private function setRunningInConsole(bool $value): void
    {
        $property = new \ReflectionProperty(app(), 'isRunningInConsole');
        $property->setAccessible(true);
        $property->setValue(app(), $value);
    }

    public function test_a_transaction_retry_never_duplicates_the_credit_note_notification(): void
    {
        // CreditNoteObserver::created() gates its entire body behind
        // isRunningInConsoleOrSeeding(), unconditionally true for the whole
        // PHPUnit process - see AfterCommitNotificationTest's class docblock
        // for the full explanation.
        $this->setRunningInConsole(false);

        Event::fake([NewCreditNoteEvent::class]);

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($companyId)]);

        if (!ClientDetails::where('user_id', $admin->id)->exists()) {
            ClientDetails::create(['user_id' => $admin->id]);
        }

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $invoice = Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $companyId,
            'client_id' => $admin->id,
            'invoice_number' => 'AC-RETRY-TEST-' . uniqid(),
            'original_invoice_number' => (string) random_int(100000, 999999),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 10,
            'total' => 10,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));
        $this->invoiceId = $invoice->id;

        $attempts = 0;

        $creditNote = DB::transaction(function () use ($companyId, $admin, $invoice, &$attempts) {
            $attempts++;

            if ($attempts === 1) {
                throw new \Illuminate\Database\QueryException(
                    'mysql',
                    'insert into `credit_notes` (...) values (...)',
                    [],
                    new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001)
                );
            }

            return CreditNotes::create([
                'company_id' => $companyId,
                'client_id' => $admin->id,
                'invoice_id' => $invoice->id,
                'cn_number' => 'CN-RETRY-TEST-' . uniqid(),
                'issue_date' => now()->format('d-m-Y'),
                'due_date' => now()->format('d-m-Y'),
                'sub_total' => 5,
                'total' => 5,
            ]);
        }, 2);

        $this->creditNoteId = $creditNote->id;

        $this->assertSame(2, $attempts, 'Sanity check: the transaction really was retried once before succeeding.');
        Event::assertDispatchedTimes(NewCreditNoteEvent::class, 1);
    }
}
