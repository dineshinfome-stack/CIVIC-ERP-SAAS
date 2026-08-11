<?php

namespace Modules\Purchase\Jobs;

use App\Helper\Files;
use App\Models\ExternalOperation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File as FileFacade;
use Illuminate\Support\Facades\Log;
use Modules\Purchase\Entities\PurchaseItemImage;

/**
 * Phase A Task 4 remediation review point 3 (docs/erp/phase-a/posting-audit.md):
 * durable replacement for the plain DB::afterCommit() closure Task 4 item 4
 * originally used for this upload. That closure only lived in PHP process
 * memory - a crash or restart between the transaction committing and the
 * closure running would have silently lost the attachment forever, with no
 * record it was ever supposed to happen. Dispatched with ->afterCommit()
 * onto the 'database' queue connection (this app already runs
 * `queue:work database --tries=3 --stop-when-empty` on its scheduler - see
 * app/Console/Kernel.php), so the job row is durably persisted in the
 * `jobs` table before this class ever runs, and survives a process crash at
 * any point after the originating transaction commits.
 *
 * The uploaded file itself cannot be queued directly - PHP deletes HTTP
 * upload temp files at the end of the request, long before a queued job
 * (processed by a separate worker, possibly minutes later) would run. The
 * observer that dispatches this job is responsible for first moving the
 * file to a stable staging path (see PurchaseOrderObserver::
 * processItemsAndAttachments()) and storing that path in the
 * ExternalOperation row's payload - this job reconstructs an UploadedFile
 * from that stable path (Symfony's $test=true constructor flag is exactly
 * this use case: a file that is not a live PHP upload but should behave
 * like one for validation/storage purposes).
 */
class UploadPurchaseOrderItemImageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [10, 60, 300];

    public function __construct(private readonly int $externalOperationId)
    {
    }

    public function handle(): void
    {
        $operation = ExternalOperation::withoutGlobalScopes()->find($this->externalOperationId);

        if (!$operation) {
            return;
        }

        if ($operation->status === ExternalOperation::STATUS_SUCCEEDED) {
            // Already done - a duplicate dispatch or a stale queue retry
            // must be a no-op, never a second upload.
            return;
        }

        $operation->increment('attempts');

        $payload = $operation->payload ?? [];
        $purchaseItemId = (int) $operation->subject_id;
        $stagedPath = $payload['staged_path'] ?? null;

        // Idempotency belt-and-braces: if a PurchaseItemImage row already
        // exists for this item (a previous attempt uploaded the file and
        // wrote the row, but crashed or threw before this job could mark
        // the operation succeeded), do not re-upload - just reconcile the
        // operation's own status and stop. This is what actually prevents
        // a retry from creating a duplicate file.
        $existingImage = PurchaseItemImage::where('purchase_item_id', $purchaseItemId)->first();

        if ($existingImage) {
            $operation->status = ExternalOperation::STATUS_SUCCEEDED;
            $operation->external_id = (string) $existingImage->id;
            $operation->save();
            $this->cleanupStagedFile($stagedPath);

            return;
        }

        if (!$stagedPath || !FileFacade::exists($stagedPath)) {
            throw new \RuntimeException("Staged upload file is missing for external_operation_id={$this->externalOperationId} (purchase_item_id={$purchaseItemId}).");
        }

        $uploadedFile = new UploadedFile(
            $stagedPath,
            $payload['original_name'] ?? basename($stagedPath),
            $payload['mime_type'] ?? null,
            null,
            true
        );

        $filename = Files::uploadLocalOrS3($uploadedFile, PurchaseItemImage::FILE_PATH . '/' . $purchaseItemId . '/');

        $image = PurchaseItemImage::create([
            'purchase_item_id' => $purchaseItemId,
            'filename' => $payload['original_name'] ?? $filename,
            'hashname' => $filename,
            'size' => $payload['size'] ?? null,
            'external_link' => '',
        ]);

        $operation->status = ExternalOperation::STATUS_SUCCEEDED;
        $operation->external_id = (string) $image->id;
        $operation->save();

        $this->cleanupStagedFile($stagedPath);
    }

    public function failed(\Throwable $exception): void
    {
        $operation = ExternalOperation::withoutGlobalScopes()->find($this->externalOperationId);

        if (!$operation) {
            return;
        }

        // Only reached once Laravel has exhausted all $tries attempts - the
        // purchase order and item are already committed and stay that way;
        // only the attachment failed. Retryable via the existing
        // order-edit flow (per Task 4 item 4's original requirement), now
        // also visible/queryable here without recreating the order. The
        // staged file has served its purpose - this specific operation
        // will not retry again, and a manual retry goes through a fresh
        // edit-and-resubmit (a new upload, a new staged file), so cleaning
        // it up now avoids an orphaned-file leak rather than keeping a
        // file nothing will ever read again.
        $operation->status = ExternalOperation::STATUS_FAILED;
        $operation->last_error = $exception->getMessage();
        $operation->save();

        $payload = $operation->payload ?? [];
        $this->cleanupStagedFile($payload['staged_path'] ?? null);

        Log::error(sprintf(
            'Purchase order item image upload permanently failed for external_operation_id=%d, purchase_item_id=%d: %s',
            $this->externalOperationId,
            $operation->subject_id,
            $exception->getMessage()
        ));
    }

    private function cleanupStagedFile(?string $stagedPath): void
    {
        if ($stagedPath && FileFacade::exists($stagedPath)) {
            FileFacade::delete($stagedPath);
        }
    }
}
