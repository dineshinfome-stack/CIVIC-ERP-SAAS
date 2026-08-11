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
use Modules\Purchase\Observers\PurchaseOrderObserver;
use Tests\TestCase;

/**
 * Phase A Task 4 item 4 (docs/erp/phase-a/posting-audit.md), durability
 * revised per the Task 4 remediation review point 3: proves a transaction
 * retry never duplicates a purchase-order item-image upload - now checked
 * at both the queue-dispatch level (only one `jobs` row survives, from the
 * successful attempt) and the eventual file/row level (only one
 * PurchaseItemImage, once that job is processed).
 *
 * Deliberately does NOT use Illuminate\Foundation\Testing\DatabaseTransactions
 * (same reasoning as tests/Feature/DocumentNumberServiceRetryContractTest.php):
 * that trait wraps every test in its own outer transaction, which would make
 * this test's own DB::transaction() call NESTED before the test even starts -
 * exactly the condition (proven in Phase A Task 0) where a deadlock is NOT
 * retried locally but thrown straight out as a DeadlockException instead.
 * This test needs to be genuinely top-level to exercise Laravel's native
 * $attempts retry the way a real, non-nested controller transaction does -
 * and, per the same DatabaseTransactionsManager mechanism AfterCommitNotificationTest
 * documents, Job::dispatch()->afterCommit() would never actually push under
 * DatabaseTransactions either. Cleans up its own rows manually in tearDown().
 */
class PurchaseOrderFileProcessingRetryTest extends TestCase
{
    private ?int $orderId = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Not wrapped in DatabaseTransactions (see class docblock), so the
        // jobs table is real and shared across tests in this process -
        // start each test from a clean slate.
        DB::table('jobs')->delete();
    }

    protected function tearDown(): void
    {
        if ($this->orderId !== null) {
            $itemIds = PurchaseItem::where('purchase_order_id', $this->orderId)->pluck('id');
            PurchaseItemImage::whereIn('purchase_item_id', $itemIds)->delete();
            ExternalOperation::withoutGlobalScopes()->where('subject_type', 'purchase_item')->whereIn('subject_id', $itemIds)->delete();
            PurchaseItem::where('purchase_order_id', $this->orderId)->delete();
            PurchaseOrder::where('id', $this->orderId)->delete();
        }

        parent::tearDown();
    }

    public function test_a_transaction_retry_never_duplicates_the_upload(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($companyId)]);

        $vendor = PurchaseVendor::create([
            'company_id' => $companyId,
            'primary_name' => 'Task 4 Retry Test Vendor ' . uniqid(),
        ]);

        Storage::fake(config('filesystems.default'));

        $file = UploadedFile::fake()->image('receipt.jpg', 100, 100);
        $attempts = 0;

        $order = DB::transaction(function () use ($companyId, $vendor, $file, &$attempts) {
            $attempts++;

            // Rolls back everything from this attempt, including whatever
            // DB::afterCommit() callback processItemsAndAttachments() below
            // would have registered - proving Laravel discards a rolled-back
            // attempt's pending afterCommit callbacks rather than carrying
            // them into the next attempt, which is what makes the
            // deferred-upload design safe under Task 0's retry mechanism.
            if ($attempts === 1) {
                throw new \Illuminate\Database\QueryException(
                    'mysql',
                    'insert into `purchase_orders` (...) values (...)',
                    [],
                    new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001)
                );
            }

            $order = PurchaseOrder::create([
                'company_id' => $companyId,
                'vendor_id' => $vendor->id,
                'sub_total' => 10,
                'total' => 10,
            ]);

            $fakeRequest = new Request([
                'item_name' => ['Test Item'],
                'item_summary' => [''],
                'cost_per_item' => [10],
                'quantity' => [1],
                'amount' => [10],
            ]);
            $fakeRequest->files->set('order_item_image', [$file]);
            app()->instance('request', $fakeRequest);

            (new PurchaseOrderObserver())->processItemsAndAttachments($order);

            return $order;
        }, 2);

        $this->orderId = $order->id;

        $this->assertSame(2, $attempts, 'Sanity check: the transaction really was retried once before succeeding.');

        // Only one job may have been durably dispatched - the first
        // attempt's ->afterCommit() registration was discarded along with
        // its whole rolled-back transaction, never reaching the jobs table.
        $this->assertSame(1, DB::table('jobs')->count(), 'Only the successful attempt may have durably queued the upload job.');

        $item = PurchaseItem::where('purchase_order_id', $order->id)->firstOrFail();

        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--stop-when-empty' => true]);

        $this->assertSame(1, PurchaseItemImage::where('purchase_item_id', $item->id)->count(), 'The upload must have happened exactly once, from the successful second attempt only - not twice, and not zero times.');

        $operation = ExternalOperation::withoutGlobalScopes()
            ->where('subject_type', 'purchase_item')->where('subject_id', $item->id)->first();
        $this->assertSame(1, ExternalOperation::withoutGlobalScopes()->where('subject_type', 'purchase_item')->where('subject_id', $item->id)->count());
        $this->assertSame(ExternalOperation::STATUS_SUCCEEDED, $operation->status);
    }
}
