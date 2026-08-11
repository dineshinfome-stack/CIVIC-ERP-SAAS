<?php

namespace Tests\Feature;

use App\Http\Controllers\OrderController;
use App\Models\Company;
use App\Models\InvoiceSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Proves OrderController::resolveOrderNumber() (Phase A's numbering
 * integration - docs/erp/phase-a/numbering-design.md) preserves manual
 * override while making the common "accept the suggestion" path safe.
 *
 * App\Http\Controllers\Controller uses __set()/__get() to back properties
 * like $this->company with a $data array (not a real declared property), so
 * $controller->company = ... works directly via that magic setter - no
 * reflection needed for the company context. Reflection is only needed to
 * call the private resolveOrderNumber() method itself.
 */
class OrderNumberingIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    private function resolveOrderNumber(OrderController $controller, ?string $submitted): string
    {
        $method = new \ReflectionMethod($controller, 'resolveOrderNumber');
        $method->setAccessible(true);

        return $method->invoke($controller, $submitted);
    }

    private function controllerForCompany(int $companyId): OrderController
    {
        $controller = new OrderController();
        $controller->company = Company::findOrFail($companyId);

        return $controller;
    }

    public function test_accepting_the_suggested_number_uses_the_safe_allocator(): void
    {
        $companyId = User::where('email', 'admin@example.com')->firstOrFail()->company_id;

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        // Submitted empty/blank - the untouched-field case must still resolve
        // safely via the allocator, never crash or produce a blank number.
        $result = $this->resolveOrderNumber($this->controllerForCompany($companyId), '');

        $this->assertMatchesRegularExpression('/^ODR#\d{3,}$/', $result);
    }

    public function test_a_genuinely_different_submitted_number_is_honored_as_manual_override(): void
    {
        $companyId = User::where('email', 'admin@example.com')->firstOrFail()->company_id;

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $result = $this->resolveOrderNumber($this->controllerForCompany($companyId), 'LEGACY-PAPER-0042');

        $this->assertSame(
            'LEGACY-PAPER-0042',
            $result,
            'A deliberately different submitted value must be preserved verbatim, not overridden by the safe allocator.'
        );
    }
}
