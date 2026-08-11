<?php

namespace App\Services;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\IdempotencyTokenRequiredException;
use App\Models\IdempotencyKey;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md):
 * generic idempotency-key handling for posting/conversion actions with no
 * natural "source document" to lock against. See the 2026_08_11_100001
 * migration's docblock for the mechanism this relies on.
 *
 * The key is always an explicit, request-scoped idempotency token (a UUID
 * minted when the create form/page is rendered, carried through the
 * submission - either as the `Idempotency-Key` header for API/public
 * integration paths, or an `idempotency_token` hidden form field for the
 * Blade/AJAX UI - see resolveToken()), never a value derived from the
 * payload itself. A stable, request-scoped token identifies *the browser's
 * specific submission attempt*, not the business content of what was
 * submitted - amount/customer/date similarity must never decide identity.
 *
 * FAILS CLOSED (second remediation pass): resolveToken() no longer mints a
 * fallback UUID when no token is supplied. A financial endpoint calling
 * resolveToken() with no client-supplied token, or a malformed one, gets
 * IdempotencyTokenRequiredException - caught by every call site and turned
 * into a validation-style Reply::error() BEFORE any financial record is
 * created. The original fallback ("mint one server-side so the call never
 * crashes") was itself a gap: it silently gave every un-wired caller zero
 * duplicate protection instead of failing loudly. Operations with a stable
 * domain/source key already guaranteeing idempotency (order/estimate
 * conversion, recurring-invoice occurrence) never call resolveToken() at
 * all - this fail-closed behavior only applies to Mechanism-B call sites.
 *
 * Usage: $result = app(IdempotencyService::class)->handle($companyId,
 * 'invoice.store', $idempotencyService->resolveToken($request), $payload,
 * function () { ... the actual posting logic, returning an array response
 * ...; });
 *
 * - Exact retry (same token, same payload fingerprint): returns the
 *   ORIGINAL result without re-running $callback - never creates a second
 *   document. If the cached response body has since been pruned (see
 *   "Permanent tombstone" below), a minimal response is reconstructed from
 *   the row's own permanent subject_type/subject_id - the RESULT IDENTITY
 *   is never lost, only the (non-essential) cached response body.
 * - Conflicting retry (same token, different payload fingerprint): throws
 *   IdempotencyConflictException - never silently proceeds.
 * - While the original request is still processing: a genuinely
 *   concurrent request with the same token blocks on InnoDB's own
 *   duplicate-key serialization (both requests' INSERTs race for the same
 *   unique row) until the first commits or rolls back - never a lost
 *   update, never two documents.
 * - After rollback/failure: $callback threw, so the whole wrapping
 *   transaction (including this method's own tracking row) rolled back
 *   together - nothing is left behind, and the same token can be retried
 *   cleanly.
 * - A genuinely new transaction (a fresh token, because the create page
 *   was re-rendered) is never blocked by an earlier one, no matter how
 *   similar the content - this is what makes two intentionally separate,
 *   identical submissions both succeed.
 *
 * PERMANENT FINANCIAL TOMBSTONE (second remediation pass): a completed
 * idempotency_keys row is NEVER deleted by pruning - only its `response`
 * column (the cached response body) is cleared once past
 * `response_expires_at` (RETENTION_HOURS from completion). The row itself
 * - company_id, scope, idempotency_key, payload_fingerprint, subject_type,
 * subject_id - is retained forever specifically so the
 * UNIQUE(company_id, scope, idempotency_key) constraint can NEVER release a
 * used financial token for reuse: a replay of the same token, even years
 * later, always hits the duplicate-key path in handle() and always
 * resolves back to (or identifies) the SAME original subject_type/
 * subject_id, never a fresh create. Only 'processing' rows are ever
 * deleted (see PruneIdempotencyKeys) - and only once old enough to be
 * certain they represent a genuinely abandoned attempt, never a completed
 * one (a 'processing' row that reached completion is never visible after
 * a normal commit in the first place - see the transaction structure in
 * handle() itself).
 */
class IdempotencyService
{
    public const RETRY_ATTEMPTS = DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS;

    /** How long a completed key's cached `response` body is retained before pruning clears it. The row/tombstone itself is permanent. */
    public const RETENTION_HOURS = 48;

    public const TOKEN_HEADER = 'Idempotency-Key';

    private const TOKEN_MIN_LENGTH = 8;

    /** Matches the idempotency_keys.idempotency_key column width - never accept a token pruning/DB truncation could silently corrupt. */
    private const TOKEN_MAX_LENGTH = 191;

    private const TOKEN_PATTERN = '/^[A-Za-z0-9._-]+$/';

    /**
     * Resolve the client-supplied idempotency token for this request:
     * the `Idempotency-Key` header first (API/public integration paths),
     * then the `idempotency_token` hidden form field (the Blade/AJAX UI -
     * minted server-side when the create page/modal was rendered, carried
     * through unchanged by a browser retry of the same submission, and
     * re-minted fresh whenever the user reopens/reloads the create form,
     * which is what "the user intentionally begins a new transaction"
     * means in practice).
     *
     * FAILS CLOSED: throws IdempotencyTokenRequiredException if neither is
     * present, or if the supplied value is malformed (wrong length, or
     * characters outside [A-Za-z0-9._-] - covers UUIDs and any reasonable
     * client-generated token, while rejecting anything that could not
     * safely round-trip through the idempotency_key column or be
     * URL/header-safe). Never falls back to a server-minted token - a
     * caller that hasn't been wired for one must be fixed at the call
     * site (mint and thread a token through), not silently exempted.
     */
    public function resolveToken(Request $request, string $formField = 'idempotency_token'): string
    {
        $headerToken = $request->header(self::TOKEN_HEADER);
        $fieldToken = $request->input($formField);

        $raw = $headerToken !== null && $headerToken !== '' ? $headerToken : $fieldToken;

        if ($raw === null || trim((string) $raw) === '') {
            throw new IdempotencyTokenRequiredException('missing');
        }

        $token = trim((string) $raw);

        if (!$this->isValidToken($token)) {
            throw new IdempotencyTokenRequiredException('malformed');
        }

        return $token;
    }

    private function isValidToken(string $token): bool
    {
        $length = strlen($token);

        return $length >= self::TOKEN_MIN_LENGTH
            && $length <= self::TOKEN_MAX_LENGTH
            && preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    /**
     * @param array<string, mixed> $payload Normalized request data used to
     *   compute the payload fingerprint - must contain everything that
     *   would make a "retry" materially different if changed.
     * @param \Closure(): array $callback Must return an array (the cached
     *   response for exact retries) - typically ['id' => ..., 'number' =>
     *   ..., 'status' => 'success', ...]. Must contain only identifiers and
     *   non-sensitive status data, and MUST include subject_type/subject_id
     *   - once response_expires_at passes, only those two survive pruning
     *   and become the permanent result identity for any later replay.
     */
    public function handle(int $companyId, string $scope, string $idempotencyKey, array $payload, \Closure $callback): array
    {
        $fingerprint = $this->fingerprint($payload);

        try {
            return DB::transaction(function () use ($companyId, $scope, $idempotencyKey, $fingerprint, $callback) {
                $record = IdempotencyKey::create([
                    'company_id' => $companyId,
                    'scope' => $scope,
                    'idempotency_key' => $idempotencyKey,
                    'payload_fingerprint' => $fingerprint,
                    'status' => 'processing',
                ]);

                $response = $callback();

                $record->status = 'completed';
                $record->response = $response;
                $record->subject_type = $response['subject_type'] ?? null;
                $record->subject_id = $response['subject_id'] ?? null;
                $record->response_expires_at = now()->addHours(self::RETENTION_HOURS);
                $record->save();

                return $response;
            }, self::RETRY_ATTEMPTS);
        } catch (QueryException $e) {
            if ($e->getCode() !== '23000' || (int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }

            // Another request already owns (or owned) this key - by the
            // time our own blocked INSERT resolved into this duplicate-key
            // error, InnoDB guarantees the other transaction has already
            // committed (a still-open transaction would have kept
            // blocking us, not failed us), so this is always a fresh,
            // authoritative read of its final state.
            $existing = IdempotencyKey::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('scope', $scope)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (!$existing) {
                throw $e;
            }

            if ($existing->status !== 'completed') {
                // Not reachable under normal operation (see class
                // docblock) - defensive only.
                throw new \RuntimeException("Idempotency key {$scope}:{$idempotencyKey} is still processing.");
            }

            if ($existing->payload_fingerprint !== $fingerprint) {
                throw new IdempotencyConflictException($scope, $idempotencyKey);
            }

            // The permanent tombstone (company_id/scope/idempotency_key/
            // subject_type/subject_id) always survives; only the cached
            // `response` body is ever cleared by pruning. A replay long
            // after that still identifies the original financial result -
            // it just may not carry every incidental field (e.g. a
            // redirect_url) the original response happened to include.
            return $existing->response ?? [
                'subject_type' => $existing->subject_type,
                'subject_id' => $existing->subject_id,
                'status' => 'success',
            ];
        }
    }

    /**
     * Deterministic fingerprint of a normalized payload - order-independent
     * (ksort before hashing) so equivalent payloads with differently
     * ordered keys still match. Used purely for conflict detection (same
     * token, different content) - never as the identity/key itself.
     */
    public function fingerprint(array $payload): string
    {
        $this->normalize($payload);

        return hash('sha256', json_encode($payload));
    }

    private function normalize(array &$payload): void
    {
        ksort($payload);

        foreach ($payload as &$value) {
            if (is_array($value)) {
                $this->normalize($value);
            }
        }
    }
}
