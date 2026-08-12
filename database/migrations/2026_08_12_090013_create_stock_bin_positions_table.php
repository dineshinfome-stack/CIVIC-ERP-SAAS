<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1B (docs/erp/phase-1b/ledger-schema-proposal.md §4). The
 * bin-level current-balance projection - one row per (company, product,
 * warehouse, bin), created only when a posting is bin-attributed.
 * `bin_id` is deliberately NOT NULL: a separate table (rather than a
 * nullable bin_id on stock_positions) is what lets both tables' unique
 * constraints be exact instead of relying on MariaDB's multi-NULL
 * tolerance for the wrong purpose (a nullable bin_id in one shared
 * unique index would wrongly permit multiple "no bin" rows for the same
 * warehouse-level identity).
 *
 * The supporting INDEX(company_id, warehouse_id) is new in revision
 * round 3 - it is what makes WarehouseService::disableBinTracking()'s
 * "does any bin-attributed posting already exist for this warehouse"
 * check efficient; the table's own UNIQUE index leads with product_id,
 * not warehouse_id, so it cannot serve that lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_bin_positions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('bin_id');
            $table->decimal('quantity_on_hand', 15, 4)->default(0);
            $table->unsignedBigInteger('last_movement_id')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('restrict');
            $table->foreign(['company_id', 'product_id'], 'stock_bin_positions_company_id_product_id_foreign')
                ->references(['company_id', 'id'])->on('products')->onDelete('restrict');
            $table->foreign(['company_id', 'warehouse_id'], 'stock_bin_positions_company_id_warehouse_id_foreign')
                ->references(['company_id', 'id'])->on('warehouses')->onDelete('restrict');
            $table->foreign(['company_id', 'bin_id'], 'stock_bin_positions_company_id_bin_id_foreign')
                ->references(['company_id', 'id'])->on('warehouse_bins')->onDelete('restrict');
            $table->foreign(['company_id', 'last_movement_id'], 'stock_bin_positions_company_id_last_movement_id_foreign')
                ->references(['company_id', 'id'])->on('stock_movements')->onDelete('restrict');

            $table->unique(['company_id', 'product_id', 'warehouse_id', 'bin_id'], 'stock_bin_positions_company_product_warehouse_bin_unique');
            $table->index(['company_id', 'warehouse_id'], 'stock_bin_positions_company_id_warehouse_id_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_bin_positions');
    }
};
