<?php

namespace Tests\Feature;

use App\Helper\NumberFormat;
use App\Http\Controllers\EstimateController;
use App\Http\Requests\StoreEstimate;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DocumentSequence;
use App\Models\Estimate;
use App\Models\InvoiceSetting;
use App\Models\User;
use App\Services\DocumentNumberService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase A.1 (docs/erp/phase-a1/estimate-numbering-audit.md,
 * final-report.md): proves EstimateController::store()'s explicit
 * automatic/manual number_mode contract, atomic allocation, manual-conflict
 * handling, and EstimateObserver's corrected, anchored original_estimate_
 * number derivation - the review-gate-approved replacement for the removed
 * is_numeric()-based mode inference.
 */
class EstimateNumberingIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $this->admin->company_id;
        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyId)]);

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }
    }

    private function controller(): EstimateController
    {
        $controller = new EstimateController();
        $controller->company = Company::findOrFail($this->companyId);

        return $controller;
    }

    private function settings(): InvoiceSetting
    {
        return InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->firstOrFail();
    }

    private function request(array $overrides = []): StoreEstimate
    {
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $payload = array_merge([
            'client_id' => $this->admin->id,
            'valid_till' => now()->addDays(30)->format('d-m-Y'),
            'currency_id' => $currencyId,
            'sub_total' => 100,
            'total' => 100,
            'discount_value' => 0,
            'discount_type' => 'fixed',
            'item_name' => ['Test item'],
            'cost_per_item' => [100],
            'quantity' => [1],
            'amount' => [100],
            'redirect_url' => '',
        ], $overrides);

        return StoreEstimate::create('/estimates', 'POST', $payload);
    }

    // --- 1. Automatic mode ignores the stale GET-time suggestion ---

    public function test_automatic_mode_ignores_a_stale_get_time_suggestion(): void
    {
        $request = $this->request([
            'number_mode' => 'automatic',
            // A deliberately wrong/stale value, simulating a browser that
            // loaded the create form long ago and resubmitted an outdated
            // suggestion (or a tampering attempt - see the dedicated test
            // below). Automatic mode must never read this at all.
            'estimate_number' => '999999',
        ]);

        $result = $this->controller()->store($request);

        $estimate = Estimate::where('id', $result['estimateId'])->firstOrFail();
        $this->assertNotSame('999999', $estimate->estimate_number);
        $this->assertNotSame(NumberFormat::estimate('999999', $this->settings()), $estimate->estimate_number);
        $this->assertSame(NumberFormat::estimate($estimate->original_estimate_number, $this->settings()), $estimate->estimate_number);
    }

    public function test_two_automatic_submissions_of_the_same_stale_suggestion_receive_distinct_numbers(): void
    {
        $staleSuggestion = '42';

        $first = $this->controller()->store($this->request(['number_mode' => 'automatic', 'estimate_number' => $staleSuggestion]));
        $second = $this->controller()->store($this->request(['number_mode' => 'automatic', 'estimate_number' => $staleSuggestion]));

        $firstEstimate = Estimate::findOrFail($first['estimateId']);
        $secondEstimate = Estimate::findOrFail($second['estimateId']);

        $this->assertNotSame($firstEstimate->estimate_number, $secondEstimate->estimate_number, 'Two automatic submissions racing the same stale suggestion must never collide - each allocates its own number.');
        $this->assertNotSame($firstEstimate->original_estimate_number, $secondEstimate->original_estimate_number);
    }

    // --- 2/3. Manual numeric and alphanumeric overrides are preserved ---

    public function test_manual_numeric_override_is_preserved(): void
    {
        $manualNumber = NumberFormat::estimate('777', $this->settings());

        $result = $this->controller()->store($this->request([
            'number_mode' => 'manual',
            'estimate_number' => $manualNumber,
        ]));

        $estimate = Estimate::findOrFail($result['estimateId']);
        $this->assertSame($manualNumber, $estimate->estimate_number);
        $this->assertSame('777', $estimate->original_estimate_number);
    }

    public function test_manual_alphanumeric_override_is_preserved(): void
    {
        $manualNumber = 'CUSTOM-QUOTE-' . uniqid();

        $result = $this->controller()->store($this->request([
            'number_mode' => 'manual',
            'estimate_number' => $manualNumber,
        ]));

        $estimate = Estimate::findOrFail($result['estimateId']);
        $this->assertSame($manualNumber, $estimate->estimate_number, 'A non-standard manual value must be stored exactly as submitted.');
        $this->assertSame($manualNumber, $estimate->original_estimate_number, 'With no recognizable prefix+separator to anchor against, original_estimate_number must preserve the submitted value verbatim - never zeroed, never guessed.');
    }

    public function test_a_plain_numeric_manual_value_is_not_confused_with_an_automatic_allocation(): void
    {
        // A user explicitly chose MANUAL mode but happened to type a bare
        // number with no prefix at all - the exact case is_numeric() used to
        // misinterpret as "the untouched auto-suggestion."
        $result = $this->controller()->store($this->request([
            'number_mode' => 'manual',
            'estimate_number' => '55',
        ]));

        $estimate = Estimate::findOrFail($result['estimateId']);
        $this->assertSame('55', $estimate->estimate_number, 'A manual plain-numeric value must be stored exactly as typed, not silently reformatted with the company prefix - only automatic allocations get formatted.');
        $this->assertSame('55', $estimate->original_estimate_number);
    }

    // --- 4. Automatic/manual cannot be confused by request tampering ---

    public function test_tampering_with_estimate_number_while_in_automatic_mode_has_no_effect(): void
    {
        $companyBEstimate = null;
        // Craft a submitted estimate_number that LOOKS like a deliberate
        // attack: a very large number designed to desynchronize the
        // sequence if it were ever trusted.
        $result = $this->controller()->store($this->request([
            'number_mode' => 'automatic',
            'estimate_number' => '2147483647',
        ]));

        $estimate = Estimate::findOrFail($result['estimateId']);
        $this->assertNotEquals('2147483647', $estimate->original_estimate_number);

        $sequence = DocumentSequence::withoutGlobalScopes()->where([
            'company_id' => $this->companyId,
            'document_type' => DocumentNumberService::TYPE_ESTIMATE,
        ])->first();
        $this->assertLessThan(2147483647, (int) $sequence->next_number, 'A tampered estimate_number submitted alongside number_mode=automatic must never influence the real sequence counter.');
    }

    // --- 5. Duplicate manual number -> controlled response ---

    public function test_duplicate_manual_number_via_validation_returns_a_controlled_error_not_an_exception(): void
    {
        $manualNumber = 'DUP-MANUAL-' . uniqid();

        $this->controller()->store($this->request(['number_mode' => 'manual', 'estimate_number' => $manualNumber]));

        // StoreEstimate's own Rule::unique() rejects this before the
        // controller method body ever runs - simulate that validation
        // failure the same way Laravel's own form-request validation would,
        // by asserting the rule itself catches it.
        $request = $this->request(['number_mode' => 'manual', 'estimate_number' => $manualNumber]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $request->validate($request->rules());
    }

    public function test_a_race_that_slips_past_validation_still_returns_a_controlled_response_not_a_raw_500(): void
    {
        // Simulates the narrow race StoreEstimate's own unlocked pre-check
        // cannot close: insert the colliding row AFTER validation would have
        // passed, directly at the DB layer, then let the controller's own
        // save() collide against it - proving the QueryException catch in
        // store() converts this into Reply::error(), never an uncaught 500.
        $manualNumber = 'RACE-MANUAL-' . uniqid();

        DB::table('estimates')->insert([
            'company_id' => $this->companyId,
            'client_id' => $this->admin->id,
            'estimate_number' => $manualNumber,
            'original_estimate_number' => $manualNumber,
            'valid_till' => now()->addDays(30)->toDateString(),
            'sub_total' => 1,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 1,
            'status' => 'waiting',
            'send_status' => 0,
            'calculate_tax' => 'after_discount',
            'hash' => md5(microtime() . uniqid()),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $request = $this->request(['number_mode' => 'manual', 'estimate_number' => $manualNumber]);
        // Bypass StoreEstimate's own pre-check (it would legitimately catch
        // this too, in the non-race case) to reach the controller's own
        // QueryException handling directly.
        $result = $this->controller()->store($request);

        $this->assertSame('fail', $result['status']);
        $this->assertSame(1, Estimate::withoutGlobalScopes()->where('company_id', $this->companyId)->where('estimate_number', $manualNumber)->count(), 'Exactly one estimate may exist with this number - the losing attempt must not have partially written anything.');
    }

    // --- 6. Rollback of allocation and estimate creation together ---

    public function test_a_failure_after_allocation_rolls_back_both_the_estimate_and_the_sequence_advance(): void
    {
        $before = DocumentSequence::withoutGlobalScopes()->where([
            'company_id' => $this->companyId,
            'document_type' => DocumentNumberService::TYPE_ESTIMATE,
        ])->value('next_number');

        $request = $this->request([
            'number_mode' => 'automatic',
            // An invalid currency_id makes $estimate->save() throw on its FK
            // constraint AFTER allocation has already happened inside the
            // same transaction - proving both roll back together.
            'currency_id' => 999999,
        ]);

        try {
            $this->controller()->store($request);
            $this->fail('Expected a database exception from the invalid currency_id.');
        } catch (\Throwable $e) {
            // expected
        }

        $after = DocumentSequence::withoutGlobalScopes()->where([
            'company_id' => $this->companyId,
            'document_type' => DocumentNumberService::TYPE_ESTIMATE,
        ])->value('next_number');

        $this->assertSame($before, $after, 'A failed save() after allocation must roll back the sequence advance too - no number may be consumed by a posting that never committed.');
        $this->assertSame(0, Estimate::withoutGlobalScopes()->where('currency_id', 999999)->count());
    }

    // --- 7. Observer never mutates text in the middle of a manual number ---

    public function test_observer_only_strips_a_leading_prefix_separator_never_text_in_the_middle(): void
    {
        $settings = $this->settings();
        // The separator character appears a SECOND time inside the
        // submitted value, after the genuine leading prefix+separator.
        $manualNumber = $settings->estimate_prefix . $settings->estimate_number_separator . '12' . $settings->estimate_number_separator . '34';

        $result = $this->controller()->store($this->request(['number_mode' => 'manual', 'estimate_number' => $manualNumber]));

        $estimate = Estimate::findOrFail($result['estimateId']);
        $this->assertSame($manualNumber, $estimate->estimate_number);
        $this->assertSame('12' . $settings->estimate_number_separator . '34', $estimate->original_estimate_number, 'Only the leading prefix+separator may be stripped - the separator appearing again later in the string must survive untouched.');
    }

    // --- 8. Hard-deleting an estimate never releases its number ---

    public function test_hard_deleting_an_estimate_does_not_release_or_reuse_its_number(): void
    {
        $first = $this->controller()->store($this->request(['number_mode' => 'automatic']));
        $firstEstimate = Estimate::findOrFail($first['estimateId']);
        $firstNumber = $firstEstimate->original_estimate_number;

        Estimate::destroy($firstEstimate->id);
        $this->assertSame(0, Estimate::withoutGlobalScopes()->where('id', $firstEstimate->id)->count(), 'Precondition: estimates have no soft-delete - this must be a real, hard delete.');

        $second = $this->controller()->store($this->request(['number_mode' => 'automatic']));
        $secondEstimate = Estimate::findOrFail($second['estimateId']);

        $this->assertGreaterThan((int) $firstNumber, (int) $secondEstimate->original_estimate_number, 'The sequence must continue forward past a hard-deleted estimate\'s number, never reissue it.');
    }

    // --- 9. Settings changed after creation never rewrites historical values ---

    public function test_changing_settings_after_creation_does_not_rewrite_the_historical_estimate(): void
    {
        $originalSettings = $this->settings();
        $originalPrefix = $originalSettings->estimate_prefix;
        $originalSeparator = $originalSettings->estimate_number_separator;

        $result = $this->controller()->store($this->request(['number_mode' => 'automatic']));
        $estimate = Estimate::findOrFail($result['estimateId']);
        $estimateNumberBefore = $estimate->estimate_number;
        $originalNumberBefore = $estimate->original_estimate_number;

        // Change the company's numbering settings after the fact.
        $originalSettings->estimate_prefix = 'CHANGED';
        $originalSettings->estimate_number_separator = '~';
        $originalSettings->save();

        try {
            $estimate->refresh();
            $this->assertSame($estimateNumberBefore, $estimate->estimate_number, 'A historical estimate_number must never be rewritten just because settings changed.');
            $this->assertSame($originalNumberBefore, $estimate->original_estimate_number, 'A historical original_estimate_number must never be rewritten just because settings changed.');
        } finally {
            $originalSettings->estimate_prefix = $originalPrefix;
            $originalSettings->estimate_number_separator = $originalSeparator;
            $originalSettings->save();
        }
    }

    // --- 10. Update without number change does not regenerate ---

    /**
     * Exercises the actual invariant directly at the model layer
     * (EstimateController::update() ultimately just calls $estimate->save()
     * after assigning fields from the request - the property under test,
     * "creating() is a create-only hook and never fires on update," is a
     * fact about Eloquent's own event lifecycle, not about the controller's
     * request-handling plumbing, so this proves it without the fragility of
     * hand-constructing a route-bound Request for a PUT).
     */
    public function test_updating_an_estimate_without_changing_its_number_does_not_regenerate_original_estimate_number(): void
    {
        $result = $this->controller()->store($this->request(['number_mode' => 'automatic']));
        $estimate = Estimate::findOrFail($result['estimateId']);
        $originalBefore = $estimate->original_estimate_number;
        $numberBefore = $estimate->estimate_number;

        // Same estimate_number resubmitted unchanged, matching the real
        // edit form's behavior (it renders the current number, not a fresh
        // suggestion) - and other, genuinely-changed fields, matching an
        // ordinary "edit and save."
        $estimate->status = 'sent';
        $estimate->total = 150;
        $estimate->estimate_number = $numberBefore;
        $estimate->save();

        $estimate->refresh();
        $this->assertSame($numberBefore, $estimate->estimate_number);
        $this->assertSame($originalBefore, $estimate->original_estimate_number, 'update() must never regenerate original_estimate_number - EstimateObserver::creating() is a create-only hook by design.');
    }

    public function test_updating_an_estimate_with_a_manually_edited_number_does_not_trigger_observer_reparsing(): void
    {
        $result = $this->controller()->store($this->request(['number_mode' => 'automatic']));
        $estimate = Estimate::findOrFail($result['estimateId']);
        $originalBefore = $estimate->original_estimate_number;

        // A user manually edits the displayed number on update - existing,
        // intentional behavior (the field is a plain editable text input on
        // both create and edit) that Phase A.1 was explicitly told to leave
        // alone. original_estimate_number is NOT expected to track this -
        // see estimate-numbering-audit.md's documented, accepted limitation.
        $estimate->estimate_number = 'MANUALLY-EDITED-ON-UPDATE';
        $estimate->save();

        $estimate->refresh();
        $this->assertSame('MANUALLY-EDITED-ON-UPDATE', $estimate->estimate_number);
        $this->assertSame($originalBefore, $estimate->original_estimate_number, 'creating() never re-fires on update, so original_estimate_number keeps its create-time value even when estimate_number is later edited - a pre-existing, documented, deliberately-unchanged characteristic.');
    }
}
