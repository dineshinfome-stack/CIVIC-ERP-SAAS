<?php

namespace Tests\Feature;

use App\Models\AcceptEstimate;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase A Task 4 remediation review point 1 (docs/erp/phase-a/posting-audit.md):
 * proves the four new unique constraints introduced in Task 4 (invoices.
 * order_id, payments.idempotency_key, invoices.estimate_id, accept_estimates.
 * estimate_id) are company-scoped composite constraints
 * (company_id, <column>), not plain single-column ones - a plain
 * single-column constraint would incorrectly reject two different
 * companies legitimately using the same order_id/estimate_id/
 * idempotency_key value (a real, reachable case: these ids are drawn from
 * global, cross-company auto-increment sequences, not per-company ones),
 * while a company-scoped one correctly allows that and still rejects a
 * genuine same-company duplicate.
 *
 * All four constraints are exercised via direct DB::table()->insert() calls
 * (bypassing Eloquent/observers entirely, matching the existing style of
 * OrderCompletionAtomicityTest's and EstimateAcceptanceAtomicityTest's own
 * direct-duplicate-insert tests) - this is a schema-level proof, not a
 * proof of any particular controller's behavior (those are covered by each
 * item's own atomicity/concurrency tests).
 */
class TenantScopedUniqueConstraintsTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyAId;
    private User $admin;
    private ?Company $companyB = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->companyAId = $this->admin->company_id;
        session(['user' => $this->admin, 'company' => Company::findOrFail($this->companyAId)]);
    }

    private function makeCompanyB(): Company
    {
        if ($this->companyB) {
            return $this->companyB;
        }

        return $this->companyB = Company::create([
            'company_name' => 'Task 4 Remediation Company B ' . uniqid(),
            'company_email' => 'task4-remediation-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
    }

    private function baseInvoiceAttributes(int $companyId, string $invoiceNumber): array
    {
        return [
            'company_id' => $companyId,
            'client_id' => $this->admin->id,
            'invoice_number' => $invoiceNumber,
            'original_invoice_number' => (string) random_int(100000, 999999),
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'sub_total' => 10,
            'total' => 10,
            'status' => 'unpaid',
            'hash' => md5(microtime() . uniqid()),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    // --- invoices.(company_id, order_id) ---

    public function test_two_companies_can_each_have_an_invoice_pointing_at_the_same_order_id(): void
    {
        $companyB = $this->makeCompanyB();
        $currencyId = Currency::where('company_id', $this->companyAId)->value('id') ?? Currency::first()->id;

        // A single real Order row (FK target for order_id) - deliberately
        // reused as the order_id value for BOTH invoices below. In real
        // usage an order only ever belongs to one company, but the
        // constraint's job is purely mechanical: prove it scopes by
        // company_id, not that cross-company order references are a
        // supported business flow.
        $order = Order::create([
            'company_id' => $this->companyAId,
            'client_id' => $this->admin->id,
            'currency_id' => $currencyId,
            'order_date' => now()->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'pending',
        ]);

        DB::table('invoices')->insert(array_merge(
            $this->baseInvoiceAttributes($this->companyAId, 'TENANT-A-ORDER-' . uniqid()),
            ['order_id' => $order->id]
        ));

        // Must NOT throw - a different company using the same order_id is
        // not a same-tenant duplicate.
        DB::table('invoices')->insert(array_merge(
            $this->baseInvoiceAttributes($companyB->id, 'TENANT-B-ORDER-' . uniqid()),
            ['order_id' => $order->id]
        ));

        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('company_id', $this->companyAId)->where('order_id', $order->id)->count());
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('company_id', $companyB->id)->where('order_id', $order->id)->count());
    }

    public function test_the_same_company_still_cannot_have_two_invoices_for_the_same_order_id(): void
    {
        $currencyId = Currency::where('company_id', $this->companyAId)->value('id') ?? Currency::first()->id;

        $order = Order::create([
            'company_id' => $this->companyAId,
            'client_id' => $this->admin->id,
            'currency_id' => $currencyId,
            'order_date' => now()->toDateString(),
            'sub_total' => 100,
            'total' => 100,
            'status' => 'pending',
        ]);

        DB::table('invoices')->insert(array_merge(
            $this->baseInvoiceAttributes($this->companyAId, 'TENANT-A-DUP-ORDER-1-' . uniqid()),
            ['order_id' => $order->id]
        ));

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('invoices')->insert(array_merge(
            $this->baseInvoiceAttributes($this->companyAId, 'TENANT-A-DUP-ORDER-2-' . uniqid()),
            ['order_id' => $order->id]
        ));
    }

    // --- payments.(company_id, idempotency_key) ---

    public function test_two_companies_can_each_have_a_payment_with_the_same_idempotency_key(): void
    {
        $companyB = $this->makeCompanyB();
        $key = 'tenant-test-key-' . uniqid();

        DB::table('payments')->insert([
            'company_id' => $this->companyAId,
            'idempotency_key' => $key,
            'amount' => 10,
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Must NOT throw.
        DB::table('payments')->insert([
            'company_id' => $companyB->id,
            'idempotency_key' => $key,
            'amount' => 10,
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(1, Payment::withoutGlobalScopes()->where('company_id', $this->companyAId)->where('idempotency_key', $key)->count());
        $this->assertSame(1, Payment::withoutGlobalScopes()->where('company_id', $companyB->id)->where('idempotency_key', $key)->count());
    }

    public function test_the_same_company_still_cannot_have_two_payments_with_the_same_idempotency_key(): void
    {
        $key = 'tenant-test-dup-key-' . uniqid();

        DB::table('payments')->insert([
            'company_id' => $this->companyAId,
            'idempotency_key' => $key,
            'amount' => 10,
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('payments')->insert([
            'company_id' => $this->companyAId,
            'idempotency_key' => $key,
            'amount' => 20,
            'status' => 'complete',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // --- invoices.(company_id, estimate_id) ---

    private function makeEstimate(int $companyId): Estimate
    {
        $currencyId = Currency::where('company_id', $companyId)->value('id') ?? Currency::first()->id;

        return Estimate::withoutEvents(fn () => Estimate::create([
            'company_id' => $companyId,
            'client_id' => $this->admin->id,
            'estimate_number' => 'TENANT-EST-' . uniqid(),
            'valid_till' => now()->addDays(30)->toDateString(),
            'sub_total' => 100,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 100,
            'currency_id' => $currencyId,
            'status' => 'sent',
        ]));
    }

    public function test_two_companies_can_each_have_an_invoice_pointing_at_the_same_estimate_id(): void
    {
        $companyB = $this->makeCompanyB();
        $estimate = $this->makeEstimate($this->companyAId);

        DB::table('invoices')->insert(array_merge(
            $this->baseInvoiceAttributes($this->companyAId, 'TENANT-A-EST-' . uniqid()),
            ['estimate_id' => $estimate->id]
        ));

        // Must NOT throw.
        DB::table('invoices')->insert(array_merge(
            $this->baseInvoiceAttributes($companyB->id, 'TENANT-B-EST-' . uniqid()),
            ['estimate_id' => $estimate->id]
        ));

        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('company_id', $this->companyAId)->where('estimate_id', $estimate->id)->count());
        $this->assertSame(1, Invoice::withoutGlobalScopes()->where('company_id', $companyB->id)->where('estimate_id', $estimate->id)->count());
    }

    public function test_the_same_company_still_cannot_have_two_invoices_for_the_same_estimate_id(): void
    {
        $estimate = $this->makeEstimate($this->companyAId);

        DB::table('invoices')->insert(array_merge(
            $this->baseInvoiceAttributes($this->companyAId, 'TENANT-A-DUP-EST-1-' . uniqid()),
            ['estimate_id' => $estimate->id]
        ));

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('invoices')->insert(array_merge(
            $this->baseInvoiceAttributes($this->companyAId, 'TENANT-A-DUP-EST-2-' . uniqid()),
            ['estimate_id' => $estimate->id]
        ));
    }

    // --- accept_estimates.(company_id, estimate_id) ---

    public function test_two_companies_can_each_have_an_acceptance_row_for_the_same_estimate_id(): void
    {
        $companyB = $this->makeCompanyB();
        $estimate = $this->makeEstimate($this->companyAId);

        DB::table('accept_estimates')->insert([
            'company_id' => $this->companyAId,
            'estimate_id' => $estimate->id,
            'full_name' => 'Company A Signer',
            'email' => 'a-signer@example.com',
            'signature' => 'sig-a.jpg',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Must NOT throw.
        DB::table('accept_estimates')->insert([
            'company_id' => $companyB->id,
            'estimate_id' => $estimate->id,
            'full_name' => 'Company B Signer',
            'email' => 'b-signer@example.com',
            'signature' => 'sig-b.jpg',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(1, AcceptEstimate::where('company_id', $this->companyAId)->where('estimate_id', $estimate->id)->count());
        $this->assertSame(1, AcceptEstimate::where('company_id', $companyB->id)->where('estimate_id', $estimate->id)->count());
    }

    public function test_the_same_company_still_cannot_have_two_acceptance_rows_for_the_same_estimate_id(): void
    {
        $estimate = $this->makeEstimate($this->companyAId);

        DB::table('accept_estimates')->insert([
            'company_id' => $this->companyAId,
            'estimate_id' => $estimate->id,
            'full_name' => 'First Signer',
            'email' => 'first@example.com',
            'signature' => 'sig-one.jpg',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('accept_estimates')->insert([
            'company_id' => $this->companyAId,
            'estimate_id' => $estimate->id,
            'full_name' => 'Second Signer',
            'email' => 'second@example.com',
            'signature' => 'sig-two.jpg',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // --- estimates.(company_id, estimate_number) - Phase A.1
    // (docs/erp/phase-a1/estimate-numbering-audit.md "Headline correction"):
    // this constraint already existed before Phase A.1 (added by
    // 2022_09_01_000000_add_company_id_in_all_table.php, predating Phase A
    // entirely) - these tests prove its actual live behavior directly
    // against the schema, the same way this file already does for every
    // other tenant-scoped constraint, rather than just trusting the
    // corrected documentation.

    private function baseEstimateAttributes(int $companyId, string $estimateNumber): array
    {
        return [
            'company_id' => $companyId,
            'client_id' => $this->admin->id,
            'estimate_number' => $estimateNumber,
            'original_estimate_number' => $estimateNumber,
            'valid_till' => now()->addDays(30)->toDateString(),
            'sub_total' => 100,
            'discount' => 0,
            'discount_type' => 'fixed',
            'total' => 100,
            'status' => 'waiting',
            'send_status' => 0,
            'calculate_tax' => 'after_discount',
            'hash' => md5(microtime() . uniqid()),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    public function test_two_companies_can_each_use_the_same_estimate_number(): void
    {
        $companyB = $this->makeCompanyB();
        $number = 'TENANT-SHARED-EST-' . uniqid();

        DB::table('estimates')->insert($this->baseEstimateAttributes($this->companyAId, $number));

        // Must NOT throw - the whole point of a composite (company_id,
        // estimate_number) constraint.
        DB::table('estimates')->insert($this->baseEstimateAttributes($companyB->id, $number));

        $this->assertSame(1, Estimate::withoutGlobalScopes()->where('company_id', $this->companyAId)->where('estimate_number', $number)->count());
        $this->assertSame(1, Estimate::withoutGlobalScopes()->where('company_id', $companyB->id)->where('estimate_number', $number)->count());
    }

    public function test_the_same_company_still_cannot_duplicate_an_estimate_number(): void
    {
        $number = 'TENANT-DUP-EST-' . uniqid();

        DB::table('estimates')->insert($this->baseEstimateAttributes($this->companyAId, $number));

        $this->expectException(\Illuminate\Database\QueryException::class);

        DB::table('estimates')->insert($this->baseEstimateAttributes($this->companyAId, $number));
    }

    /**
     * Task 5 requirement: "no unnecessary estimate-index migration exists" /
     * "the existing company-scoped index remains present through fresh
     * migration/rebuild" - Phase A.1 added no migration for this constraint
     * (it was already correct), so this simply confirms, by direct schema
     * inspection, that the index this whole test class exercises above is
     * exactly the one already-existing composite constraint - not a
     * Phase-A.1-introduced one, and not accidentally duplicated by one.
     */
    public function test_no_unnecessary_estimate_number_migration_exists_and_the_existing_composite_index_is_the_only_one(): void
    {
        $uniqueIndexes = collect(DB::select('SHOW INDEX FROM estimates WHERE Non_unique = 0'))
            ->pluck('Key_name')
            ->unique()
            ->values();

        $this->assertSame(
            ['PRIMARY', 'estimates_estimate_number_company_id_unique'],
            $uniqueIndexes->sort()->values()->all(),
            'Exactly one unique index besides PRIMARY should exist on estimates - the pre-existing composite constraint, not a new Phase A.1 one and not a duplicate of it.'
        );

        $columns = collect(DB::select("SHOW INDEX FROM estimates WHERE Key_name = 'estimates_estimate_number_company_id_unique'"))
            ->pluck('Column_name')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['company_id', 'estimate_number'], $columns);
    }
}
