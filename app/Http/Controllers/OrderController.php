<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Stripe\Stripe;
use App\Models\Tax;
use App\Models\User;
use App\Helper\Reply;
use App\Models\Order;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Project;
use App\Models\Currency;
use App\Models\UnitType;
use App\Models\OrderItems;
use App\Models\CreditNotes;
use App\Scopes\ActiveScope;
use App\Models\InvoiceItems;
use Illuminate\Http\Request;
use App\Events\NewOrderEvent;
use App\Models\CompanyAddress;
use App\Models\CreditNoteItem;
use App\Models\OrderItemImage;
use App\Events\NewInvoiceEvent;
use App\Models\ProductCategory;
use App\Models\InvoiceItemImage;
use Illuminate\Support\Facades\DB;
use App\DataTables\OrdersDataTable;
use App\Models\CreditNoteItemImage;
use Illuminate\Support\Facades\App;
use App\Models\OfflinePaymentMethod;
use Illuminate\Support\Facades\Cookie;
use App\Http\Requests\Orders\PlaceOrder;
use App\Http\Requests\Orders\UpdateOrder;
use App\Models\PaymentGatewayCredentials;
use App\Http\Requests\Stripe\StoreStripeDetail;
use App\Models\BankAccount;
use App\Helper\UserService;
use App\Services\DocumentNumberService;

class OrderController extends AccountBaseController
{

    public function __construct()
    {
        parent::__construct();
        $this->pageTitle = 'app.menu.orders';
        $this->middleware(
            function ($request, $next) {
                abort_403(!in_array('orders', $this->user->modules));

                return $next($request);
            }
        );
    }

    public function index(OrdersDataTable $dataTable)
    {
        $viewPermission = user()->permission('view_order');
        $this->viewBankAccountPermission = user()->permission('view_bankaccount');
        abort_403(!in_array($viewPermission, ['all', 'added', 'owned', 'both']));

        $id = UserService::getUserId();

        $this->bankDetails = null;

        if ($this->viewBankAccountPermission != 'none') {
            $bankAccounts = BankAccount::where('status', 1)->where('currency_id', company()->currency_id);

            if ($this->viewBankAccountPermission == 'added') {
                $bankAccounts = $bankAccounts->where('added_by', $id);
            }

            $this->bankDetails = $bankAccounts->get();
        }

        if (!request()->ajax()) {
            $this->projects = Project::allProjects();

            if (in_array('client', user_roles())) {
                $this->clients = User::client();
            }
            else {
                $this->clients = User::allClients();
            }
        }

        return $dataTable->render('orders.index', $this->data);
    }

    public function create()
    {
        $this->addPermission = user()->permission('add_order');
        abort_403(!in_array('clients', user_modules()) || in_array('client', user_roles()) || !in_array($this->addPermission, ['all', 'added', 'both']));

        $id = UserService::getUserId();

        $this->pageTitle = __('modules.orders.createOrder');
        $this->clients = User::allClients();
        $this->products = Product::all();
        $this->categories = ProductCategory::all();
        $this->unit_types = UnitType::all();
        $this->companyAddresses = CompanyAddress::all();
        $this->projects = Project::allProjects();
        $this->lastOrder = Order::lastOrderNumber() + 1;
        $this->orderSetting = invoice_setting();
        $this->zero = '';

        if ($this->orderSetting && (strlen($this->lastOrder) < $this->orderSetting->order_digit)) {
            $condition = $this->orderSetting->order_digit - strlen($this->lastOrder);

            for ($i = 0; $i < $condition; $i++) {
                $this->zero = '0' . $this->zero;
            }
        }

        // this data is sent from project and client invoices
        $this->project = request('project_id') ? Project::findOrFail(request('project_id')) : null;

        if (request('client_id')) {
            $this->client = User::withoutGlobalScope(ActiveScope::class)->findOrFail(request('client_id'));
        }

        $this->linkInvoicePermission = user()->permission('link_invoice_bank_account');
        $this->viewBankAccountPermission = user()->permission('view_bankaccount');
        $this->paymentGateway = PaymentGatewayCredentials::first();

        $bankAccounts = BankAccount::where('status', 1)->where('currency_id', company()->currency_id);

        if ($this->viewBankAccountPermission == 'added') {
            $bankAccounts = $bankAccounts->where('added_by', $id);
        }

        $order = new Order();
        $getCustomFieldGroupsWithFields = $order->getCustomFieldGroupsWithFields();

        if ($getCustomFieldGroupsWithFields) {
            $this->fields = $getCustomFieldGroupsWithFields->fields;
        }

        $bankAccounts = $bankAccounts->get();
        $this->bankDetails = $bankAccounts;

        if (request()->ajax()) {
            $html = view('orders.ajax.admin_create', $this->data)->render();

            return Reply::dataOnly(['status' => 'success', 'html' => $html, 'title' => $this->pageTitle]);
        }

        $this->view = 'orders.ajax.admin_create';

        return view('orders.create', $this->data);

    }

    public function saveOrder($request)
    {

        $id = UserService::getUserId();

        $order = new Order();
        $order->client_id = $request->client_id ?: $id;
        $order->order_date = now()->format('Y-m-d');
        $order->sub_total = round($request->sub_total, 2);
        $order->total = round($request->total, 2);
        $order->discount = is_null($request->discount_value) ? 0 : $request->discount_value;
        $order->discount_type = $request->discount_type;
        $order->status = $request->has('status') ? $request->status : 'pending';
        $order->currency_id = $this->company->currency_id;
        $order->note = trim_editor($request->note);
        $order->show_shipping_address = (($request->has('shipping_address') && $request->shipping_address != '') ? 'yes' : 'no');
        $order->company_address_id = $request->company_address_id ?: null;
        $order->save();

        if ($order->show_shipping_address == 'yes') {
            /**
             * @phpstan-ignore-next-line
             */
            $client = $order->clientdetails;
            $client->shipping_address = $request->shipping_address;
            $client->saveQuietly();

        }

        return $order;
    }

    /**
     * XXXXXXXXXXX
     *
     * @return \Illuminate\Http\Response
     */
    public function store(PlaceOrder $request)
    {
        if (!in_array('client', user_roles())) {

            $this->addPermission = user()->permission('add_order');
            abort_403(!in_array($this->addPermission, ['all', 'added']));
        }

        $id = UserService::getUserId();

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
            if (!is_numeric($qty) && (intval($qty) < 1) || ($qty == 0)) {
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

        $order = DB::transaction(function () use ($request, $id) {
            $order = new Order();
            $order->client_id = $request->client_id ?: $id;
            $order->project_id = $request->project_id;
            $order->order_date = now()->format('Y-m-d');
            $order->sub_total = round($request->sub_total, 2);
            $order->total = round($request->total, 2);
            $order->discount = is_null($request->discount_value) ? 0 : $request->discount_value;
            $order->discount_type = $request->discount_type;
            $order->status = $request->has('status') ? $request->status : 'pending';
            $order->currency_id = $this->company->currency_id;
            $order->note = trim_editor($request->note);
            $order->show_shipping_address = (($request->has('shipping_address') && $request->shipping_address != '') ? 'yes' : 'no');
            $order->company_address_id = $request->company_address_id ?: null;
            $order->order_number = $this->resolveOrderNumber($request->order_number);
            $order->save();

            return $order;
        }, \App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);

        // To add custom fields data
        if ($request->custom_fields_data) {
            $order->updateCustomFieldData($request->custom_fields_data);
        }

        if ($order->show_shipping_address == 'yes') {
            /** @phpstan-ignore-next-line */
            $client = $order->clientdetails;
            $client->shipping_address = $request->shipping_address;
            $client->saveQuietly();
        }


        if ($request->has('status') && $request->status == 'completed') {
            $this->completeOrderAtomically($order, $request, 'completed');

            // Phase A Task 4 item 2: de-duplicated against
            // App\Observers\OrderObserver::created()'s own, independent
            // NewOrderEvent dispatch (fires during $order->save() above,
            // inside the header-creation transaction, whenever
            // request()->type == 'send' - a genuinely different trigger,
            // "this order was sent," not "this order was completed"). Both
            // conditions can be true on the same request; without this
            // check the client would get the identical notification twice.
            if ($request->type !== 'send') {
                $clientId = $order->client_id;
                $notifyUser = User::withoutGlobalScope(ActiveScope::class)->findOrFail($clientId);

                if ($notifyUser) {
                    \Illuminate\Support\Facades\DB::afterCommit(function () use ($order, $notifyUser) {
                        event(new NewOrderEvent($order, $notifyUser));
                    });
                }
            }
        }


        // Log search
        $this->logSearchEntry($order->id, $order->id, 'orders.show', 'order');

        return response(Reply::redirect(route('orders.show', $order->id), __('messages.recordSaved')))->withCookie(Cookie::forget('productDetails'));

    }

    /**
     * Phase A numbering fix (docs/erp/phase-a/numbering-design.md): the create
     * form always pre-fills a suggested order_number (computed for display
     * only, never authoritative), which the browser then posts back - there is
     * no way to distinguish "user left the suggestion untouched" from
     * "user deliberately typed the exact same value" at the HTTP layer, so a
     * genuinely different submitted value is still honored as a deliberate
     * manual override (preserving existing behavior), now backed by
     * orders_company_id_order_number_unique instead of no protection at all.
     * The common case - nothing submitted, or the client echoed the
     * (potentially stale) suggestion back - is resolved via the safe,
     * row-locked allocator instead of trusting the client, closing the race
     * condition documented in docs/erp/phase-a/numbering-audit.md. A manual
     * override "burns" the allocated auto number rather than reusing it later
     * - a normal, harmless cost of mixing manual and auto numbering.
     */
    private function resolveOrderNumber(?string $submitted): string
    {
        $allocation = app(DocumentNumberService::class)->allocate($this->company->id, DocumentNumberService::TYPE_SALES_ORDER);
        $submitted = trim((string) $submitted);

        if ($submitted !== '' && $submitted !== $allocation->formatted) {
            return $submitted;
        }

        return $allocation->formatted;
    }

    public function addItem(Request $request)
    {
        $companyCurrencyID = company()->currency_id;
        $this->item = Product::with('tax')->findOrFail($request->id);
        $this->invoiceSetting = $this->company->invoiceSetting;
        $exchangeRate = ($request->currencyId) ? Currency::findOrFail($request->currencyId) : Currency::findOrFail($companyCurrencyID);

        if($exchangeRate->exchange_rate == $request->exchangeRate){
            $exRate = $exchangeRate->exchange_rate;
        }else{
            $exRate = floatval($request->exchangeRate ?: 1);
        }

        if (!is_null($exchangeRate) && !is_null($exchangeRate->exchange_rate)) {

            if ($this->item->total_amount != '') {

                $this->item->price = floor($this->item->total_amount / $exRate);

            }
            else {
                /** @phpstan-ignore-next-line */
                $this->item->price = $this->item->price / $exRate;
            }
        }
        else {
            if ($this->item->total_amount != '') {
                $this->item->price = $this->item->total_amount;
            }
        }

        $this->item->price = number_format((float)$this->item->price, 2, '.', '');
        $this->taxes = Tax::all();
        $view = view('orders.ajax.add_item', $this->data)->render();

        return Reply::dataOnly(['status' => 'success', 'view' => $view]);
    }

    public function edit($id)
    {
        $this->order = Order::with('client', 'unit')->findOrFail($id)->withCustomFields();

        $this->editPermission = user()->permission('edit_order');

        $this->units = UnitType::all();

        $userid = UserService::getUserId();

        abort_403(in_array('client', user_roles()) || !($this->editPermission == 'all' || ($this->editPermission == 'both' && ($this->order->added_by == $userid || $this->order->client_id == $userid)) || ($this->editPermission == 'added' && $this->order->added_by == $userid) || ($this->editPermission == 'owned' && $this->order->client_id == $userid)));

        abort_403(in_array($this->order->status, ['completed', 'canceled', 'refunded']));
        $this->pageTitle = $this->order->order_number;

        $this->currencies = Currency::all();
        $this->taxes = Tax::all();
        $this->products = Product::all();
        $this->categories = ProductCategory::all();
        $this->clients = User::allClients();
        $this->companyAddresses = CompanyAddress::all();

        $getCustomFieldGroupsWithFields = $this->order->getCustomFieldGroupsWithFields();

        if ($getCustomFieldGroupsWithFields) {
            $this->fields = $getCustomFieldGroupsWithFields->fields;
        }

        if (request()->ajax()) {
            $html = view('orders.ajax.edit', $this->data)->render();

            return Reply::dataOnly(['status' => 'success', 'html' => $html, 'title' => $this->pageTitle]);
        }

        $this->view = 'orders.ajax.edit';

        return view('orders.create', $this->data);
    }

    public function update(UpdateOrder $request, $id)
    {
        $items = $request->item_name;
        $itemsSummary = $request->item_summary;
        $hsn_sac_code = $request->hsn_sac_code;
        $sku = $request->sku;
        $cost_per_item = $request->cost_per_item;
        $quantity = $request->quantity;
        $amount = $request->amount;
        $tax = $request->taxes;
        $invoice_item_image_url = $request->invoice_item_image_url;
        $item_ids = $request->item_ids;

        if ($request->total == 0) {
            return Reply::error(__('messages.amountIsZero'));
        }

        foreach ($quantity as $qty) {
            if (!is_numeric($qty) && $qty < 1) {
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

        foreach ($items as $itm) {
            if (is_null($itm)) {
                return Reply::error(__('messages.itemBlank'));
            }
        }

        $order = Order::findOrFail($id);

        if ($order->status == 'completed') {
            return Reply::error(__('messages.invalidRequest'));
        }

        $order->sub_total = round($request->sub_total, 2);
        $order->total = round($request->total, 2);
        $order->note = trim_editor($request->note);
        $order->show_shipping_address = $request->show_shipping_address;
        $order->discount = is_null($request->discount_value) ? 0 : $request->discount_value;
        $order->discount_type = $request->discount_type;
        $order->status = $request->has('status') ? $request->status : $order->status;
        $order->company_address_id = $request->company_address_id ?: null;
        $order->save();

        // To add custom fields data
        if ($request->custom_fields_data) {
            $order->updateCustomFieldData($request->custom_fields_data);
        }

        // delete old data
        if (isset($item_ids) && !empty($item_ids)) {
            OrderItems::whereNotIn('id', $item_ids)->where('order_id', $order->id)->delete();
        }

        foreach ($items as $key => $item) :

            $order_item_id = isset($item_ids[$key]) ? $item_ids[$key] : 0;

            $orderItem = OrderItems::find($order_item_id);

            if ($orderItem === null) {
                $orderItem = new OrderItems();
            }

            $orderItem->order_id = $order->id;
            $orderItem->item_name = $item;
            $orderItem->item_summary = $itemsSummary[$key];
            $orderItem->type = $item;
            $orderItem->hsn_sac_code = (isset($hsn_sac_code[$key]) ? $hsn_sac_code[$key] : null);
            $orderItem->sku = (isset($sku[$key]) ? $sku[$key] : null);
            $orderItem->quantity = $quantity[$key];
            $orderItem->unit_price = round($cost_per_item[$key], 2);
            $orderItem->amount = round($amount[$key], 2);
            $orderItem->taxes = $tax ? (array_key_exists($key, $tax) ? json_encode($tax[$key]) : null) : null;
            $orderItem->field_order = $key + 1;
            $orderItem->save();

            // Save order image url
            if (isset($invoice_item_image_url[$key])) {
                OrderItemImage::create(
                    [
                        'order_item_id' => $orderItem->id,
                        'external_link' => isset($invoice_item_image_url[$key]) ? $invoice_item_image_url[$key] : ''
                    ]
                );
            }

        endforeach;

        if ($request->has('shipping_address')) {
            if ($order->client_id != null && $order->client_id != '') {
                /** @phpstan-ignore-next-line */
                $client = $order->clientdetails;
            }

            if (isset($client)) {
                $client->shipping_address = $request->shipping_address;
                $client->save();
            }
        }

        if ($request->has('status') && $request->status == 'completed' && !$order->invoice) {
            $this->completeOrderAtomically($order, $request, 'completed');
        }

        return Reply::redirect(route('orders.index'), __('messages.updateSuccess'));
    }

    public function show($id)
    {
        $userid = UserService::getUserId();

        $this->order = Order::with('client', 'unit')->findOrFail($id)->withCustomFields();

        $this->viewPermission = user()->permission('view_order');
        abort_403(!($this->viewPermission == 'all' || ($this->viewPermission == 'both' && ($this->order->added_by == $userid || $this->order->client_id == $userid)) || ($this->viewPermission == 'owned' && $this->order->client_id == $userid) || ($this->viewPermission == 'added' && $this->order->added_by == $userid)));

        $this->pageTitle = $this->order->order_number;

        $this->discount = 0;

        $getCustomFieldGroupsWithFields = $this->order->getCustomFieldGroupsWithFields();

        if ($getCustomFieldGroupsWithFields) {
            $this->fields = $getCustomFieldGroupsWithFields->fields;
        }

        /** @phpstan-ignore-next-line */
        if ($this->order->discount > 0) {
            /** @phpstan-ignore-next-line */
            if ($this->order->discount_type == 'percent') {
                $this->discount = (($this->order->discount / 100) * $this->order->sub_total);
            }
            else {
                $this->discount = $this->order->discount;
            }
        }

        $taxList = array();

        /** @phpstan-ignore-next-line */
        $items = OrderItems::whereNotNull('taxes')
            ->where('order_id', $this->order->id)
            ->get();

        foreach ($items as $item) {
            /** @phpstan-ignore-next-line */
            if (isset($this->order) && $this->order->discount > 0 && $this->order->discount_type == 'percent') {
                $item->amount = $item->amount - (($this->order->discount / 100) * $item->amount);
            }

            foreach (json_decode($item->taxes) as $tax) {
                $this->tax = OrderItems::taxbyid($tax)->first();

                if (!isset($taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'])) {
                    $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = ($this->tax->rate_percent / 100) * $item->amount;
                }
                else {
                    $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] + (($this->tax->rate_percent / 100) * $item->amount);
                }
            }
        }

        $this->taxes = $taxList;
        $this->settings = company();
        $this->creditNote = 0;
        $this->offlinePayemntDone = ($this->order->invoice) ? 'yes' : 'no';
        $this->credentials = PaymentGatewayCredentials::first();
        $this->methods = OfflinePaymentMethod::activeMethod();
        $this->payment = Payment::where('order_id',$id)->first();

        $this->viewBankAccountPermission = user()->permission('view_bankaccount');
        $this->bankDetails = null;

        if ($this->viewBankAccountPermission != 'none') {
            $bankAccounts = BankAccount::where('status', 1)->where('currency_id', company()->currency_id);

            if ($this->viewBankAccountPermission == 'added') {
                $bankAccounts = $bankAccounts->where('added_by', $userid);
            }

            $this->bankDetails = $bankAccounts->get();
        }

        return view('orders.show', $this->data);
    }

    public function destroy($id)
    {
        $order = Order::findOrFail($id);

        $userid = UserService::getUserId();

        $this->deletePermission = user()->permission('delete_order');
        abort_403(in_array('client', user_roles()) || !($this->deletePermission == 'all' || ($this->deletePermission == 'both' && ($order->added_by == $userid || $order->client_id == $userid)) || ($this->deletePermission == 'added' && $order->added_by == $userid) || ($this->deletePermission == 'owned' && $order->client_id == $userid)));

        Order::destroy($id);

        return Reply::success(__('messages.deleteSuccess'));
    }

    public function offlinePaymentModal(Request $request)
    {
        $this->orderID = $request->order_id;
        $this->methods = OfflinePaymentMethod::activeMethod();

        return view('orders.offline.index', $this->data);
    }

    public function stripeModal(Request $request)
    {
        $this->orderID = $request->order_id;
        $this->countries = countries();

        return view('orders.stripe.index', $this->data);
    }

    public function saveStripeDetail(StoreStripeDetail $request)
    {
        $id = $request->order_id;
        $this->order = Order::with(['client'])->findOrFail($id);
        $this->settings = $this->company;
        $this->credentials = PaymentGatewayCredentials::first();

        $client = null;

        if (isset($this->order) && !is_null($this->order->client_id)) {
            /** @phpstan-ignore-next-line */
            $client = $this->order->client;
        }

        if (($this->credentials->test_stripe_secret || $this->credentials->live_stripe_secret) && !is_null($client)) {
            // Company Specific
            Stripe::setApiKey($this->credentials->stripe_mode == 'test' ? $this->credentials->test_stripe_secret : $this->credentials->live_stripe_secret);

            $total = $this->order->total;
            $totalAmount = $total;

            $customer = \Stripe\Customer::create(
                [
                    'email' => $client->email,
                    'name' => $request->clientName,
                    'address' => [
                        'line1' => $request->clientName,
                        'city' => $request->city,
                        'state' => $request->state,
                        'country' => $request->country,
                    ],
                ]
            );

            $intent = \Stripe\PaymentIntent::create(
                [
                    'amount' => $totalAmount * 100,
                    /** @phpstan-ignore-next-line */
                    'currency' => $this->order->currency->currency_code,
                    'customer' => $customer->id,
                    'setup_future_usage' => 'off_session',
                    'payment_method_types' => ['card'],
                    'description' => $this->order->id . ' Payment',
                    'metadata' => ['integration_check' => 'accept_a_payment', 'order_id' => $id]
                ]
            );

            $this->intent = $intent;
        }

        $customerDetail = [
            'email' => $client->email,
            'name' => $request->clientName,
            'line1' => $request->clientName,
            'city' => $request->city,
            'state' => $request->state,
            'country' => $request->country,
        ];

        $this->customerDetail = $customerDetail;

        $view = view('orders.stripe.stripe-payment', $this->data)->render();

        return Reply::dataOnly(['view' => $view, 'intent' => $this->intent]);
    }

    /* This method will be called when payment fails from front end */
    public function paymentFailed($orderId)
    {
        $order = Order::findOrFail($orderId);
        $order->status = 'failed';
        $order->save();

        $errorMessage = null;

        if (request()->gateway == 'Razorpay') {
            $errorMessage = ['code' => request()->errorMessage['code'], 'message' => request()->errorMessage['description']];
        }

        if (request()->gateway == 'Stripe') {
            $errorMessage = ['code' => request()->errorMessage['type'], 'message' => request()->errorMessage['message']];
        }

        /* make new payment entry with status=failed and other details */
        $payment = new Payment();
        $payment->order_id = $order->id;
        $payment->currency_id = $order->currency_id;
        $payment->amount = $order->total;
        $payment->gateway = request()->gateway;
        $payment->paid_on = now();
        $payment->status = 'failed';
        $payment->payment_gateway_response = $errorMessage;
        $payment->save();

        return Reply::error(__('messages.paymentFailed'));
    }

    public function makeInvoice($orderId)
    {
        /* Step1 -  Set order status paid */
        $order = Order::findOrFail($orderId);
        $order->status = 'completed';
        $order->save();

        if (!$order->invoice) {
            /* Step2 - make an invoice related to recently paid order_id */
            // Phase A Task 1: was Invoice::lastInvoiceNumber() + 1 with no
            // $companyId argument or company_id assignment at all - fixed to
            // pass $order->company_id explicitly (the same tenant-scoping gap
            // class Phase 0 fixed in PublicUrlController::estimateAccept())
            // and to allocate+save inside one caller-owned, retry-attempted
            // transaction - see App\Services\DocumentNumberService's class
            // docblock RETRY CONTRACT.
            $invoice = \Illuminate\Support\Facades\DB::transaction(function () use ($orderId, $order) {
                $invoice = new Invoice();
                $invoice->order_id = $orderId;
                $invoice->company_id = $order->company_id;
                $invoice->client_id = $order->client_id;
                $invoice->sub_total = $order->sub_total;
                $invoice->total = $order->total;
                $invoice->currency_id = $order->currency_id;
                $invoice->status = 'paid';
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
                $invoiceItem = InvoiceItems::create(
                    [
                        'invoice_id' => $invoice->id,
                        'item_name' => $item->item_name,
                        'item_summary' => $item->item_summary,
                        'type' => 'item',
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'amount' => $item->amount,
                        'product_id' => $item->product_id,
                        'unit_id' => $item->unit_id,
                        'taxes' => $item->taxes
                    ]
                );

                // Save invoice item image
                if (isset($item->orderItemImage)) {
                    $invoiceItemImage = new InvoiceItemImage();
                    $invoiceItemImage->invoice_item_id = $invoiceItem->id;
                    $invoiceItemImage->external_link = $item->orderItemImage->external_link;
                    $invoiceItemImage->save();
                }

            }
        }
        else {
            $invoice = $order->invoice;
        }

        /* Step3 - make payment of recently created invoice_id */
        $payment = new Payment();
        /** @phpstan-ignore-next-line */
        $payment->invoice_id = $invoice->id;
        $payment->order_id = $orderId;
        $payment->currency_id = $order->currency_id;
        $payment->amount = request()->paymentIntent['amount'] / 100;
        $payment->payload_id = request()->paymentIntent['id'];
        $payment->gateway = 'Stripe';
        $payment->paid_on = now();
        $payment->status = 'complete';
        $payment->save();

        return Reply::success(__('app.order_success'));
    }

    public function changeStatus(Request $request)
    {
        $order = Order::findOrFail($request->orderId);

        if ($request->status == 'completed') {
            // Phase A Task 4 item 2: completeOrderAtomically() sets and
            // saves the order's own status ('completed') as part of its one
            // transaction - the standalone Invoice::where(...)->update(...)
            // that used to run here is now redundant (the method already
            // sets the invoice's status to 'paid' in both the new-invoice
            // and reuse-existing-invoice branches) and has been removed.
            $this->completeOrderAtomically($order, $request, 'completed');
        } else {
            /** @phpstan-ignore-next-line */
            if ($request->status == 'refunded' && $order->invoice && !$order->invoice->credit_note && $order->status == 'completed') {
                $this->createCreditNote($order->invoice);
            }

            $order->status = $request->status;
            $order->save();
        }

        return Reply::success(__('messages.orderStatusChanged'));
    }

    /**
     * Phase A Task 4 item 2 (docs/erp/phase-a/posting-audit.md): replaces the
     * three previously-independent, unwrapped steps
     * (makeOrderInvoice()+makePayment(), called identically from store(),
     * update(), and changeStatus()) with one transaction per completion
     * attempt. The order row is locked FIRST - both the existing-invoice
     * guard and the status write happen under that lock, so two concurrent
     * completion requests for the SAME order can never both create an
     * invoice or both believe no payment exists yet.
     *
     * allocate() participates safely in this transaction (it never owns its
     * own retry boundary - see App\Services\DocumentNumberService's class
     * docblock RETRY CONTRACT); this method's own $attempts argument is what
     * owns the retry boundary for the whole completion, matching the pattern
     * already used for header creation elsewhere in this controller.
     *
     * payments.idempotency_key (Phase A Task 4 migration) makes the
     * automatic payment itself safe against being duplicated even by a
     * caller that (mistakenly, or via a retried transaction) calls this
     * method twice for the same order - a real, database-enforced backstop,
     * not just the row lock.
     */
    private function completeOrderAtomically(Order $order, Request $request, string $newStatus): Invoice
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($order, $request, $newStatus) {
            $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if ($lockedOrder->invoice) {
                /** @phpstan-ignore-next-line */
                $invoice = $lockedOrder->invoice;
                $invoice->status = 'paid';
                $invoice->save();
            } else {
                $userId = UserService::getUserId();

                $invoice = new Invoice();
                $invoice->order_id = $lockedOrder->id;
                $invoice->company_id = $lockedOrder->company_id;
                $invoice->client_id = $lockedOrder->client_id;
                $invoice->project_id = $lockedOrder->project_id;
                $invoice->sub_total = $lockedOrder->sub_total;
                $invoice->discount = $lockedOrder->discount;
                $invoice->discount_type = $lockedOrder->discount_type;
                $invoice->total = $lockedOrder->total;
                $invoice->currency_id = $lockedOrder->currency_id;
                $invoice->status = 'paid';
                $invoice->note = trim_editor($lockedOrder->note);
                $invoice->issue_date = now();
                $invoice->send_status = 1;

                $allocation = app(\App\Services\DocumentNumberService::class)->allocate(
                    $lockedOrder->company_id,
                    \App\Services\DocumentNumberService::TYPE_INVOICE
                );
                $invoice->invoice_number = $allocation->formatted;
                $invoice->due_amount = 0;
                $invoice->hash = md5(microtime());
                $invoice->added_by = user() ? $userId : null;
                $invoice->bank_account_id = $request->bank_account_id;
                $invoice->save();

                // Preserves the pre-existing condition exactly: when the
                // triggering request already carries item_name (the order's
                // own create/update form), invoice items are left to the
                // observer path and this method does not duplicate them.
                if (!request()->item_name) {
                    $orderItems = OrderItems::where('order_id', $lockedOrder->id)->get();

                    foreach ($orderItems as $item) {
                        $invoiceItem = new InvoiceItems();
                        $invoiceItem->invoice_id = $invoice->id;
                        $invoiceItem->item_name = $item->item_name;
                        $invoiceItem->item_summary = $item->item_summary;
                        $invoiceItem->type = 'item';
                        $invoiceItem->quantity = $item->quantity;
                        $invoiceItem->unit_price = $item->unit_price;
                        $invoiceItem->amount = $item->amount;
                        $invoiceItem->taxes = $item->taxes;
                        $invoiceItem->product_id = $item->product_id;
                        $invoiceItem->unit_id = $item->unit_id;
                        $invoiceItem->saveQuietly();

                        if (isset($item->orderItemImage)) {
                            $invoiceItemImage = new InvoiceItemImage();
                            $invoiceItemImage->invoice_item_id = $invoiceItem->id;
                            $invoiceItemImage->external_link = $item->orderItemImage->external_link;
                            $invoiceItemImage->save();
                        }
                    }

                    $notifyUser = User::withoutGlobalScope(ActiveScope::class)->findOrFail($lockedOrder->client_id);
                    \Illuminate\Support\Facades\DB::afterCommit(function () use ($invoice, $notifyUser) {
                        event(new NewInvoiceEvent($invoice, $notifyUser));
                    });
                }
            }

            // The automatic, order-completion-triggered payment - narrow,
            // deterministic idempotency_key (not order_id/gateway alone,
            // which are shared by every other kind of payment this app
            // records) so this specific payment can never be duplicated,
            // per docs/erp/phase-a/posting-audit.md item 2.
            $idempotencyKey = 'order-completion:' . $lockedOrder->id;
            $payment = Payment::where('idempotency_key', $idempotencyKey)->first() ?? new Payment();
            $payment->idempotency_key = $idempotencyKey;
            $payment->project_id = $invoice->project_id;
            $payment->invoice_id = $invoice->id;
            $payment->order_id = $invoice->order_id;
            $payment->gateway = 'Offline';
            $payment->currency_id = $invoice->currency_id;
            $payment->amount = $lockedOrder->total;
            $payment->paid_on = now();
            $payment->status = 'complete';
            $payment->bank_account_id = $invoice->bank_account_id;
            $payment->save();

            if ($lockedOrder->status !== $newStatus) {
                $lockedOrder->status = $newStatus;
                $lockedOrder->save();
            }

            return $invoice;
        }, \App\Services\DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS);
    }

    public function createCreditNote($invoice)
    {

        DB::beginTransaction();

        $clientId = null;

        if ($invoice->client_id) {
            $clientId = $invoice->client_id;
        }
        elseif (!is_null($invoice->project) && $invoice->project->client_id) {
            $clientId = $invoice->project->client_id;
        }

        $creditNote = new CreditNotes();

        // Phase A numbering fix (docs/erp/phase-a/numbering-design.md): this was
        // CreditNotes::count()+1 - a different, even less safe generator than
        // CreditNoteController::store()'s own (a plain row count, not even a
        // MAX-based read), and with no client input to preserve as a manual
        // override, so this call site always uses the safe allocator directly.
        $creditNoteAllocation = app(DocumentNumberService::class)->allocate($invoice->company_id, DocumentNumberService::TYPE_CREDIT_NOTE);

        $creditNote->project_id = ($invoice->project_id) ? $invoice->project_id : null;
        $creditNote->client_id = $clientId;
        $creditNote->cn_number = $creditNoteAllocation->formatted;
        $creditNote->invoice_id = $invoice->id;
        $creditNote->issue_date = now()->format(company()->date_format);
        $creditNote->sub_total = round($invoice->sub_total, 2);
        $creditNote->discount = round($invoice->discount, 2);
        $creditNote->discount_type = $invoice->discount_type;
        $creditNote->total = round($invoice->total, 2);
        $creditNote->adjustment_amount = round(0, 2);
        $creditNote->currency_id = $invoice->currency_id;
        $creditNote->save();

        if ($invoice) {

            $invoice->credit_note = 1;

            if ($invoice->status != 'paid') {
                $amount = round($invoice->total, 2);

                if (round($invoice->total, 2) > round($invoice->total - $invoice->getPaidAmount(), 2)) {
                    // create payment for invoice total
                    if ($invoice->status == 'partial') {
                        $amount = round($invoice->total - $invoice->getPaidAmount(), 2);
                    }

                    $invoice->status = 'paid';
                }
                else {
                    $amount = round($invoice->total, 2);
                    $invoice->status = 'partial';
                    $creditNote->status = 'closed';

                    if (round($invoice->total, 2) == round($invoice->total - $invoice->getPaidAmount(), 2)) {
                        if ($invoice->status == 'partial') {
                            $amount = round($invoice->total - $invoice->getPaidAmount(), 2);
                        }

                        $invoice->status = 'paid';
                    }
                }
            }

            $invoice->save();
        }

        DB::commit();

        foreach ($invoice->items as $key => $item) {
            $creditNoteItem = null;

            if (!is_null($item)) {
                $creditNoteItem = CreditNoteItem::create(
                    [
                        'credit_note_id' => $creditNote->id,
                        'item_name' => $item->item_name,
                        'type' => 'item',
                        'item_summary' => $item->item_summary,
                        'hsn_sac_code' => $item->hsn_sac_code,
                        'sku' => $item->sku,
                        'quantity' => $item->quantity,
                        'unit_price' => round($item->unit_price, 2),
                        'amount' => round($item->amount, 2),
                        'taxes' => $item->taxes,
                    ]
                );
            }

            $invoice_item_image_url = $item->invoiceItemImage ? (!empty($item->invoiceItemImage->external_link) ? $item->invoiceItemImage->external_link : $item->invoiceItemImage->file_url) : null;
            /* Invoice file save here */
            if ($creditNoteItem && $invoice_item_image_url) {
                CreditNoteItemImage::create(
                    [
                        'credit_note_item_id' => $creditNoteItem->id,
                        'external_link' => $invoice_item_image_url,
                    ]
                );
            }
        }

        // Log search
        $this->logSearchEntry($creditNote->id, $creditNote->cn_number, 'creditnotes.show', 'creditNote');

        return Reply::redirect(route('creditnotes.index'), __('messages.recordSaved'));
    }

    public function download($id)
    {
        $this->invoiceSetting = invoice_setting();

        $this->order = Order::with('client', 'unit')->findOrFail($id);

        $userid = UserService::getUserId();

        $this->viewPermission = user()->permission('view_order');
        abort_403(!($this->viewPermission == 'all' || ($this->viewPermission == 'both' && ($this->order->added_by == $userid || $this->order->client_id == $userid)) || ($this->viewPermission == 'owned' && $this->order->client_id == $userid) || ($this->viewPermission == 'added' && $this->order->added_by == $userid)));

        App::setLocale($this->invoiceSetting->locale ?? 'en');
        Carbon::setLocale($this->invoiceSetting->locale ?? 'en');

        $pdfOption = $this->domPdfObjectForDownload($id);
        $pdf = $pdfOption['pdf'];
        $filename = $pdfOption['fileName'];

        return $pdf->download($filename . '.pdf');
    }

    public function domPdfObjectForDownload($id)
    {
        $this->invoiceSetting = invoice_setting();

        $this->order = Order::with('client', 'unit')->findOrFail($id)->withCustomFields();

        $getCustomFieldGroupsWithFields = $this->order->getCustomFieldGroupsWithFields();
        if ($getCustomFieldGroupsWithFields) {
            $this->fields = $getCustomFieldGroupsWithFields->fields;
        }

        App::setLocale($this->invoiceSetting->locale ?? 'en');
        Carbon::setLocale($this->invoiceSetting->locale ?? 'en');

        $this->paidAmount = $this->order->total;

        $this->discount = 0;

        if ($this->order->discount > 0) {
            if ($this->order->discount_type == 'percent') {
                $this->discount = (($this->order->discount / 100) * $this->order->sub_total);
            }
            else {
                $this->discount = $this->order->discount;
            }
        }

        $taxList = array();

        $items = OrderItems::whereNotNull('taxes')->where('order_id', $this->order->id)->get();

        foreach ($items as $item) {

            foreach (json_decode($item->taxes) as $tax) {
                $this->tax = OrderItems::taxbyid($tax)->first();

                if (!isset($taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'])) {

                    $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = $item->amount * ($this->tax->rate_percent / 100);
                }
                else {
                    $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] = $taxList[$this->tax->tax_name . ': ' . $this->tax->rate_percent . '%'] + ($item->amount * ($this->tax->rate_percent / 100));
                }
            }
        }

        $this->taxes = $taxList;

        $this->settings = company();

        $this->invoiceSetting = invoice_setting();

        $pdf = app('dompdf.wrapper');
        // $pdf->loadView('orders.pdf.' . $this->invoiceSetting->template, $this->data);
        $customCss = '<style>
                * { text-transform: none !important; }
            </style>';

        $html = $customCss . view('orders.pdf.' . $this->invoiceSetting->template, $this->data)->render();
        $pdf->loadHTML(pdfFixArabic($html));
        $filename = $this->order->order_number;

        return [
            'pdf' => $pdf,
            'fileName' => $filename
        ];
    }

    public function getclients($id)
    {
        $client_data = Product::where('unit_id', $id)->get();
        $unitId = UnitType::where('id', $id)->first();

        return Reply::dataOnly(['status' => 'success', 'data' => $client_data, 'type' => $unitId]);
    }

}
