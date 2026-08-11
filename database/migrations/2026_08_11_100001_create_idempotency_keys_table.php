<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * Phase A Task 5 (docs/erp/phase-a/idempotency-design.md): a generic,
 * reusable idempotency-key store for posting/conversion actions that have
 * no natural "source document" to lock against (unlike order completion or
 * estimate acceptance, which dedupe against their own order_id/estimate_id
 * - see Task 4). Used by IdempotencyService for: normal invoice creation,
 * purchase-bill creation, credit-note creation, vendor-credit application,
 * vendor-payment allocation, and manual payment entry.
 *
 * UNIQUE(company_id, scope, idempotency_key) is the primary guarantee: two
 * requests racing for the same key can never both create a "processing" row
 * - InnoDB serializes the second INSERT behind the first until it commits
 * or rolls back (the same duplicate-key-retry pattern already proven for
 * DocumentNumberService and PurchaseOrderObserver's stock-adjustment fix).
 * A rolled-back attempt (the wrapping transaction failed) leaves no row at
 * all, so the same key can be retried cleanly afterward.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->string('scope', 60);
            $table->string('idempotency_key', 191);
            $table->char('payload_fingerprint', 64);
            $table->enum('status', ['processing', 'completed'])->default('processing');
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('response')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'scope', 'idempotency_key'], 'idempotency_keys_unique_key');
            $table->index(['subject_type', 'subject_id']);

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade')->onUpdate('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
