<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1A (docs/erp/phase-1/proposed-schema.md): company- and
 * warehouse-scoped bin masters. Schema only, empty on creation - see
 * the warehouses migration for the same principle.
 *
 * Tenant invariant: composite foreign key (company_id, warehouse_id) ->
 * warehouses(company_id, id) makes cross-company warehouse/bin pairing
 * structurally impossible at the database layer (docs/erp/phase-1/proposed-architecture.md
 * §6), not just prevented in application code.
 *
 * Default-bin invariant (§5b): `default_receiving_key`/
 * `default_shipping_key` are generated, stored columns equal to this
 * bin's own `warehouse_id` when the corresponding flag is 1, else NULL.
 * MariaDB permits unlimited NULLs in a unique index without collision,
 * so only the one flagged-on bin per warehouse (if any) ever
 * participates in the uniqueness check - "at most one default
 * receiving/shipping bin per warehouse" is enforced by the database
 * itself, not application code alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_bins', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('code', 50);
            $table->string('name', 191);
            $table->boolean('is_default_receiving')->default(false);
            $table->boolean('is_default_shipping')->default(false);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('restrict');
            $table->foreign(['company_id', 'warehouse_id'], 'warehouse_bins_company_id_warehouse_id_foreign')
                ->references(['company_id', 'id'])->on('warehouses')->onDelete('restrict');

            $table->unique(['company_id', 'warehouse_id', 'code'], 'warehouse_bins_company_id_warehouse_id_code_unique');
            $table->unique(['company_id', 'id'], 'warehouse_bins_company_id_id_unique');
        });

        // Generated columns added via raw SQL: Laravel's fluent
        // storedAs() modifier only applies at column-creation time
        // within the same Schema::create() blueprint on some grammars,
        // but the generation expression here references two other
        // columns (is_default_receiving/warehouse_id) that must already
        // exist - adding them as a focused, explicit ALTER TABLE step
        // keeps the intent readable and matches this migration's own
        // "explain tenant/deletion invariants in comments" requirement.
        DB::statement(
            'ALTER TABLE warehouse_bins ' .
            'ADD COLUMN default_receiving_key BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN is_default_receiving = 1 THEN warehouse_id ELSE NULL END) STORED, ' .
            'ADD COLUMN default_shipping_key BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN is_default_shipping = 1 THEN warehouse_id ELSE NULL END) STORED'
        );

        Schema::table('warehouse_bins', function (Blueprint $table) {
            $table->unique(['company_id', 'default_receiving_key'], 'warehouse_bins_default_receiving_unique');
            $table->unique(['company_id', 'default_shipping_key'], 'warehouse_bins_default_shipping_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_bins');
    }
};
