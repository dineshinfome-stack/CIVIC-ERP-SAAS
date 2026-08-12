<?php

namespace Tests\Feature\Inventory;

use App\Exceptions\Inventory\InventoryValidationException;
use App\Models\InventorySetting;
use App\Services\CompanyInventoryCleanupService;
use App\Services\InventoryPostingService;
use App\Support\Inventory\PostingRequest;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Inventory\Concerns\SetsUpPostableCompany;
use Tests\TestCase;

/**
 * Phase 1B mandatory safety wiring:
 * InventorySetting::hasLedgerHistory() no longer hardcodes false, and a
 * company with real ledger history must never be hard-deleted or have
 * its inventory configuration automatically cleaned up.
 */
class LedgerHistoryCompanyDeletionTest extends TestCase
{
    use DatabaseTransactions;
    use SetsUpPostableCompany;

    public function test_has_ledger_history_is_false_before_any_posting(): void
    {
        $fixture = $this->makePostableCompany();

        $this->assertFalse($fixture['settings']->hasLedgerHistory());
    }

    public function test_has_ledger_history_is_true_after_a_real_posting(): void
    {
        $fixture = $this->makePostableCompany();
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('1'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        $this->assertTrue($fixture['settings']->fresh()->hasLedgerHistory());
    }

    public function test_has_ledger_history_is_scoped_per_company(): void
    {
        $fixtureA = $this->makePostableCompany();
        $fixtureB = $this->makePostableCompany();

        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixtureA['company']->id, $fixtureA['product']->id, $fixtureA['warehouse']->id, null, $fixtureA['unit']->id,
            BigDecimal::of('1'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        $this->assertTrue($fixtureA['settings']->fresh()->hasLedgerHistory());
        $this->assertFalse($fixtureB['settings']->fresh()->hasLedgerHistory());
    }

    public function test_company_with_ledger_history_can_never_be_cleaned_up_regardless_of_lifecycle_state(): void
    {
        $fixture = $this->makePostableCompany();
        app(InventoryPostingService::class)->postReceipt(new PostingRequest(
            $fixture['company']->id, $fixture['product']->id, $fixture['warehouse']->id, null, $fixture['unit']->id,
            BigDecimal::of('1'), 'po', 1, 'po_line', 1, new \DateTimeImmutable('2026-08-01')
        ));

        // Even the state that would otherwise reach automatic cleanup
        // ('disabled') must still be rejected once ledger history exists.
        $fixture['settings']->lifecycle_state = InventorySetting::STATE_DISABLED;
        $fixture['settings']->save();

        $this->expectException(InventoryValidationException::class);
        app(CompanyInventoryCleanupService::class)->prepareForDeletion($fixture['company']);
    }

    public function test_company_with_no_ledger_history_and_disabled_state_is_still_cleaned_up_automatically(): void
    {
        // Confirms the wiring didn't break the existing, still-valid
        // Phase 1A cleanup path for the genuinely safe case.
        $fixture = $this->makePostableCompany();
        $fixture['settings']->lifecycle_state = InventorySetting::STATE_DISABLED;
        $fixture['settings']->save();

        app(CompanyInventoryCleanupService::class)->prepareForDeletion($fixture['company']);

        $this->assertNull(InventorySetting::forCompany($fixture['company']->id));
    }
}
