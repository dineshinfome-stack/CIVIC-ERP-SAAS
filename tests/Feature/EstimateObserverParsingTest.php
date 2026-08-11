<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Estimate;
use App\Models\InvoiceSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Phase A.1 Task 4 (docs/erp/phase-a1/estimate-numbering-audit.md,
 * final-report.md "Observer correction") regression table: proves
 * EstimateObserver's deterministic, anchored original_estimate_number
 * derivation across every required case, replacing the removed naive
 * str($number)->replace($prefix.$separator, '') logic.
 */
class EstimateObserverParsingTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;
    private User $admin;
    private InvoiceSetting $settings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyId = $this->admin->company_id;
        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyId)]);

        $this->settings = InvoiceSetting::withoutGlobalScopes()->where('company_id', $this->companyId)->first();

        if (!$this->settings) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }
    }

    private function withSettings(string $prefix, string $separator, \Closure $callback): mixed
    {
        $originalPrefix = $this->settings->estimate_prefix;
        $originalSeparator = $this->settings->estimate_number_separator;

        $this->settings->estimate_prefix = $prefix;
        $this->settings->estimate_number_separator = $separator;
        $this->settings->save();

        try {
            return $callback();
        } finally {
            $this->settings->estimate_prefix = $originalPrefix;
            $this->settings->estimate_number_separator = $originalSeparator;
            $this->settings->save();
        }
    }

    private function makeEstimate(string $estimateNumber): Estimate
    {
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        return Estimate::create([
            'company_id' => $this->companyId,
            'client_id' => $this->admin->id,
            'estimate_number' => $estimateNumber,
            'valid_till' => now()->addDays(30)->toDateString(),
            'sub_total' => 10,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 10,
            'currency_id' => $currencyId,
            'status' => 'waiting',
        ]);
    }

    // 1. Standard formatted number
    public function test_standard_formatted_number(): void
    {
        $estimate = $this->withSettings('EST', '#', fn () => $this->makeEstimate('EST#042'));
        $this->assertSame('042', $estimate->original_estimate_number);
    }

    // 2. Empty prefix
    public function test_empty_prefix(): void
    {
        $estimate = $this->withSettings('', '#', fn () => $this->makeEstimate('#042'));
        // expectedLeading = '' . '#' = '#' - still a real, non-empty anchor.
        $this->assertSame('042', $estimate->original_estimate_number);
    }

    public function test_empty_prefix_and_empty_separator_with_a_non_numeric_value(): void
    {
        $estimate = $this->withSettings('', '', fn () => $this->makeEstimate('QUOTE-XYZ'));
        // Nothing to anchor against at all - preserved verbatim, never guessed.
        $this->assertSame('QUOTE-XYZ', $estimate->original_estimate_number);
    }

    // 3. Empty separator
    public function test_empty_separator(): void
    {
        $estimate = $this->withSettings('EST', '', fn () => $this->makeEstimate('EST042'));
        $this->assertSame('042', $estimate->original_estimate_number);
    }

    // 4. Prefix containing regex-sensitive characters
    public function test_prefix_with_regex_sensitive_characters(): void
    {
        // A plain string comparison (str_starts_with), never a regex, so
        // characters that would need escaping in a regex context (., *, (,
        // ), [, ]) are handled correctly with zero special-casing.
        $estimate = $this->withSettings('EST.(Q)*[1]', '#', fn () => $this->makeEstimate('EST.(Q)*[1]#099'));
        $this->assertSame('099', $estimate->original_estimate_number);
    }

    public function test_regex_sensitive_prefix_does_not_false_positive_match_a_different_value(): void
    {
        // If the old naive implementation had used an unescaped regex,
        // "EST.Q" as a prefix could wrongly match "ESTXQ" (. means "any
        // character" in a regex). A plain string comparison must not.
        $estimate = $this->withSettings('EST.Q', '#', fn () => $this->makeEstimate('ESTXQ#099'));
        $this->assertSame('ESTXQ#099', $estimate->original_estimate_number, 'A value that does not literally start with the exact prefix+separator string must be preserved verbatim, not fuzzy-matched.');
    }

    // 5. Separator appearing inside the submitted value
    public function test_separator_appearing_again_inside_the_value(): void
    {
        $estimate = $this->withSettings('EST', '#', fn () => $this->makeEstimate('EST#12#34'));
        $this->assertSame('12#34', $estimate->original_estimate_number, 'Only the leading prefix+separator may be stripped - a later occurrence of the separator must survive.');
    }

    // 6. Manual numeric value
    public function test_manual_numeric_value_with_no_prefix_at_all(): void
    {
        $estimate = $this->withSettings('EST', '#', fn () => $this->makeEstimate('42'));
        $this->assertSame('42', $estimate->original_estimate_number, 'A plain numeric value IS its own raw identity - preserved as-is, not treated as unparseable.');
    }

    // 7. Manual alphanumeric value
    public function test_manual_alphanumeric_value_with_no_recognizable_prefix(): void
    {
        $estimate = $this->withSettings('EST', '#', fn () => $this->makeEstimate('CUSTOM-QUOTE-2026'));
        $this->assertSame('CUSTOM-QUOTE-2026', $estimate->original_estimate_number, 'Non-standard values must be preserved exactly, never converted to zero or emptied.');
    }

    // 8. Malformed value
    public function test_malformed_value_that_starts_with_the_prefix_but_has_no_usable_suffix(): void
    {
        // The value IS exactly the prefix+separator, nothing after it.
        $estimate = $this->withSettings('EST', '#', fn () => $this->makeEstimate('EST#'));
        $this->assertSame('EST#', $estimate->original_estimate_number, 'Stripping the leading match here would produce an empty string - the empty-suffix guard must preserve the original value instead of silently emptying it.');
    }

    public function test_malformed_value_null_estimate_number(): void
    {
        // Directly via Eloquent, bypassing the web/API validation layers
        // (both of which require estimate_number in manual mode) - proves
        // the observer itself never crashes or guesses on a genuinely null
        // value, matching the column's own nullable semantics.
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $estimate = Estimate::create([
            'company_id' => $this->companyId,
            'client_id' => $this->admin->id,
            'estimate_number' => null,
            'valid_till' => now()->addDays(30)->toDateString(),
            'sub_total' => 10,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 10,
            'currency_id' => $currencyId,
            'status' => 'waiting',
        ]);

        $this->assertNull($estimate->original_estimate_number, 'A null estimate_number must produce a null original_estimate_number - never guessed, never zeroed.');
    }

    // 9. Settings changed after document creation
    public function test_settings_changed_after_creation_does_not_rewrite_the_historical_value(): void
    {
        $estimate = $this->withSettings('EST', '#', fn () => $this->makeEstimate('EST#055'));
        $this->assertSame('055', $estimate->original_estimate_number);

        // Change settings AFTER creation - creating() never re-fires for an
        // existing row, so this must have zero effect on it.
        $this->withSettings('NEWPREFIX', '~', function () use ($estimate) {
            $estimate->refresh();
            $this->assertSame('EST#055', $estimate->estimate_number);
            $this->assertSame('055', $estimate->original_estimate_number);
        });
    }

    // 10. Update without number change
    public function test_update_without_changing_the_number_does_not_reparse(): void
    {
        $estimate = $this->withSettings('EST', '#', fn () => $this->makeEstimate('EST#066'));
        $originalBefore = $estimate->original_estimate_number;

        $estimate->status = 'sent';
        $estimate->save();

        $estimate->refresh();
        $this->assertSame($originalBefore, $estimate->original_estimate_number);
    }

    public function test_an_automatically_allocated_number_is_never_reparsed_by_the_observer(): void
    {
        // Simulates what EstimateController::store()/the REST API's
        // storing() actually do for automatic mode: set both columns
        // directly from the known numeric allocation BEFORE save(). The
        // observer must detect original_estimate_number is already set and
        // skip its own derivation entirely - proven here by deliberately
        // setting a value the naive-or-anchored parser would compute
        // DIFFERENTLY, so any re-parsing would be immediately visible.
        $currencyId = Currency::where('company_id', $this->companyId)->value('id') ?? Currency::first()->id;

        $estimate = new Estimate();
        $estimate->company_id = $this->companyId;
        $estimate->client_id = $this->admin->id;
        $estimate->valid_till = now()->addDays(30)->toDateString();
        $estimate->sub_total = 10;
        $estimate->total = 10;
        $estimate->discount = 0;
        $estimate->discount_type = 'fixed';
        $estimate->currency_id = $currencyId;
        $estimate->status = 'waiting';
        $estimate->estimate_number = 'EST#999';
        $estimate->original_estimate_number = 'PRESET-42';
        $estimate->save();

        $this->assertSame('PRESET-42', $estimate->original_estimate_number, 'A pre-set original_estimate_number must be left completely untouched by the observer, proving it never re-derives from the formatted display string for an automatic allocation.');
    }
}
