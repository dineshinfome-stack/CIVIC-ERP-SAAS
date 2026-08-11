<?php

namespace App\Jobs;

use App\Models\ExternalOperation;
use App\Models\Invoice;
use App\Observers\InvoiceObserver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Phase A Task 4 remediation review point 3 (docs/erp/phase-a/posting-audit.md):
 * durable replacement for Task 4 item 8's plain DB::afterCommit() closure.
 * See UploadPurchaseOrderItemImageJob's docblock for the full rationale
 * shared by all three durable-dispatch jobs this remediation introduced.
 *
 * Idempotent: the ExternalOperation row's own status short-circuits a
 * duplicate/retried dispatch. InvoiceObserver::googleCalendarEvent() itself
 * already branches on $event->event_id (patch vs. insert), so a retry that
 * reaches the Google API again still only ever produces one calendar event
 * per invoice, never two.
 */
class SyncInvoiceCalendarJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [10, 60, 300];

    public function __construct(private readonly int $externalOperationId, private readonly int $invoiceId)
    {
    }

    public function handle(): void
    {
        $operation = ExternalOperation::withoutGlobalScopes()->find($this->externalOperationId);

        if (!$operation || $operation->status === ExternalOperation::STATUS_SUCCEEDED) {
            return;
        }

        $operation->increment('attempts');

        $invoice = Invoice::withoutGlobalScopes()->find($this->invoiceId);

        if (!$invoice) {
            $operation->status = ExternalOperation::STATUS_SUCCEEDED;
            $operation->save();

            return;
        }

        $eventId = (new InvoiceObserver())->googleCalendarEvent($invoice);

        if ($eventId) {
            DB::table('invoices')->where('id', $invoice->id)->update(['event_id' => $eventId]);
            $operation->external_id = (string) $eventId;
        }

        $operation->status = ExternalOperation::STATUS_SUCCEEDED;
        $operation->save();
    }

    public function failed(\Throwable $exception): void
    {
        $operation = ExternalOperation::withoutGlobalScopes()->find($this->externalOperationId);

        if (!$operation) {
            return;
        }

        $operation->status = ExternalOperation::STATUS_FAILED;
        $operation->last_error = $exception->getMessage();
        $operation->save();

        Log::error(sprintf(
            'Google Calendar sync permanently failed for external_operation_id=%d, invoice_id=%d: %s',
            $this->externalOperationId,
            $this->invoiceId,
            $exception->getMessage()
        ));
    }
}
