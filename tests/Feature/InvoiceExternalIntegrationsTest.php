<?php

namespace Tests\Feature;

use App\Jobs\SyncInvoiceCalendarJob;
use App\Jobs\SyncInvoiceQuickBooksJob;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\ExternalOperation;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\User;
use App\Events\NewInvoiceEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Phase A Task 4 item 8 (docs/erp/phase-a/posting-audit.md), durability
 * revised per the Task 4 remediation review point 3: proves InvoiceObserver's
 * Google Calendar / QuickBooks sync (created()/updated()) now dispatches a
 * durable queued job (a real `jobs` table row, surviving a process crash
 * after commit) rather than a plain in-memory DB::afterCommit() closure - a
 * rollback prevents any dispatch at all, a successful commit durably queues
 * the sync without ever blocking or corrupting the invoice, a transaction
 * retry queues exactly one job (not one per attempt), and re-running an
 * already-succeeded job is a safe no-op (idempotent).
 *
 * QuickBooks is disabled by default for the seeded test company
 * (quick_books_settings.status=0), so InvoiceObserver::dispatchExternalSyncJobs()
 * never dispatches SyncInvoiceQuickBooksJob at all in these tests - matching
 * pre-existing behavior, and confirmed directly below. Google Calendar sync
 * DOES dispatch (the eligibility check is just "does this invoice have a
 * due_date", independent of whether calendar is configured -
 * googleCalendarEvent()'s OWN internal guard, checked only once the job
 * runs, is what makes the actual network call conditional on
 * company.google_calendar_status='active', which is 'inactive' here) - so
 * SyncInvoiceCalendarJob's real execution IS exercised end-to-end,
 * network-free, without needing a test double for the Google SDK.
 * SyncInvoiceQuickBooksJob's own idempotency short-circuit is proven
 * directly (a job whose operation is already 'succeeded' must return
 * immediately without attempting any real call), without dispatching it
 * through the disabled-integration path.
 *
 * Deliberately overrides Application::runningInConsole() to false (see
 * AfterCommitNotificationTest's docblock for the full rationale) - both
 * created()'s and updated()'s sync-registration blocks are gated behind
 * isRunningInConsoleOrSeeding(), unconditionally true under PHPUnit.
 */
class InvoiceExternalIntegrationsTest extends TestCase
{
    private int $companyId;
    private User $admin;
    private array $invoiceIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $this->admin->company_id;
        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyId)]);

        if (!ClientDetails::where('user_id', $this->admin->id)->exists()) {
            ClientDetails::create(['user_id' => $this->admin->id]);
        }

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $this->assertSame(
            0,
            (int) DB::table('quick_books_settings')->where('company_id', $this->companyId)->value('status'),
            'This test assumes QuickBooks is disabled for the seeded company - re-check the fixture if this fails.'
        );
        $this->assertSame(
            'inactive',
            DB::table('companies')->where('id', $this->companyId)->value('google_calendar_status'),
            'This test assumes Google Calendar is inactive for the seeded company - re-check the fixture if this fails.'
        );

        $this->setRunningInConsole(false);

        // Not wrapped in DatabaseTransactions (see class docblock), so the
        // jobs table is real and shared across tests in this process -
        // start each test from a clean slate.
        DB::table('jobs')->delete();
    }

    protected function tearDown(): void
    {
        $this->setRunningInConsole(true);

        if (!empty($this->invoiceIds)) {
            ExternalOperation::withoutGlobalScopes()->where('subject_type', 'invoice')->whereIn('subject_id', $this->invoiceIds)->delete();
            Invoice::withoutGlobalScopes()->whereIn('id', $this->invoiceIds)->forceDelete();
        }

        parent::tearDown();
    }

    private function setRunningInConsole(bool $value): void
    {
        $property = new \ReflectionProperty(app(), 'isRunningInConsole');
        $property->setAccessible(true);
        $property->setValue(app(), $value);
    }

    private function fakeSendRequest(): void
    {
        $request = new Request(['type' => 'send']);
        app()->instance('request', $request);

        // Pre-existing, unrelated constraint surfaced by the
        // setRunningInConsole(false) override this test needs: with
        // isRunningInConsole() false, AccountBaseController's own
        // constructor (app/Http/Controllers/AccountBaseController.php:35)
        // also runs for real and calls request()->route()->getName() -
        // there is no matched route for this test's plain fake Request, so
        // that throws. It's reached via type=send's "notify client" branch
        // (NewInvoiceEvent -> NewInvoiceListener -> a mail notification that
        // ends up constructing InvoiceController). Faking NewInvoiceEvent
        // avoids it without touching the unrelated bug - the sync code this
        // test actually exercises is a plain method call, not an event, so
        // it is unaffected.
        Event::fake([NewInvoiceEvent::class]);
    }

    private function makeInvoice(string $numberPrefix): Invoice
    {
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $invoice = Invoice::create([
            'company_id' => $this->companyId,
            'client_id' => $this->admin->id,
            'invoice_number' => $numberPrefix . '-' . uniqid(),
            'original_invoice_number' => (string) random_int(100000, 999999),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 10,
            'total' => 10,
            'status' => 'unpaid',
            'currency_id' => $currencyId,
            'hash' => md5(microtime() . uniqid()),
        ]);
        $this->invoiceIds[] = $invoice->id;

        return $invoice;
    }

    public function test_external_sync_is_never_attempted_when_the_invoice_transaction_rolls_back(): void
    {
        $this->fakeSendRequest();
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;
        $invoiceNumber = 'EXT-ROLLBACK-TEST-' . uniqid();

        try {
            DB::transaction(function () use ($currencyId, $invoiceNumber) {
                Invoice::create([
                    'company_id' => $this->companyId,
                    'client_id' => $this->admin->id,
                    'invoice_number' => $invoiceNumber,
                    'original_invoice_number' => (string) random_int(100000, 999999),
                    'issue_date' => now()->toDateString(),
                    'due_date' => now()->addDays(7)->toDateString(),
                    'sub_total' => 10,
                    'total' => 10,
                    'status' => 'unpaid',
                    'currency_id' => $currencyId,
                    'hash' => md5(microtime() . uniqid()),
                ]);

                throw new \RuntimeException('deliberate rollback');
            });
        } catch (\RuntimeException $e) {
            // expected
        }

        $this->assertSame(
            0,
            Invoice::withoutGlobalScopes()->where('invoice_number', $invoiceNumber)->count(),
            'A rolled-back invoice must not exist - and therefore nothing was left for any deferred sync to act on.'
        );
        $this->assertSame(0, DB::table('jobs')->count(), 'No sync job may be durably queued for a rolled-back invoice.');
    }

    public function test_creation_with_a_due_date_durably_queues_the_calendar_sync_and_commits_cleanly(): void
    {
        $this->fakeSendRequest();

        $invoice = $this->makeInvoice('EXT-TEST');

        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('id', $invoice->id)->count());

        // Durably queued (a real `jobs` row) before anything has run -
        // proves a crash right here would not lose the sync.
        $this->assertSame(1, DB::table('jobs')->count());
        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('operation', ExternalOperation::OPERATION_INVOICE_CALENDAR_SYNC)
            ->where('subject_type', 'invoice')->where('subject_id', $invoice->id)->first();
        $this->assertNotNull($operation);
        $this->assertSame(ExternalOperation::STATUS_PENDING, $operation->status);

        // QuickBooks is disabled for this company - no job/operation at all.
        $this->assertSame(
            0,
            ExternalOperation::withoutGlobalScopes()->where('operation', ExternalOperation::OPERATION_INVOICE_QUICKBOOKS_SYNC)->where('subject_id', $invoice->id)->count()
        );

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        $invoice->refresh();
        $this->assertNull($invoice->event_id, 'Google Calendar is inactive for this company - the job must leave event_id untouched (null), not crash or hang.');
        $this->assertNull($invoice->quickbooks_invoice_id, 'QuickBooks is disabled for this company - it must never be called.');

        $operation->refresh();
        $this->assertSame(ExternalOperation::STATUS_SUCCEEDED, $operation->status, 'The job ran without error (googleCalendarEvent()\'s own "not configured" guard is a normal, successful no-op).');
    }

    public function test_a_transaction_retry_queues_the_calendar_sync_exactly_once(): void
    {
        $this->fakeSendRequest();
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $attempts = 0;

        $invoice = DB::transaction(function () use ($currencyId, &$attempts) {
            $attempts++;

            if ($attempts === 1) {
                throw new \Illuminate\Database\QueryException(
                    'mysql',
                    'insert into `invoices` (...) values (...)',
                    [],
                    new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001)
                );
            }

            return Invoice::create([
                'company_id' => $this->companyId,
                'client_id' => $this->admin->id,
                'invoice_number' => 'EXT-RETRY-TEST-' . uniqid(),
                'original_invoice_number' => (string) random_int(100000, 999999),
                'issue_date' => now()->toDateString(),
                'due_date' => now()->addDays(7)->toDateString(),
                'sub_total' => 10,
                'total' => 10,
                'status' => 'unpaid',
                'currency_id' => $currencyId,
                'hash' => md5(microtime() . uniqid()),
            ]);
        }, 2);
        $this->invoiceIds[] = $invoice->id;

        $this->assertSame(2, $attempts, 'Sanity check: the transaction really was retried once before succeeding.');
        $this->assertSame(
            1,
            Invoice::withoutGlobalScopes()->where('invoice_number', 'like', 'EXT-RETRY-TEST-%')->count(),
            'Exactly one invoice must exist despite the retry.'
        );
        $this->assertSame(1, DB::table('jobs')->count(), 'Only the successful attempt may have durably queued the sync job - the first (rolled-back) attempt\'s dispatch must have been discarded.');

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        $invoice->refresh();
        $this->assertNull($invoice->event_id);
        $this->assertNull($invoice->quickbooks_invoice_id);
    }

    public function test_running_the_calendar_job_twice_is_a_safe_no_op(): void
    {
        $this->fakeSendRequest();
        $invoice = $this->makeInvoice('EXT-CAL-IDEMPOTENT');

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('operation', ExternalOperation::OPERATION_INVOICE_CALENDAR_SYNC)
            ->where('subject_type', 'invoice')->where('subject_id', $invoice->id)->firstOrFail();

        (new SyncInvoiceCalendarJob($operation->id, $invoice->id))->handle();
        (new SyncInvoiceCalendarJob($operation->id, $invoice->id))->handle();

        $operation->refresh();
        $this->assertSame(ExternalOperation::STATUS_SUCCEEDED, $operation->status);
        $this->assertSame(1, $operation->attempts, 'The second handle() call must short-circuit on the already-succeeded status before incrementing attempts.');
    }

    public function test_a_quickbooks_job_whose_operation_already_succeeded_is_a_safe_no_op(): void
    {
        // QuickBooks is disabled for the seeded company, so
        // InvoiceObserver never dispatches SyncInvoiceQuickBooksJob in this
        // test environment - this proves the job's OWN idempotency
        // short-circuit directly (an operation already marked 'succeeded'
        // must never re-attempt the real QuickBooks call, which would
        // otherwise need real credentials this test environment doesn't
        // have), independent of whatever dispatched it.
        $invoice = $this->makeInvoice('EXT-QB-IDEMPOTENT');

        $operation = ExternalOperation::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'operation' => ExternalOperation::OPERATION_INVOICE_QUICKBOOKS_SYNC,
            'subject_type' => 'invoice',
            'subject_id' => $invoice->id,
            'status' => ExternalOperation::STATUS_SUCCEEDED,
            'external_id' => 'qb-already-synced-id',
        ]);

        (new SyncInvoiceQuickBooksJob($operation->id, $invoice->id))->handle();

        $operation->refresh();
        $this->assertSame(ExternalOperation::STATUS_SUCCEEDED, $operation->status);
        $this->assertSame(0, $operation->attempts, 'A no-op short-circuit must not even increment attempts.');
        $this->assertSame('qb-already-synced-id', $operation->external_id, 'The existing external id must be left untouched, never overwritten by a skipped run.');

        $invoice->refresh();
        $this->assertNull($invoice->quickbooks_invoice_id, 'The short-circuit must never reach the real QuickBooks call or write back an id.');
    }
}
