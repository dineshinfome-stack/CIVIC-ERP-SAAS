<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\ExternalOperation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Purchase\Entities\PurchaseItem;
use Modules\Purchase\Entities\PurchaseItemImage;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchaseVendor;
use Tests\TestCase;

/**
 * Phase A Task 4 item 4 (docs/erp/phase-a/posting-audit.md), durability
 * revised per the Task 4 remediation review point 3: proves
 * Modules\Purchase\Observers\PurchaseOrderObserver's item-image handling no
 * longer performs the actual file/S3 write inside the retryable financial
 * transaction, never creates the PurchaseItemImage row before the upload
 * itself succeeds, and a failed upload neither rolls back nor duplicates
 * the already-committed purchase order - and now, additionally, that the
 * upload is dispatched as a genuinely durable queued job (a durable `jobs`
 * table row exists immediately after commit, before anything has actually
 * run) rather than a plain in-memory DB::afterCommit() closure.
 *
 * NOT wrapped in DatabaseTransactions: Laravel's Job::dispatch()->afterCommit()
 * uses the exact same DatabaseTransactionsManager mechanism as
 * DB::afterCommit() - under DatabaseTransactions' own always-rolled-back
 * outer transaction, the job would never actually be pushed to the queue at
 * all (the same finding already established for DB::afterCommit() itself in
 * AfterCommitNotificationTest). Cleans up its own rows manually in
 * tearDown().
 */
class PurchaseOrderFileProcessingTest extends TestCase
{
    private int $companyId;
    private PurchaseVendor $vendor;
    private array $orderIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);

        $this->vendor = PurchaseVendor::create([
            'company_id' => $this->companyId,
            'primary_name' => 'Task 4 File Test Vendor ' . uniqid(),
        ]);

        Storage::fake(config('filesystems.default'));

        // Not wrapped in DatabaseTransactions (see class docblock), so the
        // jobs table is real and shared across tests in this process -
        // start each test from a clean slate.
        DB::table('jobs')->delete();
    }

    protected function tearDown(): void
    {
        if (!empty($this->orderIds)) {
            $items = PurchaseItem::whereIn('purchase_order_id', $this->orderIds)->get();
            $operations = ExternalOperation::withoutGlobalScopes()->where('subject_type', 'purchase_item')->whereIn('subject_id', $items->pluck('id'))->get();

            // A test that stops before the queue worker ever runs (by
            // design) can leave its staged file un-cleaned-up - the job
            // itself only cleans up on success/final-failure, neither of
            // which happened. Not a production concern (a real crash there
            // is exactly what the durable ExternalOperation row exists to
            // make recoverable), but still real test-process housekeeping.
            foreach ($operations as $operation) {
                $stagedPath = $operation->payload['staged_path'] ?? null;

                if ($stagedPath && file_exists($stagedPath)) {
                    @unlink($stagedPath);
                }
            }

            PurchaseItemImage::whereIn('purchase_item_id', $items->pluck('id'))->delete();
            $operations->each->delete();
            PurchaseItem::whereIn('purchase_order_id', $this->orderIds)->delete();
            PurchaseOrder::whereIn('id', $this->orderIds)->delete();
        }

        PurchaseVendor::where('id', $this->vendor->id)->delete();

        parent::tearDown();
    }

    /**
     * Creates a real PurchaseOrder with one item, driven through
     * PurchaseOrderObserver::created() exactly as PurchaseOrderController::
     * store() triggers it - by swapping the global request() (which the
     * observer reads directly), then calling PurchaseOrderObserver::
     * processItemsAndAttachments() directly - created() itself is
     * unconditionally skipped under PHPUnit (isRunningInConsoleOrSeeding()
     * is true for the whole test process), a pre-existing constraint this
     * works around, not something this fix changes. All inside the same
     * DB::transaction() the real controller uses, so ->afterCommit()
     * behaves identically to production.
     */
    private function createOrderWithItemImage(?UploadedFile $file): PurchaseOrder
    {
        $fakeRequest = new Request([
            'item_name' => ['Test Item'],
            'item_summary' => [''],
            'cost_per_item' => [10],
            'quantity' => [1],
            'amount' => [10],
        ]);

        if ($file) {
            $fakeRequest->files->set('order_item_image', [$file]);
        }

        app()->instance('request', $fakeRequest);

        $order = DB::transaction(function () {
            $order = PurchaseOrder::create([
                'company_id' => $this->companyId,
                'vendor_id' => $this->vendor->id,
                'sub_total' => 10,
                'total' => 10,
            ]);

            (new \Modules\Purchase\Observers\PurchaseOrderObserver())->processItemsAndAttachments($order);

            return $order;
        }, \App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);

        $this->orderIds[] = $order->id;

        return $order;
    }

    private function runQueueOnce(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--stop-when-empty' => true,
        ]);
    }

    public function test_the_upload_is_durably_queued_immediately_after_commit_before_anything_runs(): void
    {
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $order = $this->createOrderWithItemImage($file);
        $item = PurchaseItem::where('purchase_order_id', $order->id)->firstOrFail();

        // The commit already happened (createOrderWithItemImage returned) -
        // proving the job row exists NOW, before the queue worker has run
        // at all, is what proves a process crash right here would not lose
        // the operation: it is durably sitting in the `jobs` table, not
        // just scheduled in PHP memory.
        $this->assertSame(1, DB::table('jobs')->count(), 'The upload job must be durably persisted in the jobs table immediately after commit.');

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('operation', ExternalOperation::OPERATION_PURCHASE_ORDER_ITEM_IMAGE_UPLOAD)
            ->where('subject_type', 'purchase_item')
            ->where('subject_id', $item->id)
            ->first();

        $this->assertNotNull($operation);
        $this->assertSame(ExternalOperation::STATUS_PENDING, $operation->status);
        $this->assertSame(0, PurchaseItemImage::where('purchase_item_id', $item->id)->count(), 'No PurchaseItemImage row may exist before the queued job actually runs.');
    }

    public function test_a_successful_upload_creates_the_attachment_once_the_queue_worker_processes_it(): void
    {
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $order = $this->createOrderWithItemImage($file);
        $item = PurchaseItem::where('purchase_order_id', $order->id)->firstOrFail();

        $this->runQueueOnce();

        $image = PurchaseItemImage::where('purchase_item_id', $item->id)->first();

        $this->assertNotNull($image, 'A successful upload must create the PurchaseItemImage row.');
        $this->assertNotSame('', $image->hashname);
        Storage::disk(config('filesystems.default'))->assertExists(PurchaseItemImage::FILE_PATH . '/' . $item->id . '/' . $image->hashname);

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('subject_type', 'purchase_item')->where('subject_id', $item->id)->first();
        $this->assertSame(ExternalOperation::STATUS_SUCCEEDED, $operation->status);
        $this->assertSame((string) $image->id, $operation->external_id);

        // The staged local file is cleaned up once the real upload succeeds.
        $stagedPath = $operation->payload['staged_path'];
        $this->assertFileDoesNotExist($stagedPath);
    }

    public function test_running_the_job_twice_does_not_duplicate_the_file_or_row(): void
    {
        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);

        $order = $this->createOrderWithItemImage($file);
        $item = PurchaseItem::where('purchase_order_id', $order->id)->firstOrFail();

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('subject_type', 'purchase_item')->where('subject_id', $item->id)->firstOrFail();

        // Simulates a queue retry (or an operator manually re-dispatching)
        // after the first run already succeeded - must be a clean no-op,
        // never a second file or a second PurchaseItemImage row.
        (new \Modules\Purchase\Jobs\UploadPurchaseOrderItemImageJob($operation->id))->handle();
        (new \Modules\Purchase\Jobs\UploadPurchaseOrderItemImageJob($operation->id))->handle();

        $this->assertSame(1, PurchaseItemImage::where('purchase_item_id', $item->id)->count(), 'Exactly one PurchaseItemImage row may exist despite the job running twice.');

        $images = Storage::disk(config('filesystems.default'))->allFiles(PurchaseItemImage::FILE_PATH . '/' . $item->id);
        $this->assertCount(1, $images, 'Exactly one uploaded file may exist despite the job running twice.');
    }

    public function test_a_failed_upload_does_not_roll_back_or_duplicate_the_purchase_order(): void
    {
        // A forbidden extension trips Files::validateUploadedFile() inside
        // the job, long after the order/item are already committed -
        // proving a failure there cannot undo them.
        $file = UploadedFile::fake()->create('malicious.php', 10);

        $order = $this->createOrderWithItemImage($file);

        $this->assertSame(1, PurchaseOrder::withoutGlobalScopes()->where('id', $order->id)->count(), 'The purchase order must exist despite the attachment failure.');

        $item = PurchaseItem::where('purchase_order_id', $order->id)->first();
        $this->assertNotNull($item, 'The purchase item must exist despite the attachment failure.');

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('subject_type', 'purchase_item')->where('subject_id', $item->id)->firstOrFail();

        // Directly exhaust the job's own $tries (3) by calling handle()
        // repeatedly and invoking failed() once it would truly be
        // exhausted - queue:work's real retry timing is not deterministic
        // enough for a fast unit test, but the job's own logic (what
        // actually determines pending/failed state) is exercised for real.
        for ($i = 0; $i < 3; $i++) {
            try {
                (new \Modules\Purchase\Jobs\UploadPurchaseOrderItemImageJob($operation->id))->handle();
            } catch (\Throwable $e) {
                $lastException = $e;
            }
        }
        (new \Modules\Purchase\Jobs\UploadPurchaseOrderItemImageJob($operation->id))->failed($lastException);

        $this->assertSame(0, PurchaseItemImage::where('purchase_item_id', $item->id)->count(), 'No PurchaseItemImage row may be created for a failed upload - never claim success before the upload succeeds.');

        $operation->refresh();
        $this->assertSame(ExternalOperation::STATUS_FAILED, $operation->status);
        $this->assertNotNull($operation->last_error, 'The failure reason must be recorded, not just logged.');
    }

    public function test_an_external_link_image_is_still_created_synchronously_without_any_file_upload(): void
    {
        $fakeRequest = new Request([
            'item_name' => ['Test Item'],
            'item_summary' => [''],
            'cost_per_item' => [10],
            'quantity' => [1],
            'amount' => [10],
            'order_item_image_url' => ['https://example.com/receipt.jpg'],
        ]);
        app()->instance('request', $fakeRequest);

        $order = DB::transaction(function () {
            $order = PurchaseOrder::create([
                'company_id' => $this->companyId,
                'vendor_id' => $this->vendor->id,
                'sub_total' => 10,
                'total' => 10,
            ]);

            (new \Modules\Purchase\Observers\PurchaseOrderObserver())->processItemsAndAttachments($order);

            return $order;
        }, \App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);
        $this->orderIds[] = $order->id;

        $item = PurchaseItem::where('purchase_order_id', $order->id)->firstOrFail();
        $image = PurchaseItemImage::where('purchase_item_id', $item->id)->first();

        $this->assertNotNull($image);
        $this->assertSame('https://example.com/receipt.jpg', $image->external_link);
        $this->assertSame('', $image->hashname);

        // No job/operation for the external-link case - nothing to defer.
        $this->assertSame(0, DB::table('jobs')->count());
    }

}
