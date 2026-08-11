<?php

namespace Tests\Feature;

use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\IdempotencyTokenRequiredException;
use App\Models\Company;
use App\Models\IdempotencyKey;
use App\Models\User;
use App\Services\IdempotencyService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md): unit-level proof
 * of IdempotencyService's core contract, ahead of wiring it into any real
 * controller. Real concurrency proof for a wired-up endpoint is in each
 * protected workflow's own concurrency test.
 */
class IdempotencyServiceTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private IdempotencyService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);

        $this->service = app(IdempotencyService::class);
    }

    public function test_a_new_key_runs_the_callback_exactly_once(): void
    {
        $calls = 0;

        $response = $this->service->handle($this->companyId, 'test.scope', 'key-1', ['a' => 1], function () use (&$calls) {
            $calls++;

            return ['status' => 'success', 'value' => 42];
        });

        $this->assertSame(1, $calls);
        $this->assertSame(['status' => 'success', 'value' => 42], $response);
        $this->assertSame(1, IdempotencyKey::where('idempotency_key', 'key-1')->count());
    }

    public function test_an_exact_retry_returns_the_cached_response_without_rerunning_the_callback(): void
    {
        $calls = 0;
        $callback = function () use (&$calls) {
            $calls++;

            return ['status' => 'success', 'value' => 42];
        };

        $first = $this->service->handle($this->companyId, 'test.scope', 'key-2', ['a' => 1], $callback);
        $second = $this->service->handle($this->companyId, 'test.scope', 'key-2', ['a' => 1], $callback);

        $this->assertSame(1, $calls, 'The callback must not run a second time for an exact retry.');
        $this->assertSame($first, $second);
        $this->assertSame(1, IdempotencyKey::where('idempotency_key', 'key-2')->count());
    }

    public function test_the_same_key_with_a_different_payload_is_rejected(): void
    {
        $callback = fn () => ['status' => 'success'];

        $this->service->handle($this->companyId, 'test.scope', 'key-3', ['a' => 1], $callback);

        $this->expectException(IdempotencyConflictException::class);
        $this->service->handle($this->companyId, 'test.scope', 'key-3', ['a' => 2], $callback);
    }

    public function test_a_failed_callback_leaves_no_row_and_the_same_key_can_be_retried(): void
    {
        try {
            $this->service->handle($this->companyId, 'test.scope', 'key-4', ['a' => 1], function () {
                throw new \RuntimeException('deliberate failure');
            });
            $this->fail('Expected the exception to propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('deliberate failure', $e->getMessage());
        }

        $this->assertSame(0, IdempotencyKey::where('idempotency_key', 'key-4')->count(), 'A failed attempt must leave no row behind.');

        // Retry with the same key now succeeds cleanly.
        $response = $this->service->handle($this->companyId, 'test.scope', 'key-4', ['a' => 1], fn () => ['status' => 'success']);
        $this->assertSame(['status' => 'success'], $response);
    }

    public function test_two_companies_can_use_the_same_key_without_collision(): void
    {
        $companyB = Company::create([
            'company_name' => 'Task 5 Idempotency Company B ' . uniqid(),
            'company_email' => 'task5-idempotency-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        $responseA = $this->service->handle($this->companyId, 'test.scope', 'shared-key', ['a' => 1], fn () => ['status' => 'success', 'who' => 'A']);
        $responseB = $this->service->handle($companyB->id, 'test.scope', 'shared-key', ['a' => 1], fn () => ['status' => 'success', 'who' => 'B']);

        $this->assertSame('A', $responseA['who']);
        $this->assertSame('B', $responseB['who'], 'Company B must get its own, independent result - not company A\'s cached response.');
        $this->assertSame(2, IdempotencyKey::withoutGlobalScopes()->where('idempotency_key', 'shared-key')->count());
    }

    public function test_resolve_token_prefers_the_header_over_the_form_field(): void
    {
        $request = \Illuminate\Http\Request::create('/x', 'POST', ['idempotency_token' => 'from-field']);
        $request->headers->set('Idempotency-Key', 'from-header');

        $this->assertSame('from-header', $this->service->resolveToken($request));
    }

    public function test_resolve_token_falls_back_to_the_form_field_when_no_header_is_present(): void
    {
        $request = \Illuminate\Http\Request::create('/x', 'POST', ['idempotency_token' => 'from-field']);

        $this->assertSame('from-field', $this->service->resolveToken($request));
    }

    /**
     * Second remediation pass: resolveToken() FAILS CLOSED - no client-
     * supplied token means no duplicate protection can be offered, so the
     * request is rejected outright rather than silently proceeding with a
     * server-minted fallback (which gave every un-wired caller zero
     * protection without ever surfacing that fact).
     */
    public function test_resolve_token_rejects_a_missing_token(): void
    {
        $request = \Illuminate\Http\Request::create('/x', 'POST', []);

        $this->expectException(IdempotencyTokenRequiredException::class);
        $this->service->resolveToken($request);
    }

    public function test_resolve_token_rejects_an_empty_token(): void
    {
        $request = \Illuminate\Http\Request::create('/x', 'POST', ['idempotency_token' => '   ']);

        $this->expectException(IdempotencyTokenRequiredException::class);
        $this->service->resolveToken($request);
    }

    #[DataProvider('malformedTokenProvider')]
    public function test_resolve_token_rejects_malformed_tokens(string $malformed): void
    {
        $request = \Illuminate\Http\Request::create('/x', 'POST', ['idempotency_token' => $malformed]);

        $this->expectException(IdempotencyTokenRequiredException::class);
        $this->service->resolveToken($request);
    }

    public static function malformedTokenProvider(): array
    {
        return [
            'too short' => ['ab'],
            'too long' => [str_repeat('a', 192)],
            'disallowed characters (spaces)' => ['not a valid token'],
            'disallowed characters (path traversal)' => ['../../etc/passwd'],
            'disallowed characters (sql-ish)' => ["token'; DROP TABLE payments;--"],
            'disallowed characters (html)' => ['<script>alert(1)</script>'],
        ];
    }

    public function test_resolve_token_accepts_a_well_formed_uuid(): void
    {
        $uuid = (string) \Illuminate\Support\Str::uuid();
        $request = \Illuminate\Http\Request::create('/x', 'POST', ['idempotency_token' => $uuid]);

        $this->assertSame($uuid, $this->service->resolveToken($request));
    }

    /**
     * The API (`Idempotency-Key` header) and Blade/AJAX (hidden
     * `idempotency_token` field) paths must behave identically for an
     * otherwise-equivalent token - same acceptance rule, same resulting
     * dedup behavior.
     */
    public function test_header_and_form_field_paths_behave_consistently(): void
    {
        $token = (string) \Illuminate\Support\Str::uuid();

        $headerRequest = \Illuminate\Http\Request::create('/x', 'POST', []);
        $headerRequest->headers->set('Idempotency-Key', $token);

        $fieldRequest = \Illuminate\Http\Request::create('/x', 'POST', ['idempotency_token' => $token]);

        $this->assertSame($this->service->resolveToken($headerRequest), $this->service->resolveToken($fieldRequest));

        $calls = 0;
        $callback = function () use (&$calls) {
            $calls++;

            return ['status' => 'success', 'subject_type' => 'test', 'subject_id' => 1];
        };

        // The SAME token via either path must dedup against the other -
        // an API client retrying via header, or a browser retrying via
        // the hidden field, must be recognized as the same request.
        $this->service->handle($this->companyId, 'test.scope', $this->service->resolveToken($headerRequest), ['a' => 1], $callback);
        $this->service->handle($this->companyId, 'test.scope', $this->service->resolveToken($fieldRequest), ['a' => 1], $callback);

        $this->assertSame(1, $calls, 'A token supplied via the header must dedup against the identical token supplied via the form field.');
    }

    /**
     * The specific failure mode this remediation removes: the previous
     * derivedKey() design (payload fingerprint + a five-minute time bucket)
     * would have collapsed two intentionally separate, identical
     * submissions made within the same window into a single document. A
     * request-scoped token has no such failure - two different tokens are
     * always two different transactions, no matter how similar (even
     * byte-identical) their business content is, and no matter how close
     * together in time.
     */
    public function test_two_intentionally_separate_identical_submissions_succeed_with_different_tokens(): void
    {
        $calls = 0;
        $callback = function () use (&$calls) {
            $calls++;

            return ['status' => 'success', 'subject_type' => 'test', 'subject_id' => $calls];
        };

        $identicalPayload = ['client_id' => 5, 'amount' => 100.00, 'issue_date' => now()->toDateString()];

        $first = $this->service->handle($this->companyId, 'test.scope', (string) \Illuminate\Support\Str::uuid(), $identicalPayload, $callback);
        $second = $this->service->handle($this->companyId, 'test.scope', (string) \Illuminate\Support\Str::uuid(), $identicalPayload, $callback);

        $this->assertSame(2, $calls, 'Both intentionally separate submissions must run the real posting logic.');
        $this->assertNotSame($first['subject_id'], $second['subject_id'], 'Two different tokens must never be merged into one result, even with byte-identical payloads.');
    }
}
