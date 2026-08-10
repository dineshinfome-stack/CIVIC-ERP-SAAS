<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Regression test for the Phase 0 tenant-isolation fix in PublicUrlController::estimateAccept()
 * (see docs/erp/phase-0/tenant-isolation-audit.md, finding H1).
 *
 * The bug: Invoice::lastInvoiceNumber() was called with no $companyId argument from an
 * unauthenticated public route, where CompanyScope (app/Scopes/CompanyScope.php) is a no-op
 * (it only filters when auth()->hasUser() is true) - so the "next invoice number" was computed
 * across every company's invoices, not just the estimate's own company.
 *
 * The fix passes the estimate's own company_id explicitly. Fully replicating the public
 * estimate-acceptance HTTP flow (signature capture, file upload, EstimateAcceptRequest,
 * AcceptEstimate, calculateInvoiceTotalsFromEstimateItems()) for an end-to-end test was
 * assessed as disproportionate scaffolding for this phase (no EstimateFactory exists, and
 * the flow has several unrelated file-I/O side effects) - documented here per the Phase 0
 * working rule that permits documenting such a limitation rather than forcing it.
 *
 * Instead, this test directly proves the underlying mechanism the fix relies on:
 * Invoice::lastInvoiceNumber($companyId) must return that company's own maximum, not another
 * company's, when two companies' invoice numbers diverge. This is exactly the contract
 * PublicUrlController.php:285 now depends on by passing $company->id explicitly.
 */
class InvoiceNumberingTenantScopingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_last_invoice_number_is_scoped_to_the_given_company_not_the_global_max(): void
    {
        $adminUser = User::where('email', 'admin@example.com')->firstOrFail();
        $companyA = $adminUser->company_id;

        $companyB = Company::create([
            'company_name' => 'Phase0 Test Company B',
            'company_email' => 'phase0-test-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        // Company B has a much higher invoice sequence than Company A.
        Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $companyA,
            'invoice_number' => 'A-1',
            'original_invoice_number' => '1',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 10,
            'total' => 10,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));

        Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $companyB->id,
            'invoice_number' => 'B-9000',
            'original_invoice_number' => '9000',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 10,
            'total' => 10,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));

        // The property PublicUrlController.php:285's fix depends on: passing a specific
        // company_id must isolate the result to that company, regardless of what other
        // companies' invoice numbers look like.
        $this->assertSame(1, Invoice::lastInvoiceNumber($companyA));
        $this->assertSame(9000, Invoice::lastInvoiceNumber($companyB->id));

        // Demonstrates why the pre-fix code (no $companyId argument, relying solely on
        // CompanyScope) was dangerous in an unauthenticated context: with no authenticated
        // user, CompanyScope is a no-op (app/Scopes/CompanyScope.php:24, `if (auth()->hasUser())`),
        // so the unscoped call below - which is what an unauthenticated request actually sees -
        // returns the platform-wide max (Company B's 9000), not Company A's 1.
        $this->assertSame(9000, Invoice::lastInvoiceNumber());
    }
}
