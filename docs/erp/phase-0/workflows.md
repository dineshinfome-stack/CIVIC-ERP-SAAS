# Phase 0 — Business Workflows

Traced from HTTP request to final database state, from direct code reading (see `code-map.md` for source citations — file:line references are not repeated exhaustively here to keep this document scannable; consult `code-map.md`/agent research for exact locations).

## 1. Product creation/update

- **Route/controller**: `ProductController` (core `account/products` prefix, `auth` middleware).
- **Models written**: `products` row only (no line items).
- **Transaction boundary**: single-model save, not applicable.
- **Events/observers**: `ProductObserver` (company_id/added_by stamping).
- **Tax**: `taxes` (JSON array of Tax IDs) stored, not computed at this stage.
- **Editable after creation**: yes, freely, no lock/version concept.
- **Idempotent**: no explicit idempotency key; standard form POST.

## 2. Sales order creation / update

- **Route/controller**: `OrderController::store()`/`update()`.
- **Number generation**: `Order::lastOrderNumber()+1` computed for display, **client-trusted verbatim on POST** (`order_number` taken directly from request). No DB unique index.
- **Models written**: `orders` header (controller); `order_items` lines (via `OrderObserver::created()`, reading raw request arrays a second time, **outside any transaction**).
- **Transaction boundary**: none around header+lines.
- **Tax**: totals (`sub_total`/`discount`/`total`) trusted from client POST, not server-recalculated.
- **Financial impact**: none directly at creation (no invoice/payment yet) unless `status=completed` is set at creation time — see workflow 3.
- **Editable after creation**: yes; `update()` re-derives items from request the same way.
- **Idempotent**: no.

## 3. Sales order status transition (esp. → `completed`/`refunded`)

- **Route/controller**: `OrderController::changeStatus()`.
- **Confirmed cascade on → `completed`** (traced in actual code, not assumed):
  1. `makeOrderInvoice($order, $request)` — builds an `Invoice` (`status='paid'`, `due_amount=0`), assigns `invoice_number = Invoice::lastInvoiceNumber()+1` (no company filter passed), loops `OrderItems` → creates matching `InvoiceItems` one by one.
  2. `makePayment($order->total, $invoice, 'complete')` — creates a `Payment` row directly.
  3. Also, `changeStatus()` itself does `Invoice::where('order_id',...)->update(['status'=>'paid'])`.
  - **A second, independent reimplementation of this same cascade exists** (`makeInvoice()`, Stripe flow, and `app/Traits/MakeOrderInvoiceTrait.php`) — two code paths can produce a company's invoice/payment from an order, with separately-computed invoice numbers.
- **Confirmed on → `refunded`**: calls `createCreditNote($order->invoice)`.
  - `DB::beginTransaction()` → creates `CreditNotes` header + mutates/saves related `Invoice` status → `DB::commit()` → **then** loops `CreditNoteItem::create()` **after commit** (not inside the transaction).
- **Inventory impact**: **none** in this flow — no `PurchaseStockAdjustment` write anywhere in `OrderController.php`.
- **Failure behavior**: a failure inside the post-commit `CreditNoteItem` loop leaves a committed, item-less credit note and an already-mutated invoice status — **partial processing occurs and is not rolled back**.
- **Idempotent**: no — re-triggering `completed` when an invoice already exists is guarded by an `if` check in some call sites (`update()`, line ~479) but not uniformly; not independently re-verified for every transition path in this pass.
- **Cancellation**: `canceled` status is a plain status-column update; no reversal of any prior `completed`-triggered invoice/payment was observed.

## 4. Sales order → invoice conversion

Covered above (workflow 3) — conversion is not a separate user action distinct from the `completed` status transition; there is no dedicated "convert to invoice" endpoint independent of `changeStatus()`/`store()`/`update()` reaching `completed`.

## 5. Invoice creation

- **Route/controller**: `InvoiceController::store()`.
- **Number generation**: `Invoice::lastInvoiceNumber()+1` computed for display on GET; **client-trusted verbatim on POST** (`invoice_number = $request->invoice_number`). DB has a real `unique(invoice_number, company_id)` constraint — a same-company race throws a DB error rather than silently duplicating.
- **Models written**: `invoices` header (controller, no transaction); `invoice_items` (via `InvoiceObserver::created()`, outside any transaction, after the header is already saved).
- **Tax**: computed at **display/PDF time**, not at save time, and independently re-implemented 5+ times across the codebase (`InvoiceController.php` x3, `HomeController.php`, `CreditNoteController.php`). Totals trusted from client POST at save time.
- **Financial impact**: sets `due_amount`, `status` (`unpaid` default).
- **Failure behavior**: header save succeeds even if item creation subsequently fails (separate, unguarded operation in the observer).
- **Editable after issue**: yes (`update()` follows the same client-trusted-number, no-transaction pattern).
- **Idempotent**: no.

## 6. Invoice payment

- **Route/controller**: `InvoiceController::storeOfflinePayment()` / `approveOfflineInvoice()`, or automatic via order completion (workflow 3), or online-gateway callback flows (not traced in this pass beyond the offline path).
- **Models written**: `payments` row; `invoices.status`/`due_amount` recomputed.
- **Authoritative recompute logic**: lives in `PaymentObserver::created()` — recomputes `due_amount`, sets `status` to `partial`/`paid`, saves the invoice, and (separately) writes `BankTransaction`/`BankAccount` balance rows — **all as individual `->save()` calls with no explicit `DB::transaction()`** wrapping the Payment insert + Invoice update + BankTransaction write as one atomic unit.
- **Offline flow specifically**: `storeOfflinePayment()` creates `Payment(status='pending')` then separately sets `invoice.status='pending-confirmation'` — two separate saves, no transaction; `approveOfflineInvoice()` similarly does two separate saves to move both to `complete`/paid.
- **Failure behavior**: a failure between the Payment save and the Invoice/BankTransaction saves in `PaymentObserver` would leave a Payment row recorded but the invoice status/bank balance not reflecting it (or vice versa, depending on exactly where the failure occurs) — not verified against a forced-failure test in this pass, but the absence of a transaction boundary makes this a structurally real risk, not just a theoretical one.
- **Idempotent**: not verified — no idempotency key/dedupe check was found on Payment creation.

## 7. Invoice → credit note

- **Route/controller**: `CreditNoteController::store()`.
- **Number generation**: `CreditNotes::count()+1` for display; **no DB unique index** on `cn_number` at all (unlike invoice_number).
- **Transaction boundary**: `DB::beginTransaction()` at header-create, `DB::commit()` **before** the `CreditNoteItem::create()` loop — confirmed partial-write risk (same pattern as `OrderController::createCreditNote()`).
- **Confirmed side effect**: `CreditNoteObserver::created()` auto-creates a `Payment` (gateway `'Credit Note'`, `status='complete'`) if the linked invoice's status is `partial` — again as an observer side effect, not in the same transaction as the credit note insert.
- **Failure behavior**: mid-item-loop failure → committed header + mutated invoice status + no items. Reachable, not just theoretical (any bad line-item data, a file-upload exception on an item image, etc. would trigger it).
- **Tax/HSN**: preserved on `credit_note_items.taxes`/`.hsn_sac_code` (copied from request at item-creation time), same live-lookup-at-render-time model as invoices.
- **Idempotent**: no.

## 8. Purchase order creation

- **Route/controller**: `PurchaseOrderController::store()`.
- **Number generation**: `PurchaseOrder::max('purchase_order_number')+1` for display; client-trusted on POST. No DB unique index.
- **Models written**: `purchase_orders` header (controller); `purchase_items` + `purchase_item_taxes` (via `PurchaseOrderObserver::created()`, reading raw request arrays independently of controller validation, **no transaction**).
- **Delivery-triggered inventory bump**: if `delivery_status='delivered'` at creation or update, the observer directly upserts `PurchaseStockAdjustment` by `product_id` (not scoped by a specific inventory header — `inventory_id` stays null on these ad-hoc rows) — a **separate, parallel mechanism** from the dedicated Inventory Adjustment workflow (13/14 below).
- **Idempotent**: no.

## 9. Purchase order status changes

- `purchase_status` (`draft`/`open`/`issued`/`accepted`/`rejected`/`canceled`/`closed`), `billed_status` (`billed`/`unbilled`), `delivery_status` (`delivered`/`delivery_failed`/`in_transaction`/`not_started`) are three independent enum columns, each updatable via `update()`. No formal state-machine/transition-guard logic was found beyond the delivery-triggered inventory bump (workflow 8) and the bill-linkage flip (workflow 10) — transitions are largely free-form column updates.

## 10. Purchase order → purchase bill

- **No dedicated "convert" endpoint.** A Bill is created independently via `PurchaseBillController::store()`, which stores `purchase_order_id` from the request and writes **only the bill header** — no transaction, no owned line items.
- **Tie-back**: `PurchaseBillObserver::created()` sets the linked `PurchaseOrder.billed_status='billed'` if `purchase_order_id` was submitted.
- **Tax/lines**: the Bill has no owned tax/line data — every display/PDF path re-derives from the **linked PO's live `PurchaseItem`/`purchase_item_taxes`** at render time. Editing the PO's items after billing would silently change the Bill's displayed figures (no snapshot).
- **`PurchaseBillItem` entity/table**: entity class exists in code but **the table does not exist in the live schema** and the class has no usages — dead/vestigial.

## 11. Vendor payment

- Not traced to the same depth as other flows in this pass (no dedicated agent focus beyond confirming `PurchaseVendorPayment` exists and is `HasCompany`-scoped, and that a `PurchasePaymentBill` join table exists). **Flagged as not fully investigated** — a Phase 1 (or later Phase 0 iteration) task if vendor-payment specifics become load-bearing for GST/ITC work.

## 12. Vendor credit

- **Route/controller**: `VendorCreditController::store()` — header only (vendor, `credit_note_no`, dates, totals, `bill_id`).
- **Number generation**: `PurchaseVendorCredit::max('credit_note_no')+1` for display. **The displayed number is actually `id`-based** (`getVendorCreditNumberAttribute()`), a **different sequence** from the suggested-next-number logic — confirmed inconsistency.
- **Line items**: `PurchaseVendorCreditObserver::created()` loops request arrays, creates `PurchaseVendorItem` rows with a **loose JSON-string `taxes` column** (not the normalized pivot used by PO/Bill) — no transaction.
- **Confirmed side effect at creation**: if `billId` present, sets the referenced `PurchaseBill.credit_note=1`.
- **Actual "application" of a credit against a bill is a separate, later action**: `applyBillCredit()` iterates target invoices/bills, creates a `PurchasePaymentBill` (`gateway='Credit Note'`) per iteration, updates bill status/due_amount — **no transaction around the loop**; a mid-loop failure leaves earlier iterations applied and later ones not.
- **Inventory/ledger impact**: **none** — no `PurchaseStockAdjustment` write, no vendor-balance ledger row, anywhere in the create/update/apply flow.
- **Tenant isolation**: see `tenant-isolation-audit.md` C1 — `purchase_vendor_items` has no `company_id`.

## 13/14. Inventory adjustment — quantity / value

- **Route/controller**: `PurchaseInventoryController::store()` — **the only create/update flow in the Purchase module confirmed to use an explicit `DB::beginTransaction()`/`DB::commit()`** around the header (`purchase_inventory_adjustment`) + line (`purchase_stock_adjustments`) writes.
- **No explicit rollback on exception**: no `try/catch` + `DB::rollBack()` was found — an exception after `beginTransaction()` (e.g. a `findOrFail()` throwing) is not explicitly rolled back in application code (Laravel's request-teardown behavior for an uncaught fatal exception provides some protection, but there is no deliberate safety net).
- **Quantity vs. value distinguished by `type` enum** on `purchase_stock_adjustments`, with the inactive pair of fields (quantity fields vs. value fields) simply left null/0 depending on type — confirmed via schema, not just the model.
- **Status flip**: `changeStatus()` bulk-updates `PurchaseStockAdjustment.status` between `draft`/`converted` and the parent header's status, also inside its own `DB::beginTransaction()`/`commit()`.
- **Note**: this is a genuinely different, structurally separate write path from the ad-hoc PO-delivery-triggered bump (workflow 8) — both mutate `purchase_stock_adjustments`, with different invariants (this path always sets `inventory_id`; the ad-hoc path leaves it null).

## 15. Cancellation and deletion behavior

- **Invoice**: `InvoiceController::destroy()` — the "only last record deletable" position guard is **present in code but commented out**, so currently any invoice can be hard-deleted regardless of position, inconsistent with Credit Note's enforcement (below). No `deleted_at` column exists on `invoices` — deletion is a hard delete.
- **Credit Note**: `destroy()` **enforces "only the most recently created credit note is deletable"** (`CreditNotes::orderBy('id','desc')->first()` compared to target id) — and `credit_notes` **is** soft-deletable (`deleted_at` present), so "deletion" here is a soft delete guarded by a position check, structurally different from Invoice's unguarded hard delete.
- **Order**: cancellation (`status='canceled'`) is a plain status update; no reversal of any prior side effects (e.g., if an order had already reached `completed` and generated an invoice/payment before being reconsidered, no automatic un-invoicing/un-payment occurs on cancellation — cancellation from `completed` was not observed as a normal transition path, but nothing in the code structurally prevents attempting it).
- **Purchase Order/Bill/Vendor Credit**: no dedicated destroy-guard logic was found beyond the standard controller CRUD; not independently deletion-tested in this pass.

## Sequence diagram — Order completion cascade (workflow 3, the most consequential undocumented cascade found in this audit)

```mermaid
sequenceDiagram
    participant U as Staff User
    participant OC as OrderController
    participant O as Order
    participant I as Invoice (new)
    participant II as InvoiceItems
    participant P as Payment (new)

    U->>OC: changeStatus(order, 'completed')
    OC->>OC: makeOrderInvoice(order, request)
    OC->>I: create (status=paid, due_amount=0,<br/>invoice_number = lastInvoiceNumber()+1, no company filter)
    loop each OrderItems row
        OC->>II: create (copied from OrderItems)
    end
    OC->>OC: makePayment(order.total, invoice, 'complete')
    OC->>P: create (Payment row)
    OC->>I: update status='paid' (redundant with create above)
    Note over OC,P: No DB transaction wraps this entire cascade.<br/>A second, independent reimplementation of this<br/>same cascade exists (makeInvoice() / MakeOrderInvoiceTrait).
```

## Sequence diagram — Credit note creation (workflow 7, confirmed partial-write risk)

```mermaid
sequenceDiagram
    participant U as Staff User
    participant CC as CreditNoteController
    participant CN as CreditNotes (header)
    participant INV as Invoice
    participant CNI as CreditNoteItem

    U->>CC: store(request)
    CC->>CC: DB::beginTransaction()
    CC->>CN: create header (cn_number = client-trusted request value)
    CC->>INV: update status / credit_note flag
    CC->>CC: DB::commit()
    Note over CC,CNI: Items are created AFTER commit -<br/>a failure here leaves a committed,<br/>item-less credit note.
    loop each item in request
        CC->>CNI: create
    end
```
