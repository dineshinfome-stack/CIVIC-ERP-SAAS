<?php

namespace App\Traits;

use App\Models\Order;
use App\Models\Invoice;
use App\Models\OrderItems;
use App\Models\InvoiceItems;
use Illuminate\Database\Eloquent\Collection;

trait MakeOrderInvoiceTrait
{

    /**
     * makeOrderInvoice to generate order's invoice and return invoice.
     *
     * @param Order|Collection $order
     * @param string $status
     * @return Invoice $invoice
     */

    public function makeOrderInvoice(Order|Collection $order, $status = 'completed')
    {

        $order->status = $status;
        $order->save();

        if ($order->invoice) {
            /** @phpstan-ignore-next-line */
            $order->invoice->status = $status == 'completed' ? 'paid' : 'unpaid';
            $order->push();

            return $order->invoice;
        }

        /* Step2 - make an invoice related to recently paid order_id */
        // Phase A Task 1: was Invoice::lastInvoiceNumber() + 1 with NO
        // $companyId argument - this trait is shared by 9 payment-gateway
        // controllers (Stripe/Square/RazorPay/Paystack/Paypal/Payfast/Mollie/
        // Flutterwave/Authorize - see app/Http/Controllers/Payment/), which
        // are typically unauthenticated webhook endpoints where CompanyScope
        // is a no-op (the same class of bug Phase 0 fixed in
        // PublicUrlController::estimateAccept() - docs/erp/phase-0/tenant-
        // isolation-audit.md finding H1). Passing $order->company_id
        // explicitly, as done here, fixes that scoping gap the same way,
        // in addition to making the allocation itself row-locked and
        // retry-safe under nesting - see App\Services\DocumentNumberService's
        // class docblock RETRY CONTRACT for why the retry boundary is this
        // transaction, not the service.
        $invoice = \Illuminate\Support\Facades\DB::transaction(function () use ($order, $status) {
            $invoice = new Invoice();
            $invoice->order_id = $order->id;
            $invoice->company_id = $order->company_id;
            $invoice->client_id = $order->client_id;
            $invoice->sub_total = $order->sub_total;
            $invoice->discount = $order->discount;
            $invoice->discount_type = $order->discount_type;
            $invoice->total = $order->total;
            $invoice->currency_id = $order->currency_id;
            $invoice->status = $status == 'completed' ? 'paid' : 'unpaid';
            $invoice->note = trim_editor($order->note);
            $invoice->issue_date = now();
            $invoice->send_status = 1;

            $allocation = app(\App\Services\DocumentNumberService::class)->allocate(
                $order->company_id,
                \App\Services\DocumentNumberService::TYPE_INVOICE
            );
            $invoice->invoice_number = $allocation->formatted;
            $invoice->due_amount = 0;
            $invoice->save();

            return $invoice;
        }, \App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);

        /* Make invoice items */
        $orderItems = OrderItems::where('order_id', $order->id)->get();

        foreach ($orderItems as $item) {
            InvoiceItems::create(
                [
                    'invoice_id' => $invoice->id,
                    'item_name' => $item->item_name,
                    'item_summary' => $item->item_summary,
                    'type' => 'item',
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'amount' => $item->amount,
                    'taxes' => $item->taxes,
                    'product_id' => $item->product_id,
                    'unit_id' => $item->unit_id
                ]
            );
        }

        return $invoice;
    }

}
