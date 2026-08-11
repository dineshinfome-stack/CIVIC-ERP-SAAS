<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchaseProduct;
use Modules\Purchase\Entities\PurchaseStockAdjustment;
use Modules\Purchase\Entities\PurchaseVendor;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase A Task 4 item 6 (docs/erp/phase-a/posting-audit.md), revised per
 * the Task 4 remediation review point 2: real multi-process proof that
 * simultaneous "delivered" purchase orders for the same product no longer
 * lose an increment. Before the original fix, PurchaseOrderObserver's
 * stock-adjustment logic was a plain read-then-write with no lock and no
 * company_id in the lookup - N concurrent deliveries of quantity 5 each
 * could collapse into far fewer than N*5 in net_quantity.
 *
 * Deliberately starts with NO pre-existing auto-tracked row (unlike the
 * fix's first iteration, which pre-created one) - the current mechanism is
 * lock-based (lock the parent PurchaseProduct row, then find-or-create the
 * inventory_id-IS-NULL balance row under that lock), not a DB unique
 * constraint, so the case that most needs a real concurrency proof is N
 * processes racing to create that very first row, not just N processes
 * incrementing an already-existing one. 8 real OS processes each deliver a
 * quantity-5 purchase order for the same product; the fix must make every
 * single one of those 40 units land in exactly one row.
 *
 * NOT wrapped in DatabaseTransactions: each child process opens its own
 * connection and commits independently, so a transaction in the parent test
 * process would not see their effects. Cleans up its own rows in tearDown().
 */
class PurchaseStockAdjustmentConcurrencyTest extends TestCase
{
    private ?int $companyId = null;
    private ?int $vendorId = null;
    private ?int $productId = null;
    private array $orderIds = [];

    protected function tearDown(): void
    {
        if ($this->productId !== null) {
            PurchaseStockAdjustment::withoutGlobalScopes()
                ->where('company_id', $this->companyId)
                ->where('product_id', $this->productId)
                ->where('type', 'quantity')
                ->delete();
        }

        if (!empty($this->orderIds)) {
            PurchaseOrder::whereIn('id', $this->orderIds)->delete();
        }

        if ($this->vendorId !== null) {
            PurchaseVendor::where('id', $this->vendorId)->delete();
        }

        parent::tearDown();
    }

    public function test_concurrent_delivered_purchase_orders_for_the_same_product_never_lose_an_increment(): void
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        Company::findOrFail($this->companyId);

        $product = PurchaseProduct::withoutGlobalScopes()->where('company_id', $this->companyId)->first();

        if (!$product) {
            $this->markTestSkipped('No product exists for the seeded company to exercise the stock-adjustment race against.');
        }

        $this->productId = $product->id;

        // No pre-existing row - see the class docblock for why this is the
        // more important case to prove under real concurrency now.
        PurchaseStockAdjustment::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('product_id', $this->productId)
            ->where('type', 'quantity')
            ->delete();

        $vendor = PurchaseVendor::create([
            'company_id' => $this->companyId,
            'primary_name' => 'Task 4 Stock Race Vendor ' . uniqid(),
        ]);
        $this->vendorId = $vendor->id;

        $scriptPath = base_path('tests/Support/deliver_purchase_order_process.php');
        $phpBinary = (new PhpExecutableFinder())->find() ?: 'php';

        $processCount = 8;
        $quantityEach = 5;

        $processes = [];

        for ($i = 0; $i < $processCount; $i++) {
            $process = new Process([$phpBinary, $scriptPath, (string) $admin->id, (string) $this->companyId, (string) $vendor->id, (string) $this->productId, (string) $quantityEach]);
            $process->setEnv(['APP_ENV' => 'testing']);
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        $errors = [];

        foreach ($processes as $process) {
            $process->wait();

            if (!$process->isSuccessful()) {
                $errors[] = $process->getErrorOutput();

                continue;
            }

            $decoded = json_decode(trim($process->getOutput()), true);

            if (isset($decoded['order_id'])) {
                $this->orderIds[] = (int) $decoded['order_id'];
            }
        }

        $this->assertSame([], $errors, 'Every child process must complete without error - errors: ' . implode(' | ', $errors));
        $this->assertCount($processCount, $this->orderIds);

        $adjustment = PurchaseStockAdjustment::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('product_id', $this->productId)
            ->where('type', 'quantity')
            ->whereNull('inventory_id')
            ->first();

        $this->assertNotNull($adjustment, 'Exactly one auto-tracked (inventory_id IS NULL) row must exist after the race.');
        $this->assertSame(
            (float) ($processCount * $quantityEach),
            (float) $adjustment->net_quantity,
            'Every concurrent delivery must be reflected - a lost update would leave net_quantity short of ' . ($processCount * $quantityEach) . '.'
        );

        $this->assertSame(
            1,
            PurchaseStockAdjustment::withoutGlobalScopes()
                ->where('company_id', $this->companyId)
                ->where('product_id', $this->productId)
                ->where('type', 'quantity')
                ->whereNull('inventory_id')
                ->count(),
            'Exactly one auto-tracked row may exist - the product-row-lock must have serialized the 8 concurrent find-or-create attempts into a single row, not 8 separate ones.'
        );
    }
}
