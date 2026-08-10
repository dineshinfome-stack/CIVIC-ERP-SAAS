<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use App\Models\UserAuth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Entities\PurchaseVendorCredit;
use Modules\Purchase\Entities\PurchaseVendorCreditItemImage;
use Modules\Purchase\Entities\PurchaseVendorItem;
use Modules\Purchase\Http\Controllers\VendorCreditController;
use Modules\Purchase\Observers\PurchaseVendorCreditObserver;
use Tests\TestCase;

/**
 * Regression tests for the Phase 0 tenant-isolation fix to purchase_vendor_items
 * (docs/erp/phase-0/tenant-isolation-audit.md, finding C1).
 *
 * These call the real fixed classes (Modules\Purchase\Http\Controllers\VendorCreditController,
 * Modules\Purchase\Observers\PurchaseVendorCreditObserver) directly rather than through a full
 * authenticated HTTP route. Driving this through the real routes would additionally require
 * standing up this company's Purchase-module license/subscription state
 * (User::getModulesAttribute() -> user_modules() -> ModuleSetting, gated by
 * abort_403(...) in VendorCreditController's constructor middleware closure) - that gate is
 * controller *middleware*, which Laravel only invokes via the route-dispatch pipeline, not on
 * a plain `new VendorCreditController()`, so calling the controller/observer methods directly
 * exercises the exact same fixed query logic without needing to fabricate that unrelated
 * subscription state. Documented here per the same "disproportionate scaffolding" allowance
 * used in tests/Feature/InvoiceNumberingTenantScopingTest.php.
 */
class PurchaseVendorItemTenantIsolationTest extends TestCase
{
    use DatabaseTransactions;

    private User $companyAUser;
    private UserAuth $companyAUserAuth;
    private int $companyAId;
    private Company $companyB;

    /**
     * PurchaseVendorCreditObserver's item-reconciliation code (the code under test in this
     * file) is gated by !isRunningInConsoleOrSeeding(), i.e. it's skipped whenever
     * app()->runningInConsole() is true - which PHPUnit's CLI process always is. Reflection
     * override, scoped to this test's own Application instance only (a fresh one boots per
     * test), so it never affects other tests or global test-env behavior.
     */
    private function forceRunningInConsole(bool $value): void
    {
        $property = new \ReflectionProperty(get_class($this->app), 'isRunningInConsole');
        $property->setAccessible(true);
        $property->setValue($this->app, $value);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyAUser = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyAUserAuth = UserAuth::findOrFail($this->companyAUser->user_auth_id);
        $this->companyAId = $this->companyAUser->company_id;

        $this->companyB = Company::create([
            'company_name' => 'Phase0 PVI Isolation Test Company B',
            'company_email' => 'phase0-pvi-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
    }

    /** Builds a vendor + vendor credit + item, all forceFilled to a specific company_id. */
    private function makeVendorCreditWithItem(int $companyId, string $itemName): PurchaseVendorItem
    {
        $currency = Currency::withoutGlobalScopes()->where('company_id', $companyId)->first();

        if (!$currency) {
            $currency = new Currency();
            $currency->forceFill([
                'company_id' => $companyId,
                'currency_code' => 'USD',
                'name' => 'US Dollar',
                'currency_symbol' => '$',
            ]);
            $currency->save();
        }

        $vendor = PurchaseVendor::withoutEvents(function () use ($companyId, $currency) {
            $v = new PurchaseVendor();
            $v->forceFill([
                'company_id' => $companyId,
                'primary_name' => 'Phase0 Test Vendor ' . uniqid(),
                'currency_id' => $currency->id,
            ]);
            $v->save();

            return $v;
        });

        $credit = PurchaseVendorCredit::withoutEvents(function () use ($companyId, $vendor, $currency) {
            $c = new PurchaseVendorCredit();
            $c->forceFill([
                'company_id' => $companyId,
                'vendor_id' => $vendor->id,
                'currency_id' => $currency->id,
                'credit_note_no' => 'PHASE0-' . uniqid(),
                'sub_total' => 10,
                'total' => 10,
                'hash' => md5(microtime() . uniqid()),
            ]);
            $c->save();

            return $c;
        });

        $item = new PurchaseVendorItem();
        $item->forceFill([
            'company_id' => $companyId,
            'credit_id' => $credit->id,
            'item_name' => $itemName,
            'quantity' => 1,
            'unit_price' => 10,
            'amount' => 10,
        ]);
        $item->save();

        return $item;
    }

    public function test_company_a_cannot_read_company_bs_vendor_item_by_id(): void
    {
        $companyBItem = $this->makeVendorCreditWithItem($this->companyB->id, 'Company B Item');

        $this->actingAs($this->companyAUserAuth)->get('/');

        $this->assertNull(
            PurchaseVendorItem::find($companyBItem->id),
            'CompanyScope (now applied via HasCompany on PurchaseVendorItem) must hide Company B\'s item from a Company A session.'
        );
    }

    public function test_company_a_cannot_hijack_company_bs_item_via_update_reassignment(): void
    {
        $companyBItem = $this->makeVendorCreditWithItem($this->companyB->id, 'Company B Item');
        $companyBCreditId = $companyBItem->credit_id;

        $companyACredit = PurchaseVendorCredit::withoutGlobalScopes()
            ->find($this->makeVendorCreditWithItem($this->companyAId, 'placeholder')->credit_id);

        $this->actingAs($this->companyAUserAuth);

        // Simulates the exact request shape PurchaseVendorCreditObserver::updated() reads:
        // an attacker-controlled item_ids array naming another company's real item id.
        request()->merge([
            'bill_id' => 1,
            'item_name' => ['Hijacked name'],
            'item_summary' => ['x'],
            'hsn_sac_code' => [null],
            'taxes' => [null],
            'quantity' => [1],
            'unit_id' => [null],
            'product_id' => [null],
            'cost_per_item' => [10],
            'amount' => [10],
            'invoice_item_image' => [],
            'invoice_item_image_url' => [],
            'item_ids' => [$companyBItem->id],
        ]);

        // PurchaseVendorCreditObserver::updated()'s entire item-reconciliation block (the
        // code under test here) is gated by !isRunningInConsoleOrSeeding(), which is true
        // for any CLI process including a PHPUnit run - app()->runningInConsole() would
        // otherwise make this test silently exercise nothing. Scoped to this test only
        // (a fresh Application boots per test), not a global env change.
        $this->forceRunningInConsole(false);

        $observer = new PurchaseVendorCreditObserver();
        $observer->updated($companyACredit);

        $companyBItem->refresh();
        $this->assertSame(
            $companyBCreditId,
            $companyBItem->credit_id,
            'Company B\'s item must not be reassigned to Company A\'s vendor credit.'
        );
        $this->assertNotSame('Hijacked name', $companyBItem->item_name);

        // The fixed code path must fall through to creating a NEW item under Company A's
        // credit instead of silently doing nothing.
        $this->assertDatabaseHas('purchase_vendor_items', [
            'credit_id' => $companyACredit->id,
            'company_id' => $this->companyAId,
            'item_name' => 'Hijacked name',
        ]);
    }

    public function test_delete_credit_item_image_route_rejects_get(): void
    {
        // The route was GET (no CSRF protection, triggerable by a plain link/image
        // tag) despite being a state-changing delete action - fixed to POST as part
        // of the C1 review. A GET request must no longer reach the controller at all.
        $companyAItem = $this->makeVendorCreditWithItem($this->companyAId, 'Company A Item');
        $companyAImage = PurchaseVendorCreditItemImage::create([
            'vendor_item_id' => $companyAItem->id,
            'filename' => 'own.pdf',
            'hashname' => 'phase0-test-route-verb-nonexistent-file.pdf',
        ]);

        $response = $this->actingAs($this->companyAUserAuth)
            ->get(route('vendor-credits.delete-image', ['invoice_item_id' => $companyAItem->id]));

        // No route in this application matches GET vendor-credits/delete-image any more
        // (only POST is registered), so Laravel's router rejects it before the request
        // ever reaches the controller - confirmed 404 in this app/router configuration.
        // What matters functionally, and what the second assertion proves, is that the
        // GET request never reaches deleteCreditItemImage() and never deletes anything.
        $response->assertStatus(404);
        $this->assertDatabaseHas('purchase_vendor_credit_item_images', ['id' => $companyAImage->id]);
    }

    public function test_delete_credit_item_image_does_not_delete_company_bs_image(): void
    {
        $companyBItem = $this->makeVendorCreditWithItem($this->companyB->id, 'Company B Item');
        $companyBImage = PurchaseVendorCreditItemImage::create([
            'vendor_item_id' => $companyBItem->id,
            'filename' => 'secret.pdf',
            'hashname' => 'phase0-test-nonexistent-file.pdf',
            'external_link' => 'https://example.com/should-not-be-deleted.pdf',
        ]);

        $this->actingAs($this->companyAUserAuth);
        request()->merge(['invoice_item_id' => $companyBItem->id]);

        $controller = new VendorCreditController();
        $controller->deleteCreditItemImage(request());

        $this->assertDatabaseHas('purchase_vendor_credit_item_images', ['id' => $companyBImage->id]);
    }

    public function test_delete_credit_item_image_deletes_own_companys_image(): void
    {
        $companyAItem = $this->makeVendorCreditWithItem($this->companyAId, 'Company A Item');
        $companyAImage = PurchaseVendorCreditItemImage::create([
            'vendor_item_id' => $companyAItem->id,
            'filename' => 'own.pdf',
            'hashname' => 'phase0-test-own-nonexistent-file.pdf',
            'external_link' => 'https://example.com/own-file.pdf',
        ]);

        $this->actingAs($this->companyAUserAuth);
        request()->merge(['invoice_item_id' => $companyAItem->id]);

        $controller = new VendorCreditController();
        $controller->deleteCreditItemImage(request());

        $this->assertDatabaseMissing('purchase_vendor_credit_item_images', ['id' => $companyAImage->id]);
    }

    public function test_company_scope_excludes_other_companies_items_from_listing(): void
    {
        $this->makeVendorCreditWithItem($this->companyAId, 'Company A visible item');
        $this->makeVendorCreditWithItem($this->companyB->id, 'Company B hidden item');

        $this->actingAs($this->companyAUserAuth)->get('/');

        $names = PurchaseVendorItem::pluck('item_name')->all();

        $this->assertContains('Company A visible item', $names);
        $this->assertNotContains('Company B hidden item', $names);
    }

    public function test_new_item_is_stamped_with_the_active_companys_id(): void
    {
        $companyACredit = PurchaseVendorCredit::withoutGlobalScopes()
            ->find($this->makeVendorCreditWithItem($this->companyAId, 'placeholder')->credit_id);

        $this->actingAs($this->companyAUserAuth)->get('/');

        $item = new PurchaseVendorItem();
        $item->credit_id = $companyACredit->id;
        $item->item_name = 'Same-company create';
        $item->quantity = 1;
        $item->unit_price = 5;
        $item->amount = 5;
        $item->save();

        $this->assertSame($this->companyAId, $item->company_id);
    }

    public function test_observer_does_not_overwrite_an_explicitly_set_company_id(): void
    {
        // A console/data-repair tool (or this test's own fixture builder) may need to
        // create an item for a SPECIFIC company regardless of whatever company() the
        // active session happens to resolve to. The observer must respect that
        // explicit intent rather than blindly stamping the active session's company -
        // see PurchaseVendorItemObserver's is_null($item->company_id) guard.
        $companyBCredit = PurchaseVendorCredit::withoutGlobalScopes()
            ->find($this->makeVendorCreditWithItem($this->companyB->id, 'placeholder')->credit_id);

        // Act as Company A, but explicitly build an item for Company B.
        $this->actingAs($this->companyAUserAuth)->get('/');

        $item = new PurchaseVendorItem();
        $item->forceFill([
            'company_id' => $this->companyB->id,
            'credit_id' => $companyBCredit->id,
            'item_name' => 'Explicit company B item',
            'quantity' => 1,
            'unit_price' => 5,
            'amount' => 5,
        ]);
        $item->save();

        $this->assertSame(
            $this->companyB->id,
            $item->company_id,
            'An explicitly-set company_id must survive - the observer must not overwrite it with the active session company.'
        );
    }
}
