<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Purchase\Entities\PurchaseItem;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchaseProduct;
use Modules\Purchase\Entities\PurchaseStockAdjustment;
use Modules\Purchase\Entities\PurchaseVendor;
use Tests\TestCase;

/**
 * Phase A Task 4 item 6 (docs/erp/phase-a/posting-audit.md): unit-level
 * proof of PurchaseOrderObserver::incrementStockAdjustment()'s two branches
 * (atomic increment of an existing row, safe creation of a new one).
 * PurchaseStockAdjustmentConcurrencyTest (a separate file) proves the actual
 * race condition is fixed under real concurrency; this file proves the
 * ordinary, single-request behavior is unchanged.
 *
 * Revised per the Task 4 remediation review point 2: purchase_stock_adjustments
 * is a genuine one-to-many, multi-row-per-product table (PurchaseInventoryController::
 * store() legitimately creates a new row per manual adjustment document), so
 * incrementStockAdjustment() only ever reads/writes the one row with
 * inventory_id IS NULL (its own auto-tracked balance row, never a manual
 * document's row, which always has a real inventory_id) - see that method's
 * own docblock for the full rationale. test_delivering_an_order_does_not_
 * touch_or_consolidate_manual_adjustment_history below proves manual rows
 * for the same product survive untouched.
 *
 * Exercised through PurchaseOrder::update(['delivery_status' => 'delivered'])
 * rather than processItemsAndAttachments(): PurchaseOrderObserver::updated()'s
 * stock-adjustment loop is NOT behind isRunningInConsoleOrSeeding() (unlike
 * created()'s), so it fires for real under PHPUnit with no console-gating
 * workaround needed.
 */
class PurchaseStockAdjustmentAtomicityTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private PurchaseVendor $vendor;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);

        $product = PurchaseProduct::withoutGlobalScopes()->where('company_id', $this->companyId)->first();

        if (!$product) {
            $this->markTestSkipped('No product exists for the seeded company.');
        }

        $this->productId = $product->id;

        $this->vendor = PurchaseVendor::create([
            'company_id' => $this->companyId,
            'primary_name' => 'Task 4 Stock Atomicity Vendor ' . uniqid(),
        ]);
    }

    private function makeDeliverableOrder(int $quantity): PurchaseOrder
    {
        $order = PurchaseOrder::create([
            'company_id' => $this->companyId,
            'vendor_id' => $this->vendor->id,
            'sub_total' => $quantity,
            'total' => $quantity,
        ]);

        PurchaseItem::create([
            'purchase_order_id' => $order->id,
            'item_name' => 'Stock Test Item',
            'type' => 'item',
            'product_id' => $this->productId,
            'quantity' => $quantity,
            'unit_price' => 1,
            'amount' => $quantity,
        ]);

        return $order->fresh();
    }

    public function test_delivering_an_order_atomically_increments_an_existing_row(): void
    {
        PurchaseStockAdjustment::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $this->companyId, 'product_id' => $this->productId, 'type' => 'quantity'],
            ['net_quantity' => 10]
        );

        $order = $this->makeDeliverableOrder(7);
        $order->update(['delivery_status' => 'delivered']);

        $rows = PurchaseStockAdjustment::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('product_id', $this->productId)
            ->where('type', 'quantity')
            ->get();

        $this->assertCount(1, $rows, 'The existing row must be incremented in place, not duplicated.');
        $this->assertSame(17.0, (float) $rows->first()->net_quantity);
    }

    public function test_delivering_an_order_creates_a_row_when_none_exists_yet(): void
    {
        PurchaseStockAdjustment::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('product_id', $this->productId)
            ->where('type', 'quantity')
            ->delete();

        $order = $this->makeDeliverableOrder(4);
        $order->update(['delivery_status' => 'delivered']);

        $adjustment = PurchaseStockAdjustment::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('product_id', $this->productId)
            ->where('type', 'quantity')
            ->first();

        $this->assertNotNull($adjustment);
        $this->assertSame(4.0, (float) $adjustment->net_quantity);
    }

    public function test_a_non_delivered_order_does_not_touch_stock_adjustments(): void
    {
        PurchaseStockAdjustment::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('product_id', $this->productId)
            ->where('type', 'quantity')
            ->delete();

        $order = $this->makeDeliverableOrder(3);
        $order->update(['sub_total' => 99]);

        $this->assertSame(
            0,
            PurchaseStockAdjustment::withoutGlobalScopes()
                ->where('company_id', $this->companyId)
                ->where('product_id', $this->productId)
                ->where('type', 'quantity')
                ->count()
        );
    }

    /**
     * Task 4 remediation review point 2: proves manual, per-document
     * adjustment history (PurchaseInventoryController::store()'s own
     * find-or-create pattern, keyed by product_id/type/reason_id/
     * inventory_id) is never touched, merged, or consolidated by the
     * PO-delivery auto-increment - they coexist as separate rows, and
     * delivering a PO only ever affects its own inventory_id-IS-NULL row.
     */
    public function test_delivering_an_order_does_not_touch_or_consolidate_manual_adjustment_history(): void
    {
        PurchaseStockAdjustment::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('product_id', $this->productId)
            ->where('type', 'quantity')
            ->delete();

        // Two separate manual adjustment documents (distinct inventory_id
        // rows), exactly as PurchaseInventoryController::store() creates
        // them - each is its own historical line, not a duplicate.
        $inventoryDocumentOne = \Modules\Purchase\Entities\PurchaseInventory::create([
            'company_id' => $this->companyId,
            'date' => now()->toDateString(),
            'type' => 'quantity',
        ]);
        $manualRowOne = PurchaseStockAdjustment::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'product_id' => $this->productId,
            'type' => 'quantity',
            'inventory_id' => $inventoryDocumentOne->id,
            'net_quantity' => 50,
            'quantity_adjustment' => 50,
            'status' => 'converted',
        ]);

        $inventoryDocumentTwo = \Modules\Purchase\Entities\PurchaseInventory::create([
            'company_id' => $this->companyId,
            'date' => now()->addDay()->toDateString(),
            'type' => 'quantity',
        ]);
        $manualRowTwo = PurchaseStockAdjustment::withoutGlobalScopes()->create([
            'company_id' => $this->companyId,
            'product_id' => $this->productId,
            'type' => 'quantity',
            'inventory_id' => $inventoryDocumentTwo->id,
            'net_quantity' => 30,
            'quantity_adjustment' => -20,
            'status' => 'converted',
        ]);

        $order = $this->makeDeliverableOrder(9);
        $order->update(['delivery_status' => 'delivered']);

        // Both manual rows survive completely unchanged - never merged,
        // deleted, or renumbered.
        $this->assertSame(50.0, (float) $manualRowOne->fresh()->net_quantity);
        $this->assertSame(30.0, (float) $manualRowTwo->fresh()->net_quantity);

        // The delivery created its OWN, separate, inventory_id-IS-NULL row.
        $autoRow = PurchaseStockAdjustment::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->where('product_id', $this->productId)
            ->where('type', 'quantity')
            ->whereNull('inventory_id')
            ->first();

        $this->assertNotNull($autoRow, 'The PO delivery must create its own auto-tracked row, not reuse a manual one.');
        $this->assertSame(9.0, (float) $autoRow->net_quantity);

        // Three distinct rows now exist for this product+type - two manual,
        // one auto-tracked - exactly the "multiple legitimate rows" this
        // table's own design (and PurchaseInventoryController's own
        // find-or-create pattern) requires.
        $this->assertSame(
            3,
            PurchaseStockAdjustment::withoutGlobalScopes()
                ->where('company_id', $this->companyId)
                ->where('product_id', $this->productId)
                ->where('type', 'quantity')
                ->count()
        );
    }
}
