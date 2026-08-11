<?php

namespace App\Services;

use App\Exceptions\InvalidSequenceStateException;
use App\Helper\NumberFormat;
use App\Models\DocumentSequence;
use App\Models\InvoiceSetting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Purchase\Entities\PurchaseSetting;

/**
 * Centralized, row-locked, company-scoped document-number allocator.
 * See docs/erp/phase-a/numbering-design.md for the full design rationale.
 *
 * Usage: call allocate() from INSIDE the same DB transaction that creates the
 * document (Laravel transactions nest via savepoints, so this composes with a
 * caller's own DB::transaction() correctly). Never call it standalone and hold
 * the result across a request boundary - the number must be consumed by the
 * document INSERT in the same transaction it was allocated in.
 *
 * RETRY CONTRACT (Phase A Task 0 - confirmed against Laravel's own framework
 * source, vendor/laravel/framework/.../Concerns/ManagesTransactions.php):
 * this service does NOT retry on deadlock itself, and callers must not assume
 * it does. Laravel's ManagesTransactions::handleTransactionException()
 * explicitly special-cases a deadlock/lock-timeout caught while
 * $this->transactions > 1 (i.e. this method is running nested inside a
 * caller's own DB::transaction(), which is the normal, required way to call
 * it): it does NOT roll back to a savepoint - it CAN'T, because MySQL's own
 * deadlock recovery already rolled back the entire physical transaction, not
 * just the innermost savepoint - so it throws a distinct
 * Illuminate\Database\DeadlockException (a bare PDOException, NOT a
 * QueryException) specifically to force the failure "all the way out" to
 * whoever owns the outermost transaction. A catch(QueryException) here cannot
 * catch that, by design - an earlier version of this class tried exactly
 * that (a bounded retry loop wrapping its own DB::transaction() call) and it
 * looked correct and passed a real multi-process concurrency test, but that
 * test only proved the STANDALONE case (allocate() as the outermost
 * transaction). A second real multi-process test
 * (tests/Feature/DocumentNumberServiceNestedTransactionTest.php) built
 * specifically to exercise the NESTED case - the one every real call site
 * actually uses - combined with reading the framework source above, confirmed
 * the old retry loop was silently inert under nesting: a deadlock there
 * skipped the retry entirely and blew up the whole outer transaction on the
 * first attempt.
 *
 * The fix: retry is the OUTER transaction owner's responsibility, using
 * Laravel's own native retry parameter, e.g.
 * `DB::transaction($closure, DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS)`.
 * When a DeadlockException (or a duplicate-key QueryException that escaped
 * lockSequenceRow()'s own in-transaction recovery below) reaches the
 * outermost transaction(), $this->transactions is back down to a level where
 * Laravel's normal path applies: a real rollback, then - only because the
 * caller opted in via its own $attempts argument - a fresh retry that
 * re-executes the ENTIRE outer closure (this allocation included) from
 * scratch. This is exactly "the outer posting workflow owns the transaction
 * and retry boundary" - and it is why every closure passed to
 * DB::transaction() that (directly or via this service) can retry must
 * contain no email, notification, event, job dispatch, file write, or
 * payment-gateway call - a retried attempt re-runs the whole closure, so any
 * such effect could fire more than once. Put those after the transaction
 * returns, matching the existing OrderController::store() pattern.
 *
 * Duplicate-key contention (SQLSTATE 23000/1062) is unaffected by any of the
 * above and still needs no caller-level retry: unlike a deadlock, MySQL does
 * not invalidate the whole transaction for a unique-constraint violation, so
 * lockSequenceRow()'s immediate re-select+lock (still inside the same,
 * still-valid transaction/savepoint) resolves it in place - see that method.
 */
class DocumentNumberService
{
    public const TYPE_INVOICE = 'invoice';
    public const TYPE_CREDIT_NOTE = 'credit_note';
    public const TYPE_SALES_ORDER = 'sales_order';
    public const TYPE_PURCHASE_ORDER = 'purchase_order';
    public const TYPE_PURCHASE_BILL = 'purchase_bill';
    public const TYPE_VENDOR_CREDIT = 'vendor_credit';
    public const TYPE_ESTIMATE = 'estimate';

    /**
     * The retry-attempt count callers should pass as the second argument to
     * their OWN DB::transaction($closure, $attempts) call when that closure
     * allocates a document number - see the class docblock's RETRY CONTRACT.
     * Laravel's own transaction() only retries when
     * causedByConcurrencyError($e) matches (deadlock / lock-wait-timeout
     * message patterns - vendor/laravel/framework/.../ConcurrencyErrorDetector.php),
     * so a non-retryable exception (validation failure, InvalidSequenceStateException,
     * an unrelated QueryException, etc.) still executes once and fails
     * immediately, exactly as required - this constant does not weaken that.
     */
    public const RECOMMENDED_RETRY_ATTEMPTS = 5;

    private const DEFAULT_SERIES = 'default';

    /**
     * Where each document type's historical maximum lives, so a lazily-created
     * sequence row (a company/type combo not pre-seeded by the Step 5
     * migration) never starts below a number that already exists for real.
     */
    private const LEGACY_SOURCES = [
        self::TYPE_INVOICE => ['table' => 'invoices', 'column' => 'original_invoice_number'],
        self::TYPE_CREDIT_NOTE => ['table' => 'credit_notes', 'column' => 'original_credit_note_number'],
        self::TYPE_SALES_ORDER => ['table' => 'orders', 'column' => 'original_order_number'],
        self::TYPE_PURCHASE_ORDER => ['table' => 'purchase_orders', 'column' => 'purchase_order_number'],
        self::TYPE_PURCHASE_BILL => ['table' => 'purchase_bills', 'column' => 'purchase_bill_number'],
        self::TYPE_VENDOR_CREDIT => ['table' => 'purchase_vendor_credits', 'column' => 'credit_note_no'],
        // Phase A.1: estimates has no soft-delete (no deleted_at column, confirmed
        // live via SHOW COLUMNS) - EstimateController::destroy() hard-deletes. This
        // raw DB::table() query does not need a withTrashed()-style concern the way
        // credit_notes' own legacy source does; a hard-deleted row is simply gone,
        // and since this MAX() only ever moves forward (never re-derived downward),
        // a deleted row's number is never reissued regardless.
        self::TYPE_ESTIMATE => ['table' => 'estimates', 'column' => 'original_estimate_number'],
    ];

    public function allocate(int $companyId, string $documentType, string $series = self::DEFAULT_SERIES): DocumentNumberAllocation
    {
        $this->assertKnownDocumentType($documentType);

        // Deliberately a single attempt with no internal catch/retry - see the
        // class docblock's RETRY CONTRACT. This DB::transaction() call is safe
        // to nest (Laravel turns it into a harmless SAVEPOINT when a caller's
        // own transaction is already open, which is the required usage
        // pattern) but must not itself decide whether a deadlock gets retried;
        // that decision belongs to whichever DB::transaction() call is
        // outermost.
        return DB::transaction(function () use ($companyId, $documentType, $series) {
            $sequence = $this->lockSequenceRow($companyId, $documentType, $series);

            $number = (int) $sequence->next_number;

            if ($number < 1) {
                throw new InvalidSequenceStateException($documentType, $companyId, $number);
            }

            $sequence->next_number = $number + 1;
            $sequence->save();

            return new DocumentNumberAllocation($number, $this->format($companyId, $documentType, $number));
        });
    }

    private function lockSequenceRow(int $companyId, string $documentType, string $series): DocumentSequence
    {
        $sequence = DocumentSequence::withoutGlobalScopes()
            ->where(['company_id' => $companyId, 'document_type' => $documentType, 'series' => $series])
            ->lockForUpdate()
            ->first();

        if ($sequence) {
            return $sequence;
        }

        // MySQL has no single-statement "upsert and lock" primitive Laravel
        // exposes cleanly, so: attempt a unique-key insert. If a concurrent
        // request beat us to it, MySQL's unique index converts that into a
        // duplicate-key error; by the time InnoDB reports that conflict, the
        // competing row is guaranteed already committed and visible, so an
        // immediate re-select+lock (still inside this same, still-valid
        // transaction) resolves it with no retry needed. A genuine deadlock
        // (see class docblock above) is a different failure mode - it kills
        // this entire transaction, so it can't be handled here; it propagates
        // up to allocate()'s bounded retry loop instead.
        try {
            return DocumentSequence::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'document_type' => $documentType,
                'series' => $series,
                'next_number' => $this->resolveInitialNextNumber($companyId, $documentType),
            ]);
        } catch (QueryException $e) {
            if (!$this->isDuplicateKeyViolation($e)) {
                throw $e;
            }

            return DocumentSequence::withoutGlobalScopes()
                ->where(['company_id' => $companyId, 'document_type' => $documentType, 'series' => $series])
                ->lockForUpdate()
                ->firstOrFail();
        }
    }

    private function resolveInitialNextNumber(int $companyId, string $documentType): int
    {
        $source = self::LEGACY_SOURCES[$documentType] ?? null;

        if ($source === null) {
            return 1;
        }

        // Deliberately a raw DB::table query, not an Eloquent model - this must
        // include soft-deleted rows (credit_notes has SoftDeletes), since a
        // soft-deleted document's number still physically exists in the table
        // and a fresh sequence must never allocate a number that collides with
        // it. Non-numeric legacy values are excluded from the MAX() rather than
        // trusted, since some legacy columns (see numbering-audit.md) can end
        // up non-numeric or empty via edge cases in the pre-Phase-A generators.
        $max = DB::table($source['table'])
            ->where('company_id', $companyId)
            ->whereRaw("`{$source['column']}` REGEXP '^[0-9]+$'")
            ->max(DB::raw("CAST(`{$source['column']}` AS UNSIGNED)"));

        return $max !== null ? ((int) $max) + 1 : 1;
    }

    private function format(int $companyId, string $documentType, int $number): string
    {
        switch ($documentType) {
            case self::TYPE_INVOICE:
                return NumberFormat::invoice((string) $number, $this->invoiceSettingFor($companyId));
            case self::TYPE_CREDIT_NOTE:
                return NumberFormat::creditNote((string) $number, $this->invoiceSettingFor($companyId));
            case self::TYPE_SALES_ORDER:
                return NumberFormat::order((string) $number, $this->invoiceSettingFor($companyId));
            case self::TYPE_PURCHASE_ORDER:
                return $this->formatPurchase($number, $this->purchaseSettingFor($companyId), 'purchase_order_prefix', 'purchase_order_number_separator', 'purchase_order_number_digit');
            case self::TYPE_PURCHASE_BILL:
                return $this->formatPurchase($number, $this->purchaseSettingFor($companyId), 'bill_prefix', 'bill_number_separator', 'bill_number_digit');
            case self::TYPE_VENDOR_CREDIT:
                // Note the "seprator" spelling: matches the real, existing
                // purchase_settings.vendor_credit_number_seprator column - not a
                // typo introduced here, preserving the existing schema as-is.
                return $this->formatPurchase($number, $this->purchaseSettingFor($companyId), 'vendor_credit_prefix', 'vendor_credit_number_seprator', 'vendor_credit_number_digit');
            case self::TYPE_ESTIMATE:
                return NumberFormat::estimate((string) $number, $this->invoiceSettingFor($companyId));
        }

        // Unreachable given assertKnownDocumentType() runs first in allocate(),
        // kept only so this method has no silent fallthrough.
        throw new InvalidArgumentException("No formatter registered for document type [{$documentType}].");
    }

    private function formatPurchase(int $number, PurchaseSetting $setting, string $prefixField, string $separatorField, string $digitField): string
    {
        $numberString = (string) $number;
        $digits = (int) $setting->{$digitField};
        $padded = strlen($numberString) < $digits ? str_pad($numberString, $digits, '0', STR_PAD_LEFT) : $numberString;

        return $setting->{$prefixField} . $setting->{$separatorField} . $padded;
    }

    private function invoiceSettingFor(int $companyId): InvoiceSetting
    {
        $setting = InvoiceSetting::withoutGlobalScopes()->where('company_id', $companyId)->first();

        if (!$setting) {
            throw new InvalidArgumentException("No invoice_settings row exists for company_id={$companyId}.");
        }

        return $setting;
    }

    private function purchaseSettingFor(int $companyId): PurchaseSetting
    {
        $setting = PurchaseSetting::withoutGlobalScopes()->where('company_id', $companyId)->first();

        if (!$setting) {
            throw new InvalidArgumentException("No purchase_settings row exists for company_id={$companyId}.");
        }

        return $setting;
    }

    private function assertKnownDocumentType(string $documentType): void
    {
        if (!array_key_exists($documentType, self::LEGACY_SOURCES)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown document type [%s]. Known types: %s.',
                $documentType,
                implode(', ', array_keys(self::LEGACY_SOURCES))
            ));
        }
    }

    private function isDuplicateKeyViolation(QueryException $e): bool
    {
        // SQLSTATE 23000 = integrity constraint violation; driver error code
        // 1062 = MySQL/MariaDB's specific "Duplicate entry" error. Checking
        // both, not just the message string, since error text can vary by
        // driver/locale and this check gates a real behavioral branch.
        return $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
