<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1A (docs/erp/phase-1/proposed-schema.md): company-scoped
 * warehouse masters. Schema only - this migration inserts no rows for
 * any existing company; per-company warehouse creation is exclusively
 * the guarded `inventory:prepare-company` command's job
 * (docs/erp/phase-1/proposed-architecture.md §14b), never a migration
 * side effect.
 *
 * Tenant invariant: `company_id` is a real, explicit column (not only
 * inferred through a relation), and this table exposes
 * UNIQUE(company_id, id) so every Phase 1A/1B child table can declare a
 * composite foreign key against it - a child row referencing a
 * warehouse belonging to a different company is structurally impossible
 * at the database layer, not just checked in application code.
 *
 * Deletion invariant: no ON DELETE CASCADE from `companies` to this
 * table (RESTRICT instead) - a company with any warehouse referenced by
 * ledger history (Phase 1B+) can never have that history silently
 * destroyed by an ordinary company deletion. See
 * app/Observers/CompanyObserver.php's deletion-compatibility handling
 * for how this is kept compatible with existing SaaS company deletion.
 *
 * No `is_default` column: `inventory_settings.default_warehouse_id` is
 * the sole authoritative company default (docs/erp/phase-1/proposed-architecture.md
 * §5a) - two independent fields recording the same fact would
 * eventually drift.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->string('code', 50);
            $table->string('name', 191);
            $table->string('address_line', 255)->nullable();
            // Forward-compatible only - no GST registration table exists
            // in this phase; no FK is declared until whichever future
            // phase creates the referenced table.
            $table->unsignedBigInteger('gst_registration_id')->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->unsignedInteger('added_by')->nullable();
            $table->unsignedInteger('last_updated_by')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('restrict');
            $table->foreign('added_by')->references('id')->on('users')->onDelete('set null');
            $table->foreign('last_updated_by')->references('id')->on('users')->onDelete('set null');

            $table->unique(['company_id', 'code'], 'warehouses_company_id_code_unique');
            $table->unique(['company_id', 'id'], 'warehouses_company_id_id_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouses');
    }
};
