<?php

namespace App\Jobs;

use App\Http\Controllers\QuickbookController;
use App\Models\ExternalOperation;
use App\Models\Invoice;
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
 * Dispatched with ->afterCommit() onto the 'database' queue connection, so
 * the job row is durably persisted before this class ever runs and
 * survives a process crash after the originating invoice transaction
 * commits. See UploadPurchaseOrderItemImageJob's docblock for the full
 * rationale shared by all three durable-dispatch jobs this remediation
 * introduced.
 *
 * Idempotent two ways: the ExternalOperation row's own status short-circuits
 * a duplicate/retried dispatch, and - belt-and-braces - invoices.
 * quickbooks_invoice_id already being set is treated as "already synced,
 * just push an update" rather than "create a second QuickBooks invoice."
 */
class SyncInvoiceQuickBooksJob implements ShouldQueue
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

        $quickBooks = new QuickbookController();

        if ($invoice->quickbooks_invoice_id) {
            // Already synced once (by this operation or an earlier one) -
            // an update, never a second create.
            $quickBooks->updateInvoice($invoice);
        } else {
            $qbInvoiceId = $quickBooks->createInvoice($invoice);
            DB::table('invoices')->where('id', $invoice->id)->update(['quickbooks_invoice_id' => $qbInvoiceId]);
            $operation->external_id = (string) $qbInvoiceId;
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
            'QuickBooks sync permanently failed for external_operation_id=%d, invoice_id=%d: %s',
            $this->externalOperationId,
            $this->invoiceId,
            $exception->getMessage()
        ));
    }
}
