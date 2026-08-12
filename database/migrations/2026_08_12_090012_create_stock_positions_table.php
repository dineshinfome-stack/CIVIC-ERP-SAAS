<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1B (docs/erp/phase-1b/ledger-schema-proposal.md §3). The
 * warehouse-level current-balance projection - one row per (company,
 * product, warehouse), created lazily (insert-or-fall-through-to-locked-
 * select, never pre-seeded) on first posting against that pair. Genuinely
 * mutable, updated in place under lock by the posting service only - the
 * ledger, not this table, is authoritative. No immutability trigger:
 * this table is a derived projection, not history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_positions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->decimal('quantity_on_hand', 15, 4)->default(0);
            $table->unsignedBigInteger('last_movement_id')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('restrict');
            $table->foreign(['company_id', 'product_id'], 'stock_positions_company_id_product_id_foreign')
                ->references(['company_id', 'id'])->on('products')->onDelete('restrict');
            $table->foreign(['company_id', 'warehouse_id'], 'stock_positions_company_id_warehouse_id_foreign')
                ->references(['company_id', 'id'])->on('warehouses')->onDelete('restrict');
            $table->foreign(['company_id', 'last_movement_id'], 'stock_positions_company_id_last_movement_id_foreign')
                ->references(['company_id', 'id'])->on('stock_movements')->onDelete('restrict');

            $table->unique(['company_id', 'product_id', 'warehouse_id'], 'stock_positions_company_product_warehouse_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_positions');
    }
};
