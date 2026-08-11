<?php

namespace Modules\Purchase\Http\Controllers;

use Carbon\Carbon;
use App\Models\Tax;
use App\Helper\Files;
use App\Helper\Reply;
use App\Models\Product;
use App\Models\Currency;
use App\Models\UnitType;
use Illuminate\Http\Request;
use App\Models\ProductCategory;
use Illuminate\Support\Facades\App;
use Modules\Purchase\Entities\PurchaseBill;
use Modules\Purchase\Entities\PurchaseItem;
use Illuminate\Contracts\Support\Renderable;
use Modules\Purchase\Entities\PurchaseOrder;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Entities\PurchaseProduct;
use Modules\Purchase\Entities\PurchaseSetting;
use App\Http\Controllers\AccountBaseController;
use Modules\Purchase\Entities\PurchaseVendorItem;
use Modules\Purchase\Entities\PurchasePaymentBill;
use Modules\Purchase\Entities\PurchaseDigitalSignatureSetting;
use Modules\Purchase\Entities\PurchaseVendorCredit;
use Modules\Purchase\Events\VendorCreditPaymentMade;
use Modules\Purchase\DataTables\VendorCreditDataTable;
use Modules\Purchase\Entities\PurchaseVendorCreditHistory;
use Modules\Purchase\Entities\PurchaseVendorCreditItemImage;
use Modules\Purchase\Http\Requests\VendorCredits\UpdateVendorCreditRequest;
class VendorCreditController extends AccountBaseController
{

    /**
     * Display a listing of the resource.
     * @return Renderable
     */

    public function __construct()
    {
        parent::__construct();
        $this->pageTitle = __('purchase::app.menu.addVendorCredit');

        $this->middleware(function ($request, $next) {
            abort_403(!in_array(PurchaseSetting::MODULE_NAME, $this->user->modules));

            return $next($request);
        });
    }

    public function index(VendorCreditDataTable $dataTable)
    {
        $this->pageTitle = __('purchase::app.menu.vendorCredits');
        $this->vendors = PurchaseVendor::all();

        return $dataTable->render('purchase::vendor-credits.index', $this->data);
    }

    /**
     * Show the form for creating a new resource.
     * @return Renderable
     */
    public function create(Request $request)
    {

        $this->id = request('id');
        $this->getbill = PurchaseBill::where('id', $this->id)->first();
        $this->vendor = PurchaseVendor::all();
        $this->purchaseSetting = PurchaseSetting::first();
        $this->zero = '';
        $this->lastVendorCredit = PurchaseVendorCredit::lastVendorCreditNumber() + 1;
        $this->products = PurchaseProduct::all();
        $this->categories = ProductCategory::all();
        $this->units = UnitType::all();
        $this->taxes = Tax::all();
        $this->currencies = Currency::all();
        $this->bills = PurchaseBill::get();
        $this->orderId = PurchaseBill::where('id', $request->id)->pluck('purchase_order_id')->toArray();
        $this->items = PurchaseItem::with('taxes')->whereIn('purchase_order_id', $this->orderId)->get();
        $this->order = PurchaseOrder::where('id', $this->orderId)->first();
        $this->companyCurrency = Currency::where('id', company()->currency_id)->first();

        $items = $this->items->filter(function ($value, $key) {
            return $value->type == 'item';
        });

        /** @phpstan-ignore-next-line */
        $tax = $this->items->filter(function ($value, $key) {
            return $value->type == 'tax';
        });

        $this->totalTax = $tax->sum('amount');
        $this->discount = $this->order->discount;
        $this->discountType = $this->order->discount_type;

        if ($this->discountType == 'percent') {
            $this->totalDiscount = $items->sum('amount') * $this->discount / 100;
        }

        if ($this->discountType == 'fixed') {
            $this->totalDiscount = $this->discount;
        }

        if (request()->ajax()) {
            $html = view('purchase::vendor-credits.ajax.create', $this->data)->render();

            return Reply::dataOnly(['status' => 'success', 'html' => $html, 'title' => $this->pageTitle]);
        }

        $this->view = 'purchase::vendor-credits.ajax.create';

        return view('purchase::vendor-credits.create', $this->data);
    }

    /**
     * Store a newly created resource in storage.
     * @param Request $request
     * @return Renderable
     */
    public function store(Request $request)
    {
        $items = $request->item_name;
        $cost_per_item = $request->cost_per_item;
        $quantity = $request->quantity;
        $amount = $request->amount;

        if (!empty($items)) {
            foreach ($items as $itm) {
                if (is_null($itm)) {
                    return Reply::error(__('messages.itemBlank'));
                }
            }
        }
        else {
            return Reply::error(__('messages.addItem'));
        }

        foreach ($quantity as $qty) {
            if (!is_numeric($qty) && (intval($qty) < 1)) {
                return Reply::error(__('messages.quantityNumber'));
            }
        }

        foreach ($cost_per_item as $rate) {
            if (!is_numeric($rate)) {
                return Reply::error(__('messages.unitPriceNumber'));
            }
        }

        foreach ($amount as $amt) {
            if (!is_numeric($amt)) {
                return Reply::error(__('messages.amountNumber'));
            }
        }

        // Phase A Task 0: allocate() + save() share one caller-owned
        // transaction with a retry attempt count - see PurchaseOrderController::
        // store() for the same pattern and App\Services\DocumentNumberService's
        // class docblock RETRY CONTRACT for why the retry boundary belongs
        // here, not inside the service.
        \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
            $vendorCredit = new PurchaseVendorCredit();
            $vendorCredit->vendor_id = $request->vendor_id;
            $vendorCredit->credit_note_no = $this->resolveVendorCreditNumber($request->credit_note_no);
            $vendorCredit->credit_date = Carbon::createFromFormat($this->company->date_format, $request->vendor_credit_date)->format('Y-m-d');
            $vendorCredit->sub_total = $request->sub_total;
            $vendorCredit->total = $request->total;
            $vendorCredit->currency_id = $request->currency_id;
            $vendorCredit->note = trim_editor($request->note);
            $vendorCredit->discount = round($request->discount_value, 2);
            $vendorCredit->discount_type = $request->discount_type;
            $vendorCredit->bill_id = $request->billId;
            $vendorCredit->save();

            return $vendorCredit;
        }, \App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);

        $redirectUrl = urldecode($request->redirect_url);

        if ($redirectUrl == '') {
            $redirectUrl = route('vendor-credits.index');
        }

        return Reply::redirect($redirectUrl, __('messages.recordSaved'));
    }

    /**
     * Phase A numbering fix (docs/erp/phase-a/numbering-design.md) - see
     * App\Http\Controllers\OrderController::resolveOrderNumber() for the full
     * rationale. Note: credit_note_no is not what this app actually displays
     * as "the vendor credit number" (PurchaseVendorCredit::getVendorCreditNumberAttribute()
     * derives the displayed value from id instead - a pre-existing, separate
     * inconsistency documented in docs/erp/phase-0/tenant-isolation-audit.md
     * and not something this numbering-allocation fix changes); this method
     * only makes credit_note_no itself collision-safe, matching what the
     * pre-existing code already stored there.
     */
    private function resolveVendorCreditNumber(?string $submitted): string
    {
        $allocation = app(\App\Services\DocumentNumberService::class)->allocate(
            $this->company->id,
            \App\Services\DocumentNumberService::TYPE_VENDOR_CREDIT
        );
        $submitted = trim((string) $submitted);

        if ($submitted !== '' && $submitted !== $allocation->formatted) {
            return $submitted;
        }

        return $allocation->formatted;
    }

    /**
     * Show the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function show($id)
    {

        $this->vendorCredit = PurchaseVendorCredit::with('items', 'currency', 'unit', 'bills', 'bills.order.items.taxes', 'vendors')->findOrFail($id);
        if ($this->vendorCredit->discount > 0) {
            if ($this->vendorCredit->discount_type == 'percent') {
                $this->discount = (($this->vendorCredit->discount / 100) * $this->vendorCredit->sub_total);
            }
            else {
                $this->discount = $this->vendorCredit->discount;
            }
        }
        else {
            $this->discount = 0;
        }

        $taxList = array();

        // $this->vendorCredit was already loaded through PurchaseVendorCredit's own
        // company scoping, so this is already safe - the explicit company_id filter is
        // defense-in-depth, not a fix for a reachable bug, per Phase 0 finding C1.
        $items = PurchaseVendorItem::whereNotNull('taxes')
            ->where('credit_id', $this->vendorCredit->id)
            ->where('company_id', company()->id)
            ->get();

        $this->paidAmount = $this->vendorCredit->getPaidAmount();

        foreach ($items as $item) {

            foreach (json_decode($item->taxes) as $tax) {
                $this->tax = PurchaseVendorItem::taxbyid($tax)->first();

                if (!isset($taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'])) {

                    if ($this->vendorCredit->calculate_tax == 'after_discount' && $this->discount > 0) {
                        $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = ($item->amount - ($item->amount / $this->vendorCredit->sub_total) * $this->discount) * ($this->tax->rate_percent / 100);

                    }
                    else {
                        $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = $item->amount * ($this->tax->rate_percent / 100);
                    }

                }
                else {
                    if ($this->vendorCredit->calculate_tax == 'after_discount' && $this->discount > 0) {
                        $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] + (($item->amount - ($item->amount / $this->vendorCredit->sub_total) * $this->discount) * ($this->tax->rate_percent / 100));

                    }
                    else {
                        $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] + ($item->amount * ($this->tax->rate_percent / 100));
                    }
                }
            }
        }

        $this->taxes = $taxList;


        $this->settings = company();
        $this->vendorCreditSetting = invoice_setting();

        $this->view = 'purchase::vendor-credits.ajax.overview';
        $tab = request('tab');

        switch ($tab) {
        case 'history':
            return $this->history($id);
        default:
            $this->view = 'purchase::vendor-credits.ajax.overview';
            break;
        }

        if (request()->ajax()) {
            $html = view($this->view, $this->data)->render();

            return Reply::dataOnly(['status' => 'success', 'html' => $html, 'title' => $this->pageTitle]);
        }

        $this->activeTab = $tab ?: 'overview';

        return view('purchase::vendor-credits.show', $this->data);

    }

    /**
     * Show the form for editing the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function edit(Request $request, $id)
    {
        $this->vendorCredit = PurchaseVendorCredit::with('vendors', 'items', 'items.purchaseVendorCreditItemImage', 'bills', 'bills.order.items.taxes')->findOrFail($id);
        $this->vendor = PurchaseVendor::all();
        $this->purchaseSetting = PurchaseSetting::first();
        $this->invoiceSetting = invoice_setting();
        $this->pageTitle = $this->vendorCredit->vendors->primary_name;
        $this->currencies = Currency::all();
        $this->categories = ProductCategory::all();
        $this->units = UnitType::all();
        $this->bills = PurchaseBill::get();
        $this->products = Product::all();
        $this->zero = '';
        $this->lastVendorCredit = PurchaseVendorCredit::lastVendorCreditNumber() + 1;
        $this->getbill = PurchaseBill::where('id', $id)->first();
        $this->taxes = Tax::all();
        $this->companyCurrency = Currency::where('id', company()->currency_id)->first();

        if (request()->ajax()) {

            $html = view('purchase::vendor-credits.ajax.edit', $this->data)->render();

            return Reply::dataOnly(['status' => 'success', 'html' => $html, 'title' => $this->pageTitle]);
        }

        $this->view = 'purchase::vendor-credits.ajax.edit';

        return view('purchase::vendor-credits.create', $this->data);

    }

    /**
     * Update the specified resource in storage.
     * @param Request $request
     * @param int $id
     * @return Renderable
     */
    public function update(UpdateVendorCreditRequest $request, $id)
    {
        $items = $request->item_name;
        $cost_per_item = $request->cost_per_item;
        $hsn_sac_code = $request->hsn_sac_code;
        $quantity = $request->quantity;
        $amount = $request->amount;
        $itemsSummary = $request->item_summary;
        $tax = $request->taxes;

        $vendorCredit = PurchaseVendorCredit::findOrFail($id);
        $vendorCredit->credit_date = Carbon::createFromFormat($this->company->date_format, $request->vendor_credit_date)->format('Y-m-d');
        $vendorCredit->currency_id = $request->currency_id;
        $vendorCredit->note = trim_editor($request->note);

        $vendorCredit->save();

        return Reply::redirect(route('vendor-credits.show', $vendorCredit->id), __('messages.updateSuccess'));
    }

    /**
     * Remove the specified resource from storage.
     * @param int $id
     * @return Renderable
     */
    public function destroy($id)
    {
        $vendorCreditDelete = PurchaseVendorCredit::findOrFail($id);
        $vendorCreditDelete->delete();

        return Reply::successWithData(__('messages.deleteSuccess'), ['redirectUrl' => route('vendor-credits.index')]);
    }

    public function addItem(Request $request)
    {
        $this->items = Product::findOrFail($request->id);

        $this->invoiceSetting = invoice_setting();

        $exchangeRate = Currency::findOrFail($request->currencyId);

        if (!is_null($exchangeRate) && !is_null($exchangeRate->exchange_rate)) {
            if ($this->items->total_amount != '') {
                /** @phpstan-ignore-next-line */
                $this->items->price = floor($this->items->total_amount * $exchangeRate->exchange_rate);
            }
            else {

                $this->items->price = floatval($this->items->price) * floatval($exchangeRate->exchange_rate);
            }
        }
        else {
            if ($this->items->total_amount != '') {
                $this->items->price = $this->items->total_amount;
            }
        }

        $this->items->price = number_format((float)$this->items->price, 2, '.', '');
        $this->taxes = Tax::all();
        $this->units = UnitType::all();
        $view = view('purchase::vendor-credits.ajax.add_item', $this->data)->render();

        return Reply::dataOnly(['status' => 'success', 'view' => $view]);
    }

    public function applyQuickAction(Request $request)
    {
        switch ($request->action_type) {
        case 'delete':
            $this->deleteRecords($request);

            return Reply::success(__('messages.deleteSuccess'));
        default:
            return Reply::error(__('messages.selectAction'));
        }
    }

    protected function deleteRecords($request)
    {

        PurchaseVendorCredit::whereIn('id', explode(',', $request->row_ids))->delete();

        return true;
    }

    public function download($id)
    {
        $this->vendorCredit = PurchaseVendorCredit::with('items', 'currency', 'unit', 'bills', 'bills.order.items.taxes')->findOrFail($id);
        $this->purchaseDigitalSignatureSetting = PurchaseDigitalSignatureSetting::withoutGlobalScopes()->where('company_id', $this->company->id)->first();
        $pdfOption = $this->domPdfObjectForDownload($id);
        $pdf = $pdfOption['pdf'];
        $filename = $pdfOption['fileName'];

        return $pdf->download($filename . '.pdf');
    }

    public function domPdfObjectForDownload($id)
    {
        $this->invoiceSetting = invoice_setting();
        $this->purchaseDigitalSignatureSetting = PurchaseDigitalSignatureSetting::withoutGlobalScopes()->where('company_id', $this->company->id)->first();
        $this->proposal = PurchaseVendorCredit::with('items', 'vendors', 'currency', 'unit')->findOrFail($id);
        App::setLocale($this->invoiceSetting->locale ?? 'en');
        Carbon::setLocale($this->invoiceSetting->locale ?? 'en');

        if ($this->proposal->discount > 0) {
            if ($this->proposal->discount_type == 'percent') {
                $this->discount = (($this->proposal->discount / 100) * $this->proposal->sub_total);
            }
            else {
                $this->discount = $this->proposal->discount;
            }
        }
        else {
            $this->discount = 0;
        }

        $taxList = array();

        // $this->proposal was already loaded through PurchaseVendorCredit's own company
        // scoping, so this is already safe - the explicit company_id filter is
        // defense-in-depth, not a fix for a reachable bug, per Phase 0 finding C1.
        $items = PurchaseVendorItem::whereNotNull('taxes')
            ->where('credit_id', $this->proposal->id)
            ->where('company_id', company()->id)
            ->get();
        $this->invoiceSetting = invoice_setting();

        foreach ($items as $item) {

            foreach (json_decode($item->taxes) as $tax) {
                $this->tax = PurchaseVendorItem::taxbyid($tax)->first();

                if ($this->tax) {
                    if (!isset($taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'])) {

                        if ($this->proposal->calculate_tax == 'after_discount' && $this->discount > 0) {
                            $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = ($item->amount - ($item->amount / $this->proposal->sub_total) * $this->discount) * ($this->tax->rate_percent / 100);

                        }
                        else {
                            $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = $item->amount * ($this->tax->rate_percent / 100);
                        }

                    }
                    else {
                        if ($this->proposal->calculate_tax == 'after_discount' && $this->discount > 0) {
                            $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] + (($item->amount - ($item->amount / $this->proposal->sub_total) * $this->discount) * ($this->tax->rate_percent / 100));

                        }
                        else {
                            $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] + ($item->amount * ($this->tax->rate_percent / 100));
                        }
                    }
                }
            }
        }

        $this->taxes = $taxList;

        $this->company = company();

        $pdf = app('dompdf.wrapper');

        $pdf->setOption('enable_php', true);
        $pdf->setOption('isHtml5ParserEnabled', true);
        $pdf->setOption('isRemoteEnabled', true);

        $pdf->loadView('purchase::vendor-credits.pdf.file', $this->data);

        $dom_pdf = $pdf->getDomPDF();
        $canvas = $dom_pdf->getCanvas();
        $canvas->page_text(530, 820, 'Page {PAGE_NUM} of {PAGE_COUNT}', null, 10);
        $filename = __('purchase::app.menu.vendorCredit') . '-' . $this->proposal->id;

        return [
            'pdf' => $pdf,
            'fileName' => $filename
        ];
    }

    public function getBills(Request $request)
    {
        if ($request->id != 'null') {
            $getBills = PurchaseBill::where('purchase_vendor_id', $request->id)->where('status', 'paid')->get();
        }
        else {
            $getBills = PurchaseBill::get();
        }

        return Reply::dataOnly(['status' => 'success', 'data' => $getBills]);
    }

    public function deleteCreditItemImage(Request $request)
    {
        // Scoped via the owning item's company_id, not a bare vendor_item_id lookup:
        // request()->invoice_item_id is client-supplied and this action deletes a real
        // file plus its DB row - an unscoped lookup let any authenticated user of any
        // company delete another company's uploaded file by guessing/enumerating its
        // vendor_item_id. Per docs/erp/phase-0/tenant-isolation-audit.md finding C1.
        $item = PurchaseVendorCreditItemImage::where('vendor_item_id', $request->invoice_item_id)
            ->whereHas('item', function ($query) {
                $query->where('company_id', company()->id);
            })
            ->first();

        if ($item) {
            Files::deleteFile($item->hashname, 'vendorCredit-files/' . $item->id . '/');
            $item->delete();
        }

        return Reply::success(__('messages.deleteSuccess'));
    }

    public function addBillItem(Request $request)
    {

        $this->orderId = PurchaseBill::where('id', $request->id)->pluck('purchase_order_id')->toArray();
        $this->items = PurchaseItem::whereIn('purchase_order_id', $this->orderId)->get();
        $this->invoiceSetting = invoice_setting();

        $exchangeRate = Currency::findOrFail($request->currencyId);

        if (!is_null($exchangeRate) && !is_null($exchangeRate->exchange_rate)) {
            if ($this->items[0]->total_amount != '') {
                /** @phpstan-ignore-next-line */
                $this->items->price = floor($this->items[0]->total_amount * $exchangeRate->exchange_rate);
            }
            else {

                $this->items->price = floatval($this->items[0]->price) * floatval($exchangeRate->exchange_rate);
            }
        }
        else {
            if ($this->items->total_amount != '') {
                $this->items->price = $this->items->total_amount;
            }
        }

        $this->items->price = number_format((float)$this->items->price, 2, '.', '');
        $this->taxes = Tax::all();
        $this->units = UnitType::all();
        $view = view('purchase::vendor-credits.ajax.add_bill_item', $this->data)->render();

        return Reply::dataOnly(['status' => 'success', 'view' => $view]);
    }

    public function history($id)
    {
        $tab = request('tab');
        $this->activeTab = $tab ?: 'overview';
        $this->history = PurchaseVendorCreditHistory::where('purchase_credit_id', $id)->orderByDesc('id')->get();
        $this->view = 'purchase::vendor-credits.ajax.history';

        return view('purchase::vendor-credits.show', $this->data);
    }

    public function applyToBill($id)
    {
        $this->pageTitle = __('purchase::app.applyToBill');

        // Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
        // see InvoiceController::create()'s matching comment.
        $this->idempotencyToken = (string) \Illuminate\Support\Str::uuid();

        $this->vendorCredit = PurchaseVendorCredit::findOrFail($id);
        $this->nonPaidInvoices = PurchaseBill::select('purchase_bills.*')->where('credit_note', 0)
            ->where(function ($q) {
                $q->where('purchase_bills.status', 'open')
                    ->orWhere('purchase_bills.status', 'partially_paid');
            })
            ->where('purchase_vendor_id', $this->vendorCredit->vendor_id);

        $this->nonPaidInvoices = $this->nonPaidInvoices->with('purchasePaymentBills')->get();

        if (request()->ajax()) {
            $html = view('purchase::vendor-credits.ajax.apply_to_bill', $this->data)->render();

            return Reply::dataOnly(['status' => 'success', 'html' => $html, 'title' => $this->pageTitle]);
        }

        $this->view = 'purchase::vendor-credits.ajax.apply_to_bill';

        return view('purchase::vendor-credits.create', $this->data);
    }

    /**
     * Phase A Task 4 item 1 (docs/erp/phase-a/posting-audit.md): this method
     * previously had no transaction at all - each bill's payment row and
     * status/due-amount update committed independently, and the credit
     * note's own status was saved once, last, with nothing to prevent it
     * being skipped entirely if an earlier bill's save() failed. It also
     * trusted the client-submitted amounts directly against a
     * pre-lock read of creditAmountRemaining(), so two concurrent
     * submissions against the same credit note could both believe the full
     * balance was available.
     *
     * Fixed: one transaction; the credit note row locked first (the
     * aggregate root - any concurrent application against the SAME credit
     * note serializes on this lock); every affected bill row locked next, in
     * ascending id order (deterministic - two concurrent multi-bill
     * applications can never acquire the same set of bill locks in opposite
     * orders, so they can't deadlock each other over lock order); available
     * credit and each bill's due amount recalculated only after all locks
     * are held, never from the request payload; over-application against
     * either the credit note's total remaining or any single bill's own due
     * amount is rejected via InvalidPostingAmountException before any write
     * happens. VendorCreditPaymentMade dispatch moved to DB::afterCommit() -
     * see App\Services\DocumentNumberService's class docblock RETRY CONTRACT
     * for why the retry boundary and side-effect timing matter together.
     */
    public function applyBillCredit(Request $request, $id)
    {
        $totalCreditAmount = 0.00;

        foreach ($request->invoices as $invoice) {
            $totalCreditAmount += $invoice['value'];
        }

        if ($totalCreditAmount == 0) {
            return Reply::error(__('messages.pleaseEnterCreditAmount'));
        }

        // Deterministic (ascending bill id) lock order - independent of
        // whatever order the client submitted them in.
        $submittedInvoices = collect($request->invoices)
            ->filter(fn ($invoice) => $invoice['value'] !== '0' && !is_null($invoice['value']))
            ->map(fn ($invoice) => ['invoiceId' => (int) $invoice['invoiceId'], 'value' => (float) $invoice['value']])
            ->sortBy('invoiceId')
            ->values();

        $vendorCreditId = (int) $id;

        // Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
        // Task 4's row locking and over-application checks stop this
        // application from ever exceeding what the credit/bills actually
        // have available, but nothing stopped a VALID application (amounts
        // that fit within the available balance) from being applied twice
        // on a resubmission - double-clicking "apply" on a legitimate
        // 50-against-bill-X application would apply 50 twice, silently
        // consuming 100 of real credit for one intended application. The
        // idempotency key is the explicit `idempotency_token` minted by
        // applyToBill() and carried through the form as a hidden field (see
        // Modules/Purchase/Resources/views/vendor-credits/ajax/apply_to_bill.blade.php)
        // - an identical resubmission (double-click, network retry)
        // resolves to the original result; a genuinely different, later
        // application (a fresh token - different bills or amounts, or the
        // same amounts on a separate, deliberate occasion) proceeds
        // normally, per this task's "do not treat ordinary intentional
        // repeat purchases as duplicates" rule.
        $applicationFingerprint = [
            'vendor_credit_id' => $vendorCreditId,
            'invoices' => $submittedInvoices->toArray(),
        ];
        $idempotencyService = app(\App\Services\IdempotencyService::class);

        try {
            $response = $idempotencyService->handle(
                company()->id,
                'vendor_credit.apply',
                $idempotencyService->resolveToken($request),
                $applicationFingerprint,
                function () use ($submittedInvoices, $vendorCreditId) {
                    $creditNote = \Illuminate\Support\Facades\DB::transaction(function () use ($submittedInvoices, $vendorCreditId) {
                        $creditNote = PurchaseVendorCredit::where('id', $vendorCreditId)->lockForUpdate()->firstOrFail();

                        $lockedBills = [];

                        foreach ($submittedInvoices as $invoice) {
                            $lockedBills[$invoice['invoiceId']] = PurchaseBill::where('id', $invoice['invoiceId'])->lockForUpdate()->firstOrFail();
                        }

                        $availableCredit = $creditNote->creditAmountRemaining();
                        $requestedTotal = $submittedInvoices->sum('value');

                        if ($requestedTotal > $availableCredit + 0.01) {
                            throw new \App\Exceptions\InvalidPostingAmountException(
                                "vendor credit #{$creditNote->id}",
                                $requestedTotal,
                                $availableCredit
                            );
                        }

                        $dispatchAfterCommit = [];

                        foreach ($submittedInvoices as $invoice) {
                            $reqInvoice = $lockedBills[$invoice['invoiceId']];
                            $value = $invoice['value'];

                            $dueBeforeThisApplication = $reqInvoice->amountDue($creditNote->vendor_id);

                            if ($value > $dueBeforeThisApplication + 0.01) {
                                throw new \App\Exceptions\InvalidPostingAmountException(
                                    "purchase bill #{$reqInvoice->id}",
                                    $value,
                                    $dueBeforeThisApplication
                                );
                            }

                            $payment = new PurchasePaymentBill();
                            $payment->purchase_bill_id = $reqInvoice->id;
                            $payment->purchase_vendor_credits_id = $creditNote->id;
                            $payment->total_paid = $value;
                            $payment->gateway = 'Credit Note';
                            $payment->purchase_vendor_id = $creditNote->vendor_id;
                            $payment->save();

                            // amountPaid()/amountDue() read Eloquent relations
                            // (paymentBill/purchasePaymentBills), which cache on
                            // first access - amountDue() was already called above
                            // (the over-application check), so without this reload
                            // both methods would return the stale, pre-insert sum
                            // instead of reflecting the payment row just written.
                            $reqInvoice->load(['paymentBill', 'purchasePaymentBills']);
                            $reqInvoice->status = $reqInvoice->total > $reqInvoice->amountPaid() ? 'partially_paid' : 'paid';
                            $reqInvoice->due_amount = $reqInvoice->amountDue($creditNote->vendor_id);
                            $reqInvoice->save();

                            $dispatchAfterCommit[] = [
                                'amount' => $value,
                                'remaining' => $creditNote->creditAmountRemaining(),
                            ];
                        }

                        if ($creditNote->creditAmountRemaining() <= 0) {
                            $creditNote->status = 'closed';
                        }

                        $creditNote->save();

                        \Illuminate\Support\Facades\DB::afterCommit(function () use ($creditNote, $dispatchAfterCommit) {
                            foreach ($dispatchAfterCommit as $dispatch) {
                                event(new VendorCreditPaymentMade($creditNote, $dispatch['amount'], $dispatch['remaining']));
                            }
                        });

                        return $creditNote;
                    }, \App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);

                    return [
                        'subject_type' => 'vendor_credit',
                        'subject_id' => $creditNote->id,
                        'redirect_url' => route('vendor-credits.show', $creditNote->id),
                    ];
                }
            );
        } catch (\App\Exceptions\InvalidPostingAmountException $e) {
            return Reply::error($e->getMessage());
        } catch (\App\Exceptions\IdempotencyTokenRequiredException $e) {
            return Reply::error('A valid idempotency token is required.');
        } catch (\App\Exceptions\IdempotencyConflictException $e) {
            // Reachable now that the key is an explicit client-supplied
            // token, decoupled from the payload - see
            // InvoiceController::store()'s matching catch block for why.
            return Reply::error('Duplicate submission detected.');
        }

        // Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md
        // "Permanent financial tombstone"): a replay long after the cached
        // response body has been pruned still resolves via subject_id
        // alone (IdempotencyService::handle() reconstructs a minimal
        // response in that case) - redirect_url is a convenience field, not
        // part of the permanent identity, so it may be absent.
        $redirectUrl = $response['redirect_url'] ?? route('vendor-credits.show', $response['subject_id']);

        return Reply::redirect($redirectUrl, __('messages.creditNoteAppliedSuccessfully'));
    }

}
