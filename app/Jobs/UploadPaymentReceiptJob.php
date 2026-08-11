<?php

namespace App\Jobs;

use App\Helper\Files;
use App\Models\ExternalOperation;
use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File as FileFacade;
use Illuminate\Support\Facades\Log;

/**
 * Phase A Task 5 remediation, item 5 (docs/erp/phase-a/idempotency-design.md
 * "Payment receipt uploads"): PaymentController::store() previously ran
 * Files::uploadLocalOrS3() for the optional receipt attachment directly
 * inside the retryable, idempotency-wrapped DB transaction - a real S3/file
 * write with no place in a block that Laravel may transparently retry on
 * deadlock. Mirrors the durable pattern already proven for purchase-order
 * item images (Modules\Purchase\Jobs\UploadPurchaseOrderItemImageJob) and
 * invoice QuickBooks/Calendar sync (Task 4 remediation review point 3):
 * the file is staged to a stable local path and an ExternalOperation row
 * (status 'pending') is created BEFORE this job ever runs - so a payment
 * with a receipt attachment is either fully committed with a durable,
 * queryable pending-upload record, or (if staging itself failed) not
 * committed at all; there is no window where a Payment row exists pointing
 * at a bill file that was never actually uploaded. The payment itself is
 * financially valid and complete regardless of whether this job ever
 * succeeds - `payments.bill` merely stays null until (and unless) it does.
 *
 * Dispatched with ->onConnection('database')->afterCommit() from
 * PaymentController::store(), after the payment's own transaction commits.
 */
class UploadPaymentReceiptJob implements ShouldQueue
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
        $paymentId = (int) $operation->subject_id;
        $stagedPath = $payload['staged_path'] ?? null;

        $payment = Payment::withoutGlobalScopes()->find($paymentId);

        if (!$payment) {
            // The payment itself is gone (e.g. deleted) - nothing left to
            // attach a receipt to; clean up and stop, not an error.
            $operation->status = ExternalOperation::STATUS_FAILED;
            $operation->last_error = "Payment #{$paymentId} no longer exists.";
            $operation->save();
            $this->cleanupStagedFile($stagedPath);

            return;
        }

        // Idempotency belt-and-braces: if the payment already has a bill
        // filename (a previous attempt uploaded the file and wrote the
        // column, but crashed or threw before this job could mark the
        // operation succeeded), do not re-upload - just reconcile the
        // operation's own status and stop.
        if (!empty($payment->bill)) {
            $operation->status = ExternalOperation::STATUS_SUCCEEDED;
            $operation->external_id = $payment->bill;
            $operation->save();
            $this->cleanupStagedFile($stagedPath);

            return;
        }

        if (!$stagedPath || !FileFacade::exists($stagedPath)) {
            throw new \RuntimeException("Staged receipt file is missing for external_operation_id={$this->externalOperationId} (payment_id={$paymentId}).");
        }

        $uploadedFile = new UploadedFile(
            $stagedPath,
            $payload['original_name'] ?? basename($stagedPath),
            $payload['mime_type'] ?? null,
            null,
            true
        );

        $filename = Files::uploadLocalOrS3($uploadedFile, Payment::FILE_PATH);

        $payment->bill = $filename;
        $payment->saveQuietly();

        $operation->status = ExternalOperation::STATUS_SUCCEEDED;
        $operation->external_id = $filename;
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
        // payment itself is already committed and stays financially valid;
        // only the attachment failed. Durable and queryable here
        // (external_operations.status = 'failed') for a manual/operational
        // retry, without ever having created a Payment referencing a file
        // that doesn't exist.
        $operation->status = ExternalOperation::STATUS_FAILED;
        $operation->last_error = $exception->getMessage();
        $operation->save();

        $payload = $operation->payload ?? [];
        $this->cleanupStagedFile($payload['staged_path'] ?? null);

        Log::error(sprintf(
            'Payment receipt upload permanently failed for external_operation_id=%d, payment_id=%d: %s',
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
