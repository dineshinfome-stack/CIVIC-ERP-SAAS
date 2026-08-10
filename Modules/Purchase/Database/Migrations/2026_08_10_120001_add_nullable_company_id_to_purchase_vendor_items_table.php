<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 0 tenant-isolation fix (step 1 of 2): purchase_vendor_items has no company_id
 * column at all today, so it cannot be scoped by the app's HasCompany/CompanyScope
 * mechanism the way every other top-level ERP table is. See
 * docs/erp/phase-0/tenant-isolation-audit.md, finding C1.
 *
 * This migration only adds the column (nullable, so it's safe on a table that may
 * already contain rows) and its index. Backfilling existing rows and enforcing
 * NOT NULL + the foreign key happen in the next migration, after backfill safety
 * has been verified - never in the same step, so a partially-backfillable table
 * never gets a NOT NULL constraint slapped onto it blind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_vendor_items', function (Blueprint $table) {
            $table->integer('company_id')->unsigned()->nullable()->after('id');
        });

        // Composite, not a bare company_id index: the dominant query shape this
        // fix introduces is "items belonging to this company's vendor credit"
        // (company_id + credit_id together), matching the pattern used in
        // VendorCreditController::show()/domPdfObjectForDownload() and the
        // observer's update-reconciliation loop.
        Schema::table('purchase_vendor_items', function (Blueprint $table) {
            $table->index(['company_id', 'credit_id'], 'purchase_vendor_items_company_id_credit_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_vendor_items', function (Blueprint $table) {
            $table->dropIndex('purchase_vendor_items_company_id_credit_id_index');
            $table->dropColumn('company_id');
        });
    }
};
