<?php

namespace Tests\Feature;

use App\Http\Controllers\PaymentController;
use App\Http\Requests\Payments\StorePayment;
use App\Jobs\UploadPaymentReceiptJob;
use App\Models\ClientDetails;
use App\Models\Company;
use App\Models\Currency;
use App\Models\ExternalOperation;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase A Task 5 remediation, item 5 (docs/erp/phase-a/idempotency-design.md
 * "Payment receipt uploads"): proves PaymentController::store()'s receipt
 * attachment no longer performs the actual file/S3 write inside the
 * retryable, idempotency-wrapped transaction, never creates a Payment
 * pointing at a bill that wasn't actually uploaded, the upload is a
 * genuinely durable queued job (a durable `jobs` row exists immediately
 * after commit), a failed upload never invalidates the already-committed
 * payment, and an exact-retry resolution never re-uploads or leaks its own
 * (unused) staged file.
 *
 * NOT wrapped in DatabaseTransactions: Job::dispatch()->afterCommit() would
 * never actually push to the queue inside DatabaseTransactions' own
 * always-rolled-back outer transaction (the same finding already
 * established for PurchaseOrderFileProcessingTest). Cleans up its own rows
 * manually in tearDown().
 */
class PaymentReceiptUploadTest extends TestCase
{
    private int $companyId;
    private User $admin;
    private array $paymentIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $this->admin->company_id;
        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyId)]);

        Storage::fake(config('filesystems.default'));

        // Not wrapped in DatabaseTransactions (see class docblock), so the
        // jobs table is real and shared across tests in this process -
        // start each test from a clean slate.
        DB::table('jobs')->delete();
    }

    protected function tearDown(): void
    {
        if (!empty($this->paymentIds)) {
            $operations = ExternalOperation::withoutGlobalScopes()->where('subject_type', 'payment')->whereIn('subject_id', $this->paymentIds)->get();

            foreach ($operations as $operation) {
                $stagedPath = $operation->payload['staged_path'] ?? null;

                if ($stagedPath && file_exists($stagedPath)) {
                    @unlink($stagedPath);
                }
            }

            $operations->each->delete();
            Payment::withoutGlobalScopes()->whereIn('id', $this->paymentIds)->delete();
        }

        parent::tearDown();
    }

    private function makeInvoice(float $total = 200): Invoice
    {
        $clientDetails = ClientDetails::where('company_id', $this->companyId)->first();
        $currency = Currency::where('company_id', $this->companyId)->firstOrFail();

        return Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $this->companyId,
            'client_id' => $clientDetails?->user_id ?? $this->admin->id,
            'currency_id' => $currency->id,
            'invoice_number' => 'TASK5-RECEIPT-TEST-' . uniqid(),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => $total,
            'total' => $total,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));
    }

    private function controller(): PaymentController
    {
        $controller = new PaymentController();
        $controller->company = Company::findOrFail($this->companyId);

        return $controller;
    }

    private function request(int $invoiceId, ?UploadedFile $file, ?string $idempotencyToken = null): StorePayment
    {
        $request = StorePayment::create('/payments', 'POST', [
            'invoice_id' => $invoiceId,
            'amount' => 50,
            'paid_on' => now()->format('d-m-Y'),
            'gateway' => 'Manual',
            'exchange_rate' => 1,
            'redirect_url' => '',
            'idempotency_token' => $idempotencyToken ?? (string) Str::uuid(),
        ]);

        if ($file) {
            $request->files->set('bill', $file);
        }

        return $request;
    }

    private function runQueueOnce(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--stop-when-empty' => true,
        ]);
    }

    private function stagingDirFileCount(): int
    {
        $stagingDir = storage_path('app/payment-receipt-staging');

        return is_dir($stagingDir) ? count(array_diff(scandir($stagingDir), ['.', '..'])) : 0;
    }

    public function test_the_upload_is_durably_queued_immediately_after_commit_before_anything_runs(): void
    {
        $invoice = $this->makeInvoice();
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $result = $this->controller()->store($this->request($invoice->id, $file));
        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $this->paymentIds[] = $payment->id;

        $this->assertSame('success', $result['status']);

        // The commit already happened (store() returned) - proving the job
        // row exists NOW, before the queue worker has run at all, is what
        // proves a process crash right here would not lose the operation.
        $this->assertSame(1, DB::table('jobs')->count(), 'The upload job must be durably persisted in the jobs table immediately after commit.');

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('operation', ExternalOperation::OPERATION_PAYMENT_RECEIPT_UPLOAD)
            ->where('subject_type', 'payment')
            ->where('subject_id', $payment->id)
            ->first();

        $this->assertNotNull($operation);
        $this->assertSame(ExternalOperation::STATUS_PENDING, $operation->status);
        $this->assertNull($payment->bill, 'The payment must not reference a bill filename before the queued job actually runs.');
    }

    public function test_a_successful_upload_attaches_the_receipt_once_the_queue_worker_processes_it(): void
    {
        $invoice = $this->makeInvoice();
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $this->controller()->store($this->request($invoice->id, $file));
        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $this->paymentIds[] = $payment->id;

        $this->runQueueOnce();

        $payment->refresh();
        $this->assertNotNull($payment->bill, 'A successful upload must set the payment bill filename.');
        Storage::disk(config('filesystems.default'))->assertExists(Payment::FILE_PATH . '/' . $payment->bill);

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('subject_type', 'payment')->where('subject_id', $payment->id)->first();
        $this->assertSame(ExternalOperation::STATUS_SUCCEEDED, $operation->status);
        $this->assertSame($payment->bill, $operation->external_id);

        // The staged local file is cleaned up once the real upload succeeds.
        $stagedPath = $operation->payload['staged_path'];
        $this->assertFileDoesNotExist($stagedPath);
    }

    public function test_running_the_job_twice_does_not_duplicate_the_upload(): void
    {
        $invoice = $this->makeInvoice();
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $this->controller()->store($this->request($invoice->id, $file));
        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $this->paymentIds[] = $payment->id;

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('subject_type', 'payment')->where('subject_id', $payment->id)->firstOrFail();

        // Simulates a queue retry (or an operator manually re-dispatching)
        // after the first run already succeeded - must be a clean no-op,
        // never a second upload.
        (new UploadPaymentReceiptJob($operation->id))->handle();
        (new UploadPaymentReceiptJob($operation->id))->handle();

        $payment->refresh();
        $files = Storage::disk(config('filesystems.default'))->allFiles(Payment::FILE_PATH);
        $this->assertCount(1, $files, 'Exactly one uploaded file may exist despite the job running twice.');
    }

    public function test_a_failed_upload_does_not_invalidate_the_already_committed_payment(): void
    {
        $invoice = $this->makeInvoice();
        // A forbidden extension trips Files::validateUploadedFile() inside
        // the job, long after the payment is already committed - proving a
        // failure there cannot undo it.
        $file = UploadedFile::fake()->create('malicious.php', 10);

        $result = $this->controller()->store($this->request($invoice->id, $file));
        $this->assertSame('success', $result['status'], 'The financial payment must succeed regardless of attachment validity.');

        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $this->paymentIds[] = $payment->id;

        $this->assertSame(1, Payment::withoutGlobalScopes()->where('id', $payment->id)->where('status', 'complete')->count(), 'The payment must remain a valid, complete financial record despite the attachment failure.');

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('subject_type', 'payment')->where('subject_id', $payment->id)->firstOrFail();

        // Directly exhaust the job's own $tries (3) by calling handle()
        // repeatedly and invoking failed() once it would truly be
        // exhausted - queue:work's real retry timing is not deterministic
        // enough for a fast unit test, but the job's own logic (what
        // actually determines pending/failed state) is exercised for real.
        $lastException = null;

        for ($i = 0; $i < 3; $i++) {
            try {
                (new UploadPaymentReceiptJob($operation->id))->handle();
            } catch (\Throwable $e) {
                $lastException = $e;
            }
        }
        (new UploadPaymentReceiptJob($operation->id))->failed($lastException);

        $payment->refresh();
        $this->assertNull($payment->bill, 'No bill filename may be set for a failed upload - never claim success before the upload succeeds.');
        $this->assertSame('complete', $payment->status, 'The payment status/financial validity must be unaffected by the attachment failure.');

        $operation->refresh();
        $this->assertSame(ExternalOperation::STATUS_FAILED, $operation->status);
        $this->assertNotNull($operation->last_error, 'The failure reason must be recorded, not just logged.');
    }

    public function test_an_exact_retry_does_not_leak_or_reupload_its_own_staged_file(): void
    {
        $invoice = $this->makeInvoice();
        $token = (string) Str::uuid();

        $first = $this->controller()->store($this->request($invoice->id, UploadedFile::fake()->image('receipt.jpg', 100, 100), $token));
        $this->assertSame('success', $first['status']);

        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $this->paymentIds[] = $payment->id;
        $this->assertSame(1, DB::table('jobs')->count());

        // Same token, a NEW file attached (a real browser retry would
        // resubmit the same <input type="file">, but this proves the
        // resubmission's own staged file is discarded rather than leaked
        // or uploaded a second time, regardless).
        $second = $this->controller()->store($this->request($invoice->id, UploadedFile::fake()->image('receipt-retry.jpg', 100, 100), $token));
        $this->assertSame('success', $second['status']);

        $this->assertSame(1, Payment::where('invoice_id', $invoice->id)->count(), 'A same-token retry must not create a second payment.');
        $this->assertSame(1, DB::table('jobs')->count(), 'A same-token retry must not dispatch a second upload job.');

        // Exactly one staged file may remain: the FIRST (genuine, still-
        // pending-upload) request's own file - the retry's own duplicate
        // staged file must have been cleaned up immediately, not left
        // alongside it.
        $stagingDir = storage_path('app/payment-receipt-staging');
        $remainingFiles = is_dir($stagingDir) ? array_diff(scandir($stagingDir), ['.', '..']) : [];
        $this->assertCount(1, $remainingFiles, "The retry's own orphaned staged file must be cleaned up immediately, leaving only the original pending upload's file.");
    }

    /**
     * "Validation after staging fails": resolveToken() rejects the request
     * (no idempotency_token supplied) AFTER the receipt has already been
     * staged to disk - the staged file must not be left behind just
     * because the failure happened past the staging step.
     */
    public function test_a_missing_token_after_staging_cleans_up_the_staged_file(): void
    {
        $invoice = $this->makeInvoice();
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $request = StorePayment::create('/payments', 'POST', [
            'invoice_id' => $invoice->id,
            'amount' => 50,
            'paid_on' => now()->format('d-m-Y'),
            'gateway' => 'Manual',
            'exchange_rate' => 1,
            'redirect_url' => '',
            // Deliberately no idempotency_token.
        ]);
        $request->files->set('bill', $file);

        $before = $this->stagingDirFileCount();
        $result = $this->controller()->store($request);
        $after = $this->stagingDirFileCount();

        $this->assertSame('fail', $result['status']);
        $this->assertSame(0, Payment::where('invoice_id', $invoice->id)->count(), 'No financial record may be created when the token is missing.');
        $this->assertSame($before, $after, 'The staged file must be cleaned up when validation fails after staging.');
    }

    /**
     * "Payment creation throws": an invalid bank_account_id violates the
     * payments.bank_account_id foreign key inside the idempotency-wrapped
     * transaction (currency_id is deliberately not used for this - the
     * callback overwrites it from the invoice's own currency whenever an
     * invoice is attached, so an invalid submitted value there would be
     * silently replaced, not left to fail) - the whole transaction (and
     * the staged file's would-be owner) never commits, so the staged file
     * must be cleaned up, not left behind pointing at nothing.
     */
    public function test_payment_creation_throwing_cleans_up_the_staged_file(): void
    {
        $invoice = $this->makeInvoice();
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $request = $this->request($invoice->id, $file);
        $request->merge(['bank_account_id' => 999999]);

        $before = $this->stagingDirFileCount();

        try {
            $this->controller()->store($request);
            $this->fail('Expected a database exception from the invalid bank_account_id.');
        } catch (\Throwable $e) {
            // expected - propagates past IdempotencyService::handle() since
            // it is not the idempotency_keys duplicate-key case.
        }

        $after = $this->stagingDirFileCount();

        $this->assertSame(0, Payment::where('invoice_id', $invoice->id)->count(), 'No payment may exist when its own save() throws.');
        $this->assertSame($before, $after, 'The staged file must be cleaned up when payment creation itself throws.');
    }

    /**
     * "External-operation creation throws": pre-seed an ExternalOperation
     * row that collides with the row the real callback is about to create
     * (same company/operation/subject_type/subject_id) by predicting the
     * next auto-increment payments.id - forces a genuine unique-constraint
     * violation on ExternalOperation::create() itself, well after the
     * Payment row would otherwise have saved successfully within the same
     * transaction. The whole transaction (payment included) must roll
     * back, and the staged file must not be left behind.
     */
    public function test_external_operation_creation_throwing_rolls_back_the_payment_and_cleans_up_the_staged_file(): void
    {
        $invoice = $this->makeInvoice();
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $nextPaymentId = (int) DB::selectOne(
            "SELECT AUTO_INCREMENT AS next_id FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments'"
        )->next_id;

        $blockingOperation = ExternalOperation::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'operation' => ExternalOperation::OPERATION_PAYMENT_RECEIPT_UPLOAD,
            'subject_type' => 'payment',
            'subject_id' => $nextPaymentId,
            'status' => ExternalOperation::STATUS_PENDING,
            'payload' => ['staged_path' => 'not-a-real-file'],
        ]);

        $before = $this->stagingDirFileCount();

        try {
            $this->controller()->store($this->request($invoice->id, $file));
            $this->fail('Expected a duplicate-key exception from the colliding ExternalOperation row.');
        } catch (\Throwable $e) {
            // expected
        }

        $after = $this->stagingDirFileCount();

        $this->assertSame(0, Payment::withoutGlobalScopes()->where('id', $nextPaymentId)->count(), 'The whole transaction (payment included) must roll back when ExternalOperation::create() throws.');
        $this->assertSame($before, $after, "The failed request's own staged file must be cleaned up - it never became owned by a committed ExternalOperation row.");

        $blockingOperation->delete();
    }

    /**
     * "Dispatch cannot be scheduled": break the database queue connection
     * so Job::dispatch()->onConnection('database') fails INSIDE the
     * DB::afterCommit() closure - by that point the payment and the
     * ExternalOperation row have already committed, so the staged file IS
     * legitimately owned by that row and must be preserved, not deleted,
     * even though the dispatch itself failed.
     */
    public function test_a_dispatch_failure_after_commit_still_preserves_the_committed_operations_staged_file(): void
    {
        $invoice = $this->makeInvoice();
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $originalTable = config('queue.connections.database.table');
        config(['queue.connections.database.table' => 'nonexistent_jobs_table_for_test']);

        try {
            try {
                $this->controller()->store($this->request($invoice->id, $file));
            } catch (\Throwable $e) {
                // A broken queue connection may surface as an exception
                // here - either way, the assertions below are what matter.
            }
        } finally {
            config(['queue.connections.database.table' => $originalTable]);
        }

        $payment = Payment::where('invoice_id', $invoice->id)->first();
        $this->assertNotNull($payment, 'The payment itself must still be committed even though job dispatch failed.');
        $this->paymentIds[] = $payment->id;

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('subject_type', 'payment')->where('subject_id', $payment->id)->first();
        $this->assertNotNull($operation, 'The ExternalOperation row must still be committed - only the dispatch itself failed, not the transaction.');

        $stagedPath = $operation->payload['staged_path'];
        $this->assertFileExists($stagedPath, 'A staged file legitimately owned by a committed ExternalOperation row must be preserved even when dispatch fails - it is still needed for a future retry.');
    }
}
