<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

/**
 * Phase A Task 4 remediation review point 3 (docs/erp/phase-a/posting-audit.md):
 * a durable, queryable record of every deferred external/file operation this
 * phase introduced (PO item-image upload, invoice QuickBooks sync, invoice
 * Google Calendar sync) - the DB row this migration creates for each
 * operation exists BEFORE the actual external call is attempted (written
 * inside the same transaction as the financial document it belongs to), so
 * a process crash between that commit and the queue worker picking up the
 * job cannot silently lose the operation - it is still sitting here,
 * status='pending', findable and retryable, not just gone.
 *
 * subject_type + subject_id identify what the operation is about (e.g.
 * 'purchase_item' + a purchase_items.id, or 'invoice' + an invoices.id) -
 * kept generic/polymorphic-shaped rather than one FK per operation type,
 * since the three operations point at different parent tables and this
 * table's job is bookkeeping, not referential integrity (the real FK
 * relationships already exist on the actual documents).
 *
 * UNIQUE(company_id, operation, subject_type, subject_id) is the
 * idempotency backbone: a job for a given operation+subject can only ever
 * have one row, so re-dispatching (deliberately, or via Laravel's own
 * queue retry) always resolves back to the SAME row rather than creating a
 * second one - the row's own status/attempts/external_id is what retries
 * check and update, never a fresh insert.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_operations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->string('operation', 60);
            $table->string('subject_type', 60);
            $table->unsignedBigInteger('subject_id');
            $table->enum('status', ['pending', 'succeeded', 'failed'])->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->string('external_id')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'operation', 'subject_type', 'subject_id'], 'external_operations_unique_subject');
            $table->index('status');

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('cascade')->onUpdate('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_operations');
    }
};
