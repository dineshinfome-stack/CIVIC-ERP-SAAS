<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use App\Models\UserAuth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Regression test for the tenant-isolation mechanism documented in
 * docs/erp/phase-0/tenant-isolation-audit.md (the "verified isolation controls" section).
 *
 * App\Scopes\CompanyScope (registered by App\Traits\HasCompany::booted()) automatically adds
 * WHERE company_id = <current company> to queries against HasCompany models, whenever
 * auth()->hasUser() is true. This proves that guarantee holds for two of the most
 * security-sensitive ERP models (Invoice, Product) when queried as an authenticated user of
 * a *different* company than the one that owns the data - i.e. that an authenticated
 * Company A user's plain Eloquent queries cannot see Company B's rows by default.
 */
class CompanyScopeTenantIsolationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_authenticated_company_a_user_cannot_see_company_bs_invoices_or_products(): void
    {
        $adminUser = User::where('email', 'admin@example.com')->firstOrFail();
        $adminUserAuth = UserAuth::findOrFail($adminUser->user_auth_id);
        $companyA = $adminUser->company_id;

        $companyB = Company::create([
            'company_name' => 'Phase0 Isolation Test Company B',
            'company_email' => 'phase0-isolation-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);

        $companyBInvoice = Invoice::withoutEvents(fn () => Invoice::create([
            'company_id' => $companyB->id,
            'invoice_number' => 'B-ISOLATION-TEST',
            'original_invoice_number' => '1',
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 10,
            'total' => 10,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
        ]));

        // forceFill: company_id isn't mass-assignable via Product::create() (not in
        // $fillable) - forceFill bypasses that guard for this direct fixture write.
        $companyBProduct = new Product();
        $companyBProduct->forceFill([
            'company_id' => $companyB->id,
            'name' => 'Phase0 Isolation Test Product B',
            'price' => '10',
        ])->save();

        $this->actingAs($adminUserAuth)->get('/'); // establishes the authenticated session/company context

        $this->assertNull(
            Invoice::find($companyBInvoice->id),
            'Company A session must not be able to load Company B\'s invoice via CompanyScope.'
        );
        $this->assertNull(
            Product::find($companyBProduct->id),
            'Company A session must not be able to load Company B\'s product via CompanyScope.'
        );
        $this->assertFalse(
            Invoice::where('id', $companyBInvoice->id)->exists(),
            'Company B\'s invoice must not appear in a Company A-scoped query at all.'
        );

        // Sanity check: the isolation is a real WHERE filter, not an accidental "no rows for
        // anyone" bug - Company B's own data is genuinely there and queryable without scoping.
        $this->assertDatabaseHas('invoices', ['id' => $companyBInvoice->id, 'company_id' => $companyB->id]);
        $this->assertDatabaseHas('products', ['id' => $companyBProduct->id, 'company_id' => $companyB->id]);
    }
}
