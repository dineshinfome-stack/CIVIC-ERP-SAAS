<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1A (docs/erp/phase-1/proposed-schema.md): one row per company,
 * the sole authoritative record of a company's inventory-ledger
 * lifecycle state and default warehouse. Schema only, empty on
 * creation - no row is inserted for any existing company here.
 *
 * For companies created after this migration ships, a row is created
 * by CompanyObserver::created() (app/Observers/CompanyObserver.php),
 * alongside every other per-company default that hook already
 * provisions. For companies that already existed beforehand, a row is
 * created by the guarded `inventory:prepare-company` command, run
 * explicitly, one company at a time.
 *
 * `company_id` is the primary key itself (not a separate auto-increment
 * `id`) - by construction, exactly one row per company, no separate
 * uniqueness constraint needed to express that.
 *
 * Deletion invariant: `company_id` FK is RESTRICT, not CASCADE (unlike
 * this codebase's app-wide default for most company-owned tables) -
 * deliberately, so a company with any posted ledger history (Phase 1B+)
 * can never have this row, and therefore that history's context,
 * silently destroyed by an ordinary company deletion. See
 * app/Observers/CompanyObserver.php's deletion-compatibility handling:
 * a `disabled` company with no ledger history has this row cleaned up
 * explicitly before deletion; any other lifecycle state blocks deletion
 * outright.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_settings', function (Blueprint $table) {
            $table->unsignedInteger('company_id')->primary();
            $table->enum('lifecycle_state', ['disabled', 'preparing', 'active', 'suspended'])->default('disabled');
            $table->enum('negative_stock_policy', ['block', 'allow'])->default('block');
            $table->unsignedBigInteger('default_warehouse_id')->nullable();
            $table->dateTime('cutover_at')->nullable();
            $table->enum('opening_balance_review_status', [
                'not_started', 'in_progress', 'completed_with_balances', 'completed_zero_confirmed',
            ])->default('not_started');
            $table->unsignedInteger('activated_by')->nullable();
            $table->dateTime('activated_at')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('restrict');
            $table->foreign(['company_id', 'default_warehouse_id'], 'inventory_settings_company_id_default_warehouse_id_foreign')
                ->references(['company_id', 'id'])->on('warehouses')->onDelete('restrict');
            $table->foreign('activated_by')->references('id')->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_settings');
    }
};
