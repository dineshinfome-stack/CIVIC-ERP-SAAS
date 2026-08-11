<?php

namespace App\Traits;

use App\Exceptions\GatewayPaymentConflictException;
use App\Models\Payment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

trait MakePaymentTrait
{

    /**
     * The only status transitions this trait will apply to an EXISTING
     * payment row, keyed by the row's current status. Self-transitions
     * (a status reaffirming itself - the exact-replay case) are always
     * included. 'failed' -> 'complete' is allowed (a delayed/late
     * authoritative confirmation arriving after an earlier timeout/failure
     * is a normal async-gateway occurrence - forward progress, not
     * regression). 'complete' is terminal: once a payment is confirmed
     * complete, no further callback may move it back to 'pending' or
     * 'failed' - that would be a regression and is always a conflict (see
     * detectGatewayPaymentConflicts()), never applied silently.
     */
    private const ALLOWED_STATUS_TRANSITIONS = [
        'pending' => ['pending', 'complete', 'failed'],
        'failed' => ['failed', 'complete'],
        'complete' => ['complete'],
    ];

    /**
     * makePayment to generate payment of invoice.
     *
     * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md), item 11: this
     * single trait method is the shared find-or-update entry point behind
     * every gateway callback (Stripe, PayPal, Square, Razorpay, Paystack,
     * Mollie, Flutterwave, Authorize.Net, Payfast) and the automatic
     * recurring-invoice Payfast payment - fixing it here covers all of them.
     *
     * Corrections:
     *
     * 1. Company scoping bug: the previous lookup built
     *    `->where('transaction_id', $id)->orWhere('event_id', $id)` directly
     *    on `Payment::query()`. Payment's CompanyScope (via HasCompany) adds
     *    its own `company_id = ?` clause to the SAME top-level where list at
     *    query-build time, before these calls run - so the resulting SQL was
     *    `WHERE company_id = ? AND transaction_id = ? OR event_id = ?`,
     *    which (AND binding tighter than OR) left the `event_id` branch
     *    completely unscoped and able to match another company's payment.
     *    Grouping both branches inside one `where(function () {...})`
     *    closure forces `WHERE company_id = ? AND (transaction_id = ? OR
     *    event_id = ?)`, matching CompanyScope's actual intent.
     *
     * 2. Concurrent-callback safety: `payments.(transaction_id, company_id)`
     *    and `payments.(event_id, company_id)` already carry real,
     *    company-scoped unique constraints (added in
     *    2022_09_01_000000_add_company_id_in_all_table.php, predating this
     *    engagement) - so two genuinely concurrent deliveries of the same
     *    gateway callback can each pass the lookup above (neither sees the
     *    other's uncommitted row) and then race on insert; one wins, the
     *    other previously surfaced an unhandled QueryException instead of a
     *    clean response. Catching that specific duplicate-key violation and
     *    resolving to the row the concurrent request just committed gives a
     *    retried webhook delivery a normal response instead of a 500.
     *
     * 3. Task 5 remediation, item 4 - gateway replay conflict detection: a
     *    transaction_id/event_id match against an EXISTING payment used to
     *    be treated as an unconditional "update in place," trusting every
     *    incoming field (amount, currency, invoice association, status)
     *    unconditionally - including a regression from 'complete' back to
     *    'failed'/'pending'. Before writing anything, the existing row's
     *    material/immutable fields (company, gateway, invoice/order
     *    association, currency, amount) and its status transition are now
     *    compared against the incoming callback. An EXACT replay (nothing
     *    material differs, and the status transition - including a
     *    self-transition - is allowed) updates the same row and returns it,
     *    same as before. A CONFLICTING replay (something material differs,
     *    or the status transition is disallowed, e.g. 'complete' ->
     *    'failed') never modifies the existing row and never creates a new
     *    one - it is logged as a security-relevant event and
     *    GatewayPaymentConflictException is thrown, caught globally by
     *    App\Exceptions\Handler and converted into a safe, generic failure
     *    response (not each of the ~9 gateway controllers individually -
     *    they all share this one code path). This app's Payment model has
     *    no "direction"/payment-type column to compare - N/A here.
     *
     * @param string|null $gateway
     * @param int|float $amount
     * @param Invoice|Collection $invoice
     * @param array|int|string $transactionId This can be single transaction id or array of transaction ids
     * @param string $status (default: 'pending')
     * @return Payment $payment
     */
    public function makePayment($gateway, $amount, $invoice, $transactionId, $status = 'pending')
    {
        $lookup = function () use ($transactionId) {
            return Payment::query()
                ->where(function ($query) use ($transactionId) {
                    if (is_array($transactionId)) {
                        $query->whereIn('transaction_id', $transactionId)->orWhereIn('event_id', $transactionId);
                    }
                    else {
                        $query->where('transaction_id', $transactionId)->orWhere('event_id', $transactionId);
                    }
                })
                ->latest()
                ->first();
        };

        $existing = $lookup();

        if ($existing && !empty($transactionId)) {
            $this->guardAgainstGatewayPaymentConflict($existing, $gateway, $invoice, $amount, $status, $transactionId);
            $payment = $existing;
        }
        else {
            $payment = new Payment();
        }

        $payment->project_id = $invoice->project_id;
        $payment->invoice_id = $invoice->id;
        $payment->order_id = $invoice->order_id;
        $payment->gateway = $gateway;
        // If transactionId is array, then use the first one as transaction id
        $payment->transaction_id = is_array($transactionId) ? ($transactionId[0] ?? null) : $transactionId;
        $payment->event_id = is_array($transactionId) ? ($transactionId[0] ?? null) : $transactionId;
        $payment->currency_id = $invoice->currency_id;
        $payment->amount = $amount;
        $payment->paid_on = now();
        $payment->status = $status;

        try {
            $payment->save();
        } catch (QueryException $e) {
            if (!$payment->exists && $this->isPaymentDuplicateKeyViolation($e)) {
                $raced = $lookup();

                if ($raced) {
                    // A concurrent delivery won the race and committed
                    // first - apply the exact same conflict check against
                    // its final state before resolving to it, never a
                    // blind return.
                    $this->guardAgainstGatewayPaymentConflict($raced, $gateway, $invoice, $amount, $status, $transactionId);

                    return $raced;
                }
            }

            throw $e;
        }

        return $payment;
    }

    /**
     * @param array|int|string $transactionId
     */
    private function guardAgainstGatewayPaymentConflict(Payment $existing, $gateway, $invoice, $amount, string $status, $transactionId): void
    {
        $conflicts = $this->detectGatewayPaymentConflicts($existing, $gateway, $invoice, $amount, $status);

        if (empty($conflicts)) {
            return;
        }

        $identifier = is_array($transactionId) ? ($transactionId[0] ?? '') : (string) $transactionId;

        Log::warning('SECURITY: gateway payment replay conflict detected - existing payment left unmodified, no new payment created', [
            'payment_id' => $existing->id,
            'company_id' => $existing->company_id,
            'gateway' => $gateway,
            'transaction_or_event_id' => $identifier,
            'conflicts' => $conflicts,
        ]);

        throw new GatewayPaymentConflictException((string) $gateway, $identifier, $conflicts);
    }

    /**
     * @return string[] Human-readable descriptions of every material
     *   mismatch found - empty means an exact replay (safe to update
     *   in place).
     */
    private function detectGatewayPaymentConflicts(Payment $existing, $gateway, $invoice, $amount, string $status): array
    {
        $conflicts = [];

        $currentCompany = company();

        if ($currentCompany && (int) $existing->company_id !== (int) $currentCompany->id) {
            $conflicts[] = 'company mismatch';
        }

        if ((string) $existing->gateway !== (string) $gateway) {
            $conflicts[] = 'gateway mismatch';
        }

        if ((int) $existing->invoice_id !== (int) $invoice->id) {
            $conflicts[] = 'invoice/order association mismatch';
        }

        if ((int) $existing->currency_id !== (int) $invoice->currency_id) {
            $conflicts[] = 'currency mismatch';
        }

        if (abs(round((float) $existing->amount, 2) - round((float) $amount, 2)) > 0.01) {
            $conflicts[] = 'amount mismatch';
        }

        $allowedNextStatuses = self::ALLOWED_STATUS_TRANSITIONS[$existing->status] ?? [$existing->status];

        if (!in_array($status, $allowedNextStatuses, true)) {
            $conflicts[] = "disallowed status transition ({$existing->status} -> {$status})";
        }

        return $conflicts;
    }

    private function isPaymentDuplicateKeyViolation(QueryException $e): bool
    {
        return $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    public function getWebhook()
    {
        return response()->json(['message' => 'This URL should not be accessed directly. Only POST requests are allowed.']);
    }

}
