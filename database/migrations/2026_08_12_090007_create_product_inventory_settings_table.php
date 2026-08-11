<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1A (docs/erp/phase-1/proposed-schema.md): one row per
 * (company, product) tracked product, replacing the bare
 * `products.track_inventory` flag with real, queryable configuration -
 * additively, without touching or removing that existing column. Schema
 * only, empty on creation - no row is inserted for any existing product
 * here; that is exclusively the guarded `inventory:prepare-company`
 * command's job.
 *
 * Tenant invariant: composite foreign keys to products/warehouses/
 * unit_types (all now carrying UNIQUE(company_id, id) as of the three
 * preceding migrations) make cross-company references structurally
 * impossible at the database layer.
 *
 * `inventory_unit_id` requirement: enforced by a same-row CHECK
 * constraint (tracking_mode = 'none' OR inventory_unit_id IS NOT NULL) -
 * MariaDB 10.4 CHECK constraints can reference multiple columns on the
 * row being written; this is exactly that case, not the cross-row/
 * previous-value case that would genuinely need a trigger (see
 * docs/erp/phase-1/proposed-architecture.md §10a for the full
 * correction of an earlier, mistaken claim that this needed a trigger).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_inventory_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('product_id');
            $table->enum('tracking_mode', ['none', 'quantity_only', 'batch', 'serial'])->default('none');
            $table->enum('valuation_method', ['none', 'fifo', 'weighted_average'])->default('none');
            $table->unsignedBigInteger('inventory_unit_id')->nullable();
            $table->decimal('reorder_level', 18, 4)->nullable();
            $table->unsignedBigInteger('default_warehouse_id')->nullable();
            $table->enum('negative_stock_policy', ['inherit_company', 'block', 'allow'])->default('inherit_company');
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('restrict');
            $table->foreign(['company_id', 'product_id'], 'product_inv_settings_company_id_product_id_foreign')
                ->references(['company_id', 'id'])->on('products')->onDelete('restrict');
            $table->foreign(['company_id', 'inventory_unit_id'], 'product_inv_settings_company_id_unit_id_foreign')
                ->references(['company_id', 'id'])->on('unit_types')->onDelete('restrict');
            $table->foreign(['company_id', 'default_warehouse_id'], 'product_inv_settings_company_id_warehouse_id_foreign')
                ->references(['company_id', 'id'])->on('warehouses')->onDelete('restrict');

            $table->unique(['company_id', 'product_id'], 'product_inventory_settings_company_id_product_id_unique');
        });

        DB::statement(
            'ALTER TABLE product_inventory_settings ' .
            "ADD CONSTRAINT chk_inventory_unit_required CHECK (tracking_mode = 'none' OR inventory_unit_id IS NOT NULL), " .
            'ADD CONSTRAINT chk_reorder_level_non_negative CHECK (reorder_level IS NULL OR reorder_level >= 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('product_inventory_settings');
    }
};
