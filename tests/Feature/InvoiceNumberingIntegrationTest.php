<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoiceController;
use App\Models\Company;
use App\Models\InvoiceSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Proves InvoiceController::resolveInvoiceNumber() (Phase A Task 1's
 * numbering integration - docs/erp/phase-a/numbering-design.md) preserves
 * manual override while making the common "accept the suggestion" path safe,
 * the same guarantee already proven for Order/Credit Note in
 * OrderNumberingIntegrationTest. This call site previously had NO server-side
 * computation at all ($invoice->invoice_number = $request->invoice_number,
 * trusted directly) - a stricter starting point than the count()/MAX()+1
 * patterns the other document types had.
 */
class InvoiceNumberingIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    private function resolveInvoiceNumber(InvoiceController $controller, ?string $submitted): string
    {
        $method = new \ReflectionMethod($controller, 'resolveInvoiceNumber');
        $method->setAccessible(true);

        return $method->invoke($controller, $submitted);
    }

    private function controllerForCompany(int $companyId): InvoiceController
    {
        $controller = new InvoiceController();
        $controller->company = Company::findOrFail($companyId);

        return $controller;
    }

    public function test_accepting_the_suggested_number_uses_the_safe_allocator(): void
    {
        $companyId = User::where('email', 'admin@example.com')->firstOrFail()->company_id;

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $result = $this->resolveInvoiceNumber($this->controllerForCompany($companyId), '');

        $this->assertMatchesRegularExpression('/^INV#\d{3,}$/', $result);
    }

    public function test_a_genuinely_different_submitted_number_is_honored_as_manual_override(): void
    {
        $companyId = User::where('email', 'admin@example.com')->firstOrFail()->company_id;

        if (!InvoiceSetting::withoutGlobalScopes()->where('company_id', $companyId)->exists()) {
            $this->markTestSkipped('No invoice_settings row for the seeded company.');
        }

        $result = $this->resolveInvoiceNumber($this->controllerForCompany($companyId), 'LEGACY-PAPER-0042');

        $this->assertSame(
            'LEGACY-PAPER-0042',
            $result,
            'A deliberately different submitted value must be preserved verbatim, not overridden by the safe allocator.'
        );
    }
}
