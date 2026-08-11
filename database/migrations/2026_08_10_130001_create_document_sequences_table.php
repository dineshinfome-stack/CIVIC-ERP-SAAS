<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase A numbering fix: a centralized, row-locked sequence allocator table.
 * See docs/erp/phase-a/numbering-design.md.
 *
 * Deliberately does NOT store prefix/separator/padding - those already exist
 * and are actively used in invoice_settings/purchase_settings; duplicating
 * them here would create a second, driftable source of truth for the same
 * formatting config. This table stores only the numeric allocation state.
 *
 * Purely additive: no existing table is touched by this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->integer('company_id')->unsigned();
            $table->foreign('company_id')->references('id')->on('companies')
                ->onDelete('cascade')->onUpdate('cascade');
            $table->string('document_type', 40);
            // 'default' sentinel, not nullable: a nullable column in a unique
            // index would allow multiple NULL rows for the same company+type,
            // the exact MySQL footgun already documented in Phase 0's GST/
            // tenant-isolation work. Not exercised with any other value in v1
            // (see numbering-design.md) - kept for future extensibility only.
            $table->string('series', 40)->default('default');
            // Unsigned, and the NEXT number to allocate (not the last-allocated
            // one) - a freshly-created row with next_number=1 correctly
            // allocates "1" on first use with no off-by-one special-casing.
            $table->unsignedInteger('next_number')->default(1);
            $table->timestamps();

            $table->unique(['company_id', 'document_type', 'series'], 'document_sequences_identity_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
    }
};
