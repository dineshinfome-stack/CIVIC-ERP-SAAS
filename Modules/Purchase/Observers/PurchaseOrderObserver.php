<?php

namespace Modules\Purchase\Observers;

use Exception;
use App\Helper\Files;
use Modules\Purchase\Entities\PurchaseItem;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchaseItemTax;
use Modules\Purchase\Entities\PurchaseItemImage;
use Modules\Purchase\Events\NewPurchaseOrderEvent;
use Modules\Purchase\Entities\PurchaseOrderHistory;
use Modules\Purchase\Entities\PurchaseStockAdjustment;

class PurchaseOrderObserver
{

    public function saving(PurchaseOrder $order)
    {
        if (!isRunningInConsoleOrSeeding()) {

            if (user()) {
                $order->last_updated_by = user()->id;

                if (request()->has('calculate_tax')) {
                    $order->calculate_tax = request()->calculate_tax;
                }
            }
        }
    }

    public function creating(PurchaseOrder $order)
    {

        if (!isRunningInConsoleOrSeeding()) {

            if ((request()->type && request()->type == 'send') || request()->type == 'mark_as_send') {
                $order->send_status = 1;
            } else {
                $order->send_status = 0;
            }

            if (request()->type && request()->type == 'draft') {
                $order->purchase_status = 'draft';
            }
        }

        if (company()) {
            $order->company_id = company()->id;
        }

        $order->added_by = user() ? user()->id : null;
    }

    public function created(PurchaseOrder $order)
    {
        if (!isRunningInConsoleOrSeeding()) {

            if ($order->vendor && request()->type && request()->type == 'send') {
                event(new NewPurchaseOrderEvent($order, $order->vendor));
            }

            $this->processItemsAndAttachments($order);

            $this->logOrderActivity(company()->id, $order->id, $order->vendor_id, user()->id, 'purchaseOrderCreated', 'Created');
        }
    }

    /**
     * Extracted from created() so Phase A Task 4 item 4's tests
     * (tests/Feature/PurchaseOrderFileProcessingTest.php) can exercise this
     * logic directly - created() itself is unconditionally skipped under
     * PHPUnit (isRunningInConsoleOrSeeding() is true for the entire test
     * process, a pre-existing constraint this method's extraction works
     * around rather than changes; created()'s own gating is untouched).
     */
    public function processItemsAndAttachments(PurchaseOrder $order): void
    {
            if (!empty(request()->item_name) && is_array(request()->item_name)) {

                $itemsSummary = request()->item_summary;
                $cost_per_item = request()->cost_per_item;
                $hsn_sac_code = request()->hsn_sac_code;
                $quantity = request()->quantity;
                $unitId = request()->unit_id;
                $product = request()->product_id;
                $amount = request()->amount;
                $order_item_image = request()->order_item_image;
                $order_item_image_delete = request()->order_item_image_delete;
                $order_item_image_url = request()->order_item_image_url;
                $orderOldImage = request()->image_id;

                foreach (request()->item_name as $key => $item) :
                    if (!is_null($item)) {
                        $orderItem = PurchaseItem::create(
                            [
                                'purchase_order_id' => $order->id,
                                'item_name' => $item,
                                'item_summary' => $itemsSummary[$key] ?: '',
                                'type' => 'item',
                                'unit_id' => (isset($unitId[$key]) && !is_null($unitId[$key])) ? $unitId[$key] : null,
                                'product_id' => (isset($product[$key]) && !is_null($product[$key])) ? $product[$key] : null,
                                'hsn_sac_code' => (isset($hsn_sac_code[$key]) && !is_null($hsn_sac_code[$key])) ? $hsn_sac_code[$key] : null,
                                'quantity' => $quantity[$key],
                                'unit_price' => round($cost_per_item[$key], 2),
                                'amount' => round($amount[$key], 2),
                            ]
                        );

                        if ($order->delivery_status === 'delivered') {
                            $this->incrementStockAdjustment($order->company_id, $product[$key], $quantity[$key]);
                        }
                    }

                    if (isset(request()->taxes[$key])) {
                        foreach (request()->taxes[$key] as $tax) {
                            $item = PurchaseItemTax::create([
                                'purchase_order_id' => $order->id,
                                'purchase_item_id' => $orderItem->id,
                                'tax_id' => $tax,
                            ]);
                        }
                    }

                    /* order file save here */
                    if (isset($orderItem) && isset($order_item_image_url[$key])) {
                        // External link only - no actual file I/O, so this
                        // stays synchronous exactly as before (Phase A Task 4
                        // item 4's "preserve existing external-link
                        // behavior" requirement).
                        PurchaseItemImage::create([
                            'purchase_item_id' => $orderItem->id,
                            'filename' => '',
                            'hashname' => '',
                            'size' => '',
                            'external_link' => $order_item_image_url[$key],
                        ]);
                    } elseif (isset($orderItem) && isset($order_item_image[$key])) {
                        // Phase A Task 4 item 4 (docs/erp/phase-a/posting-audit.md),
                        // durability revised per the Task 4 remediation
                        // review point 3: was a synchronous
                        // Files::uploadLocalOrS3() call (real filesystem/S3
                        // write) inside this method, which runs inside
                        // PurchaseOrderController::store()'s retryable
                        // transaction - a deadlock-triggered retry would
                        // have re-uploaded the file. A plain DB::afterCommit()
                        // closure (the original item 4 fix) only lives in
                        // process memory - a crash between the transaction
                        // committing and the closure running would silently
                        // lose the attachment forever. Fixed by staging the
                        // upload to a stable local path now (a fast, local,
                        // non-external move - safe to do here) and
                        // dispatching a durable, queued
                        // UploadPurchaseOrderItemImageJob (->afterCommit(),
                        // 'database' connection) that performs the actual
                        // upload later - see that job's docblock for why the
                        // original UploadedFile can't be queued directly.
                        // The PurchaseItemImage row is still never created
                        // before the upload itself succeeds (Task 4 item 4's
                        // original requirement, unchanged) - only the
                        // ExternalOperation tracking row exists up front.
                        $file = $order_item_image[$key];
                        $itemId = $orderItem->id;

                        $stagingDir = storage_path('app/purchase-order-staging');

                        if (!is_dir($stagingDir)) {
                            mkdir($stagingDir, 0755, true);
                        }

                        // Capture everything the object can tell us BEFORE
                        // move() - move() physically relocates the
                        // underlying file, and the original $file instance
                        // is not safe to query afterward (its getSize() in
                        // particular re-stats the pre-move path, which no
                        // longer exists once moved).
                        $originalName = $file->getClientOriginalName();
                        $mimeType = $file->getClientMimeType();
                        $size = $file->getSize();
                        $stagedName = \Illuminate\Support\Str::uuid() . '.' . $file->getClientOriginalExtension();

                        $file->move($stagingDir, $stagedName);
                        $stagedPath = $stagingDir . DIRECTORY_SEPARATOR . $stagedName;

                        $operation = \App\Models\ExternalOperation::withoutGlobalScopes()->create([
                            'company_id' => $order->company_id,
                            'operation' => \App\Models\ExternalOperation::OPERATION_PURCHASE_ORDER_ITEM_IMAGE_UPLOAD,
                            'subject_type' => 'purchase_item',
                            'subject_id' => $itemId,
                            'status' => \App\Models\ExternalOperation::STATUS_PENDING,
                            'payload' => [
                                'staged_path' => $stagedPath,
                                'original_name' => $originalName,
                                'mime_type' => $mimeType,
                                'size' => $size,
                            ],
                            // Outbox-recovery correction (docs/erp/phase-a/outbox-recovery.md):
                            // not eligible for RecoverExternalOperations until this grace
                            // period elapses, so recovery can never race the ->afterCommit()
                            // dispatch immediately below.
                            'available_at' => now()->addMinutes(\App\Models\ExternalOperation::RECOVERY_GRACE_MINUTES),
                        ]);

                        \Modules\Purchase\Jobs\UploadPurchaseOrderItemImageJob::dispatch($operation->id)
                            ->onConnection('database')
                            ->afterCommit();
                    }

                endforeach;
            }
    }

    /**
     * Phase A Task 4 item 6 (docs/erp/phase-a/posting-audit.md), revised per
     * the Task 4 remediation review point 2: was a plain read-then-write
     * ($inventory = ...->first(); ...; $inventory->save()) with no
     * company_id in the lookup at all - two concurrent "delivered" purchase
     * orders for the same product could both read the same starting
     * net_quantity and lose one increment, and the missing company_id let
     * two different companies' stock collide on the same row.
     *
     * An earlier version of this fix added UNIQUE(company_id, product_id,
     * type) on purchase_stock_adjustments. That was wrong and has been
     * reverted: re-auditing every reader/writer of this table
     * (PurchaseInventoryController::store(), InventorySummaryDataTable,
     * InventoryValuationSummaryDatatable, the Product::inventory() hasMany
     * relation, the 2026_04_14_090001 backfill migration) shows
     * purchase_stock_adjustments is a genuine one-to-many, multi-row-per-
     * product table: PurchaseInventoryController::store() legitimately
     * creates a NEW row per (product_id, type, inventory_id) for every
     * manual stock-adjustment document a user submits - inventory_id,
     * reason_id, date, and reference_number together identify a distinct
     * historical adjustment line, not a duplicate. A company/product/type
     * unique constraint would have made it impossible to ever record a
     * second manual adjustment for the same product - a real, reachable,
     * everyday use of the existing feature, not a hypothetical.
     *
     * The row this method increments is a narrower, different thing: an
     * auto-tracked running balance nudge triggered by a PO delivery, never
     * tied to any PurchaseInventory document (inventory_id stays NULL for
     * every row this method writes - it is never set here, unlike the
     * manual flow, which always sets a real one). inventory_id and
     * reason_id both carry real foreign keys (to purchase_inventory_adjustment
     * and purchase_stock_adjustment_reasons respectively), so there is no
     * available NULL-safe or sentinel-value column combination MySQL could
     * enforce as a unique key for "the one auto-tracked row" without either
     * breaking those FKs or colliding with real manual document ids -
     * ruling out a narrower unique constraint as a mechanism here.
     *
     * Instead: lock the authoritative parent PurchaseProduct row first (it
     * always exists, unlike the not-yet-created stock-adjustment row, so it
     * is the one stable thing every concurrent delivery of the same
     * product can serialize on), then locate/lock only the auto-tracked row
     * (product_id + type='quantity' + inventory_id IS NULL - never a
     * manually-created row) and increment it, or create the first one if
     * none exists yet. Holding the product lock for the whole
     * find-or-create sequence closes the concurrent-double-insert race
     * without any new schema constraint, and can never touch, merge, or
     * consolidate a manual adjustment row (those all have a real
     * inventory_id, so they never match this method's own lookup). No
     * Phase 1 stock ledger introduced - this only fixes the existing
     * net_quantity increment's atomicity for its own, narrowly-scoped row.
     */
    private function incrementStockAdjustment(int $companyId, int $productId, float $quantity): void
    {
        \Modules\Purchase\Entities\PurchaseProduct::withoutGlobalScopes()
            ->where('id', $productId)
            ->lockForUpdate()
            ->first();

        $row = PurchaseStockAdjustment::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('product_id', $productId)
            ->where('type', 'quantity')
            ->whereNull('inventory_id')
            ->lockForUpdate()
            ->first();

        if ($row) {
            $row->increment('net_quantity', $quantity);

            return;
        }

        PurchaseStockAdjustment::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'product_id' => $productId,
            'type' => 'quantity',
            'net_quantity' => $quantity,
        ]);
    }

    public function updating(PurchaseOrder $order)
    {
        if (!isRunningInConsoleOrSeeding()) {
            if (request()->type && request()->type == 'send' || request()->type == 'mark_as_send') {
                $order->send_status = 1;
            }
        }
    }

    public function updated(PurchaseOrder $order)
    {

        foreach ($order->items as $item) {



            if ($order->delivery_status === 'delivered') {
                $this->incrementStockAdjustment($order->company_id, $item->product_id, $item->quantity);
            }
        }
        if (!isRunningInConsoleOrSeeding()) {
            /*
                Step1 - Delete all orders items which are not available
                Step2 - Find old orders items, update it and check if images are newer or older
                Step3 - Insert new orders items with images
            */

            $request = request();

            $items = $request->item_name;
            $itemsSummary = $request->item_summary;
            $hsn_sac_code = $request->hsn_sac_code;
            $unitId = $request->unit_id;
            $product = $request->product_id;
            $quantity = $request->quantity;
            $cost_per_item = $request->cost_per_item;
            $amount = $request->amount;
            $order_item_image = $request->order_item_image;
            $order_item_image_url = $request->order_item_image_url;
            $item_ids = $request->item_ids;

            if (!empty($request->item_name) && is_array($request->item_name)) {
                // Step1 - Delete all order items which are not avaialable
                if (!empty($item_ids)) {
                    PurchaseItem::where('purchase_order_id', $order->id)->delete();
                }

                // Step2&3 - Find old invoices items, update it and check if images are newer or older
                foreach ($items as $key => $item) {
                    $invoice_item_id = isset($item_ids[$key]) ? $item_ids[$key] : 0;

                    try {
                        $orderItem = PurchaseItem::findOrFail($invoice_item_id);
                    } catch (Exception) {
                        $orderItem = new PurchaseItem();
                    }

                    $orderItem->purchase_order_id = $order->id;
                    $orderItem->item_name = $item;
                    $orderItem->item_summary = $itemsSummary[$key];
                    $orderItem->type = 'item';
                    $orderItem->unit_id = (isset($unitId[$key]) && !is_null($unitId[$key])) ? $unitId[$key] : null;
                    $orderItem->product_id = (isset($product[$key]) && !is_null($product[$key])) ? $product[$key] : null;
                    $orderItem->hsn_sac_code = (isset($hsn_sac_code[$key]) && !is_null($hsn_sac_code[$key])) ? $hsn_sac_code[$key] : null;
                    $orderItem->quantity = $quantity[$key];
                    $orderItem->unit_price = round($cost_per_item[$key], 2);
                    $orderItem->amount = round($amount[$key], 2);
                    $orderItem->company_id = company()->id;
                    $orderItem->saveQuietly();

                    if (isset(request()->taxes[$key])) {
                        foreach (request()->taxes[$key] as $tax) {
                            $exitingTax = PurchaseItemTax::where([
                                ['tax_id', '=', $tax],
                                ['purchase_order_id', '=',  $order->id],
                                ['purchase_item_id', '=', $orderItem->id]
                            ])->exists();

                            if (!$exitingTax) {
                                $item = PurchaseItemTax::create([
                                    'purchase_order_id' => $order->id,
                                    'purchase_item_id' => $orderItem->id,
                                    'tax_id' => $tax,
                                ]);
                            }
                        }
                    }

                    /* order file save here */
                    if ((isset($order_item_image[$key]) && $request->hasFile('order_item_image.' . $key)) || isset($order_item_image_url[$key])) {

                        /* Delete previous uploaded file if it not a product (because product images cannot be deleted) */
                        if (!isset($order_item_image_url[$key]) && $orderItem && $orderItem->purchaseItemImage) {
                            Files::deleteFile($orderItem->purchaseItemImage->hashname, PurchaseItemImage::FILE_PATH . '/' . $orderItem->id . '/');
                        }

                        $filename = '';

                        if (isset($order_item_image[$key])) {
                            $filename = Files::uploadLocalOrS3($order_item_image[$key], PurchaseItemImage::FILE_PATH . '/' . $orderItem->id . '/');
                        }

                        PurchaseItemImage::updateOrCreate(
                            [
                                'purchase_item_id' => $orderItem->id,
                            ],
                            [
                                'filename' => !isset($order_item_image_url[$key]) ? $order_item_image[$key]->getClientOriginalName() : '',
                                'hashname' => !isset($order_item_image_url[$key]) ? $filename : '',
                                'size' => !isset($order_item_image_url[$key]) ? $order_item_image[$key]->getSize() : '',
                                'external_link' => isset($order_item_image_url[$key]) ? $order_item_image_url[$key] : ''
                            ]
                        );
                    }
                }
            }
        }

        $this->logOrderActivity(company()->id, $order->id, $order->vendor_id, user()->id, 'purchaseOrderUpdated', 'Updated');

        $order->saveQuietly();
    }

    public function deleting(PurchaseOrder $order)
    {
        /* Delete invoice item files */
        $orderItems = PurchaseItem::where('purchase_order_id', $order->id)->get();

        if ($orderItems) {
            foreach ($orderItems as $orderItem) {
                Files::deleteDirectory(PurchaseItemImage::FILE_PATH . '/' . $orderItem->id);
            }
        }
    }

    public function logOrderActivity($companyID, $orderID, $vendorID, $userID, $text, $label)
    {
        $activiy = new PurchaseOrderHistory();

        $activiy->company_id = $companyID;
        $activiy->purchase_order_id = $orderID;
        $activiy->purchase_vendor_id = $vendorID;
        $activiy->user_id = $userID;
        $activiy->details = $text;
        $activiy->label = $label;

        $activiy->save();
    }
}
