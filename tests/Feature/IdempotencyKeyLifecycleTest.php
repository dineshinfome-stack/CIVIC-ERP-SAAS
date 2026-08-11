<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\IdempotencyKey;
use App\Models\User;
use App\Services\IdempotencyService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase A Task 5 remediation (docs/erp/phase-a/idempotency-design.md
 * "Lifecycle" / "Permanent financial tombstone"): proves idempotency:prune's
 * three separate retention rules - a completed row (the tombstone) is NEVER
 * deleted, no matter how old; only its cached `response` body is cleared
 * once past `response_expires_at`; abandoned 'processing' rows are deleted
 * once old enough to be certain they represent a genuinely abandoned
 * attempt, never a completed one.
 */
class IdempotencyKeyLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $admin->company_id;
        session(['user' => $admin, 'company' => Company::findOrFail($this->companyId)]);
    }

    private function makeKey(array $overrides): IdempotencyKey
    {
        return IdempotencyKey::withoutGlobalScopes()->create(array_merge([
            'company_id' => $this->companyId,
            'scope' => 'test.scope',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'payload_fingerprint' => str_repeat('a', 64),
            'status' => 'completed',
            'subject_type' => 'test',
            'subject_id' => 1,
            'response' => ['subject_type' => 'test', 'subject_id' => 1, 'status' => 'success'],
        ], $overrides));
    }

    public function test_prune_never_deletes_a_completed_tombstone_no_matter_how_expired(): void
    {
        $expired = $this->makeKey(['response_expires_at' => now()->subYear()]);

        Artisan::call('idempotency:prune');

        $this->assertSame(
            1,
            IdempotencyKey::withoutGlobalScopes()->where('id', $expired->id)->count(),
            'A completed idempotency key row must never be deleted - deleting it would let the token be reused to create a second financial document.'
        );
    }

    public function test_prune_clears_the_cached_response_once_expired(): void
    {
        $expired = $this->makeKey(['response_expires_at' => now()->subDay()]);

        Artisan::call('idempotency:prune');

        $expired->refresh();
        $this->assertNull($expired->response, 'The cached response body must be cleared once past response_expires_at.');
        $this->assertSame('test', $expired->subject_type, 'The permanent identity (subject_type/subject_id) must survive response pruning.');
        $this->assertSame(1, $expired->subject_id);
    }

    public function test_prune_leaves_an_unexpired_response_alone(): void
    {
        $fresh = $this->makeKey(['response_expires_at' => now()->addDay()]);

        Artisan::call('idempotency:prune');

        $fresh->refresh();
        $this->assertNotNull($fresh->response, 'A response that has not yet expired must not be cleared.');
    }

    public function test_prune_recovers_abandoned_processing_keys(): void
    {
        $abandoned = $this->makeKey(['status' => 'processing', 'response' => null, 'response_expires_at' => null]);
        DB::table('idempotency_keys')->where('id', $abandoned->id)->update(['created_at' => now()->subHours(2)]);

        Artisan::call('idempotency:prune');

        $this->assertSame(0, IdempotencyKey::withoutGlobalScopes()->where('id', $abandoned->id)->count());
    }

    public function test_prune_leaves_recent_processing_keys_alone(): void
    {
        // A row this fresh is either mid-request right now, or (per
        // IdempotencyService's design) about to be committed as
        // 'completed' or rolled back entirely within the same transaction
        // - never something to prune yet.
        $recent = $this->makeKey(['status' => 'processing', 'response' => null, 'response_expires_at' => null]);

        Artisan::call('idempotency:prune');

        $this->assertSame(1, IdempotencyKey::withoutGlobalScopes()->where('id', $recent->id)->count());
    }

    /**
     * The core financial guarantee this remediation exists to prove: a
     * replay of the same token, submitted well after the retention window
     * (and after a real prune run has already cleared the cached response
     * body), must still resolve to the ORIGINAL result identity - never
     * fall through to creating a second document. Advances time past
     * RETENTION_HOURS, runs the real idempotency:prune command, then
     * replays the same token through IdempotencyService::handle() itself
     * (not just raw model assertions).
     */
    public function test_a_replay_after_prune_still_resolves_to_the_original_result_and_never_creates_a_duplicate(): void
    {
        $service = app(IdempotencyService::class);
        $token = (string) \Illuminate\Support\Str::uuid();
        $payload = ['amount' => 100];
        $calls = 0;
        $callback = function () use (&$calls) {
            $calls++;

            return ['subject_type' => 'test_document', 'subject_id' => 555, 'status' => 'success'];
        };

        $original = $service->handle($this->companyId, 'test.tombstone', $token, $payload, $callback);
        $this->assertSame(1, $calls);

        // Advance time well past the response retention window and run the
        // REAL scheduled prune command.
        \Illuminate\Support\Carbon::setTestNow(now()->addHours(IdempotencyService::RETENTION_HOURS + 1));

        try {
            Artisan::call('idempotency:prune');

            $tombstone = IdempotencyKey::withoutGlobalScopes()
                ->where('company_id', $this->companyId)
                ->where('scope', 'test.tombstone')
                ->where('idempotency_key', $token)
                ->first();

            $this->assertNotNull($tombstone, 'The tombstone row itself must survive pruning.');
            $this->assertNull($tombstone->response, 'The cached response body must have been cleared by the prune run.');
            $this->assertSame('completed', $tombstone->status);

            // Replay the SAME token - must resolve to the ORIGINAL
            // document's identity, and must NOT run the callback again
            // (i.e. must not create a second document).
            $replay = $service->handle($this->companyId, 'test.tombstone', $token, $payload, $callback);

            $this->assertSame(1, $calls, 'A post-prune replay must never re-run the creation logic - that would create a duplicate financial document.');
            $this->assertSame('test_document', $replay['subject_type']);
            $this->assertSame(555, $replay['subject_id'], 'A post-prune replay must still identify the original financial result by subject_id, even though the cached response body is gone.');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }
}
