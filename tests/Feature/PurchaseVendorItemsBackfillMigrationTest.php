<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Purchase\Entities\PurchaseVendor;
use Modules\Purchase\Entities\PurchaseVendorCredit;
use Tests\TestCase;

/**
 * Regression tests for the two Phase 0 tenant-isolation migrations (see
 * docs/erp/phase-0/tenant-isolation-audit.md, finding C1):
 *   Modules/Purchase/Database/Migrations/2026_08_10_120001_add_nullable_company_id_to_purchase_vendor_items_table.php
 *   Modules/Purchase/Database/Migrations/2026_08_10_120002_backfill_and_enforce_company_id_on_purchase_vendor_items_table.php
 *
 * These directly instantiate and run the second migration's up()/down(), the same
 * technique used to run `php artisan migrate` under the hood, so this is testing the
 * real migration file - not a reimplementation of its logic.
 *
 * NOT wrapped in DatabaseTransactions: the migration under test runs DDL (ALTER TABLE),
 * which MySQL auto-commits regardless of any surrounding transaction (this was
 * discovered the hard way while writing the migration itself - see its
 * $withinTransaction = false and accompanying comment). A DatabaseTransactions rollback
 * would silently fail to undo anything past that point. Instead, this test explicitly
 * restores purchase_vendor_items to its normal (backfilled, NOT NULL, foreign-keyed)
 * state before finishing, and cleans up its own fixture rows in tearDown().
 */
class PurchaseVendorItemsBackfillMigrationTest extends TestCase
{
    private const MIGRATION_2_PATH = __DIR__ . '/../../Modules/Purchase/Database/Migrations/'
        . '2026_08_10_120002_backfill_and_enforce_company_id_on_purchase_vendor_items_table.php';

    private array $createdCompanyIds = [];
    private array $createdCreditIds = [];

    protected function tearDown(): void
    {
        // Make absolutely sure the table is left in its normal, fully-migrated state
        // (NOT NULL company_id + foreign key) even if an assertion above failed mid-test.
        if (Schema::hasColumn('purchase_vendor_items', 'company_id')) {
            $stillNullable = collect(DB::select("SHOW COLUMNS FROM purchase_vendor_items LIKE 'company_id'"))
                ->first()?->Null === 'YES';

            if ($stillNullable) {
                DB::table('purchase_vendor_items')->whereNull('company_id')->delete();
                $this->runMigrationUp();
            }
        }

        DB::table('purchase_vendor_credits')->whereIn('id', $this->createdCreditIds)->delete();
        DB::table('purchase_vendors')->whereIn('company_id', $this->createdCompanyIds)->delete();
        // No explicit `currencies` cleanup: currencies.company_id has
        // ON DELETE CASCADE, so it is removed automatically by the
        // Company::delete() below. Deliberately not a raw
        // DB::table('currencies')->whereIn('company_id', ...)->delete() -
        // beyond bypassing CompanyObserver (see the comment below),
        // bulk-deleting currencies by the company_id foreign-key column
        // while this company also owns a Phase 1A row (warehouses/
        // inventory_settings, RESTRICT FKs on the same company_id ->
        // companies.id parent) triggers a confirmed MariaDB 10.4.32
        // InnoDB quirk: SQLSTATE 23000/1451 "cannot delete a parent row"
        // misattributed to the unrelated RESTRICT constraint, even
        // though companies itself is never touched. Deleting by primary
        // key - either Currency::destroy($id) as the real
        // CurrencySettingController::destroy() does, or letting
        // Company::delete()'s own CASCADE remove the row, as here - does
        // not exhibit this. Confirmed empirically during Phase 1A UI/
        // regression verification, not deduced from documentation.
        //
        // Company::delete() per row (not a bulk query-builder delete) so
        // CompanyObserver::deleting() fires for each and cleans up the
        // inventory_settings row Phase 1A now creates for every company -
        // a raw/bulk DB::table('companies')->delete() bypasses that
        // observer and is rejected by inventory_settings' RESTRICT
        // foreign key (docs/erp/phase-1/proposed-architecture.md §14d).
        \App\Models\Company::withoutGlobalScopes()->whereIn('id', $this->createdCompanyIds)->get()->each->delete();

        parent::tearDown();
    }

    private function loadMigration(): object
    {
        return require self::MIGRATION_2_PATH;
    }

    private function runMigrationUp(): void
    {
        $this->loadMigration()->up();
    }

    private function runMigrationDown(): void
    {
        $this->loadMigration()->down();
    }

    private function makeCompanyWithVendorCredit(): PurchaseVendorCredit
    {
        $company = Company::create([
            'company_name' => 'Phase0 Backfill Test Co ' . uniqid(),
            'company_email' => 'phase0-backfill-' . uniqid() . '@example.com',
            'address' => 'Test address',
            'before_days' => 0,
            'after_days' => 0,
            'allow_client_signup' => 0,
            'admin_client_signup_approval' => 0,
        ]);
        $this->createdCompanyIds[] = $company->id;

        $currency = new Currency();
        $currency->forceFill([
            'company_id' => $company->id,
            'currency_code' => 'USD',
            'currency_name' => 'US Dollar',
            'currency_symbol' => '$',
        ]);
        $currency->save();

        $vendor = PurchaseVendor::withoutEvents(function () use ($company, $currency) {
            $v = new PurchaseVendor();
            $v->forceFill([
                'company_id' => $company->id,
                'primary_name' => 'Phase0 Backfill Vendor',
                'currency_id' => $currency->id,
            ]);
            $v->save();

            return $v;
        });

        $credit = PurchaseVendorCredit::withoutEvents(function () use ($company, $vendor, $currency) {
            $c = new PurchaseVendorCredit();
            $c->forceFill([
                'company_id' => $company->id,
                'vendor_id' => $vendor->id,
                'currency_id' => $currency->id,
                'credit_note_no' => 'PHASE0-BACKFILL-' . uniqid(),
                'sub_total' => 10,
                'total' => 10,
                'hash' => md5(microtime() . uniqid()),
            ]);
            $c->save();

            return $c;
        });
        $this->createdCreditIds[] = $credit->id;

        return $credit;
    }

    public function test_backfill_assigns_the_correct_company_from_the_parent_credit(): void
    {
        $credit = $this->makeCompanyWithVendorCredit();

        $this->runMigrationDown();

        $itemId = DB::table('purchase_vendor_items')->insertGetId([
            'credit_id' => $credit->id,
            'item_name' => 'Backfill test item',
            'quantity' => 1,
            'unit_price' => 10,
            'amount' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->runMigrationUp();

        $this->assertSame(
            $credit->company_id,
            DB::table('purchase_vendor_items')->where('id', $itemId)->value('company_id'),
            'Backfill must assign company_id from the item\'s parent purchase_vendor_credits row.'
        );

        DB::table('purchase_vendor_items')->where('id', $itemId)->delete();
    }

    public function test_ambiguous_row_halts_the_migration_before_enforcing_not_null(): void
    {
        $credit = $this->makeCompanyWithVendorCredit();

        $this->runMigrationDown();

        // A resolvable row (should get backfilled) alongside a genuinely ambiguous one
        // (credit_id is null - nothing to derive company_id from).
        $resolvableItemId = DB::table('purchase_vendor_items')->insertGetId([
            'credit_id' => $credit->id,
            'item_name' => 'Resolvable item',
            'quantity' => 1,
            'unit_price' => 10,
            'amount' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ambiguousItemId = DB::table('purchase_vendor_items')->insertGetId([
            'credit_id' => null,
            'item_name' => 'Ambiguous item',
            'quantity' => 1,
            'unit_price' => 10,
            'amount' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $thrown = null;
        try {
            $this->runMigrationUp();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'Migration must throw when an ambiguous row exists, not silently proceed.');
        $this->assertStringContainsString((string) $ambiguousItemId, $thrown->getMessage());
        // Never expose row content (item_name/amount/taxes) in the halt message - only
        // the numeric id, which is not sensitive.
        $this->assertStringNotContainsString('Ambiguous item', $thrown->getMessage());

        // The resolvable row WAS backfilled (the migration doesn't withhold progress on
        // rows it *can* resolve just because a sibling row is ambiguous)...
        $this->assertSame(
            $credit->company_id,
            DB::table('purchase_vendor_items')->where('id', $resolvableItemId)->value('company_id')
        );
        // ...but the ambiguous row was left alone - never deleted, never guessed.
        $this->assertNull(DB::table('purchase_vendor_items')->where('id', $ambiguousItemId)->value('company_id'));
        $this->assertDatabaseHas('purchase_vendor_items', ['id' => $ambiguousItemId, 'item_name' => 'Ambiguous item']);

        // And, critically: since an ambiguous row existed, the column must NOT have been
        // pushed to NOT NULL and the foreign key must NOT have been added.
        $columnIsNullable = collect(DB::select("SHOW COLUMNS FROM purchase_vendor_items LIKE 'company_id'"))
            ->first()?->Null === 'YES';
        $this->assertTrue($columnIsNullable, 'company_id must remain nullable while an ambiguous row exists.');

        $fkExists = DB::table(DB::raw('information_schema.TABLE_CONSTRAINTS'))
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', 'purchase_vendor_items')
            ->where('CONSTRAINT_NAME', 'purchase_vendor_items_company_id_foreign')
            ->exists();
        $this->assertFalse($fkExists, 'The foreign key must not be added while an ambiguous row exists.');

        // Now resolve the ambiguity and confirm a clean re-run succeeds (proves the
        // migration is safely re-runnable, as documented in its own halt message).
        DB::table('purchase_vendor_items')->where('id', $ambiguousItemId)->delete();
        $this->runMigrationUp();

        $columnIsNullableAfterFix = collect(DB::select("SHOW COLUMNS FROM purchase_vendor_items LIKE 'company_id'"))
            ->first()?->Null === 'YES';
        $this->assertFalse($columnIsNullableAfterFix, 'company_id must be NOT NULL once every row is resolvable.');

        DB::table('purchase_vendor_items')->where('id', $resolvableItemId)->delete();
    }
}
