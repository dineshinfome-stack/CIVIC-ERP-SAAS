<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1B (docs/erp/phase-1b/ledger-schema-proposal.md §2). The
 * immutable ledger - the single authoritative source of every
 * stock-affecting fact this phase's posting service records. Schema
 * only - inserts no rows, no data conversion, no legacy-stock backfill.
 *
 * `movement_type` is the reporting-meaning column (five values named by
 * this phase's instruction); `posting_leg` is the idempotency-identity
 * column, decoupled from it on purpose (revision round 2's correction -
 * a source line's identity no longer changes merely because a caller
 * chose postReceipt() vs postIssue() for it).
 *
 * `source_posting_identity` (generated, STORED) and `posting_key` are two
 * independent, database-enforced idempotency mechanisms - see the
 * exact-retry/conflicting-retry contract in
 * docs/erp/phase-1b/posting-service-proposal.md. `reverses_movement_id`'s
 * own UNIQUE(company_id, reverses_movement_id) is a third, targeted at
 * reversal rows specifically (excluded from source_posting_identity via
 * the generated column's own CASE expression).
 *
 * Every FK into or out of this table is RESTRICT - a deliberate, narrow
 * reversal of this codebase's app-wide `companies.id` CASCADE
 * convention, already established by Phase 1A's own four tables.
 */
return new class extends Migration
{
    // Issues CREATE TRIGGER below, which auto-commits regardless of any
    // surrounding transaction.
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->enum('movement_type', ['receipt', 'issue', 'adjustment', 'transfer', 'reversal']);
            $table->enum('posting_leg', ['single', 'outbound', 'inbound', 'reversal']);
            $table->unsignedInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('bin_id')->nullable();
            $table->unsignedBigInteger('unit_id');
            // unsignedInteger, not unsignedBigInteger: matches
            // purchase_stock_adjustment_reasons.id's actual INT UNSIGNED
            // type (confirmed via SHOW COLUMNS against civicdemo_test) -
            // a BIGINT-referencing-INT composite FK is rejected outright
            // by MariaDB (errno 150), discovered empirically while
            // implementing this migration.
            $table->unsignedInteger('reason_id')->nullable();
            $table->decimal('quantity', 15, 4);
            $table->string('source_document_type', 50);
            $table->unsignedBigInteger('source_document_id');
            $table->string('source_line_type', 50);
            $table->unsignedBigInteger('source_line_id');
            $table->unsignedBigInteger('posting_group_id')->nullable();
            $table->string('posting_key', 191);
            $table->unsignedBigInteger('reverses_movement_id')->nullable();
            $table->date('occurred_at');
            $table->timestamp('posted_at')->useCurrent();
            $table->unsignedInteger('posted_by')->nullable();
            $table->text('note')->nullable();

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('restrict');
            $table->foreign(['company_id', 'product_id'], 'stock_movements_company_id_product_id_foreign')
                ->references(['company_id', 'id'])->on('products')->onDelete('restrict');
            $table->foreign(['company_id', 'warehouse_id'], 'stock_movements_company_id_warehouse_id_foreign')
                ->references(['company_id', 'id'])->on('warehouses')->onDelete('restrict');
            $table->foreign(['company_id', 'bin_id'], 'stock_movements_company_id_bin_id_foreign')
                ->references(['company_id', 'id'])->on('warehouse_bins')->onDelete('restrict');
            $table->foreign(['company_id', 'unit_id'], 'stock_movements_company_id_unit_id_foreign')
                ->references(['company_id', 'id'])->on('unit_types')->onDelete('restrict');
            $table->foreign(['company_id', 'reason_id'], 'stock_movements_company_id_reason_id_foreign')
                ->references(['company_id', 'id'])->on('purchase_stock_adjustment_reasons')->onDelete('restrict');
            $table->foreign(['company_id', 'posting_group_id'], 'stock_movements_company_id_posting_group_id_foreign')
                ->references(['company_id', 'id'])->on('stock_posting_groups')->onDelete('restrict');
            $table->foreign('posted_by')->references('id')->on('users')->onDelete('set null');

            $table->unique(['company_id', 'id'], 'stock_movements_company_id_id_unique');
            $table->unique(['company_id', 'posting_key'], 'stock_movements_company_id_posting_key_unique');
            $table->unique(['company_id', 'reverses_movement_id'], 'stock_movements_company_id_reverses_movement_unique');
            $table->index(['company_id', 'product_id', 'warehouse_id', 'occurred_at'], 'stock_movements_company_product_warehouse_occurred_idx');
            $table->index(['company_id', 'source_document_type', 'source_document_id'], 'stock_movements_company_source_document_idx');
            $table->index(['company_id', 'posting_group_id'], 'stock_movements_company_posting_group_idx');
        });

        // Self-referential composite FK added as its own ALTER TABLE,
        // after the table (and its own UNIQUE(company_id, id) target
        // index) fully exists - see the identical, empirically-discovered
        // MariaDB errno-150 issue documented in
        // 2026_08_12_090010_create_stock_posting_groups_table.php.
        DB::statement(
            'ALTER TABLE stock_movements ' .
            'ADD CONSTRAINT stock_movements_company_id_reverses_movement_id_foreign ' .
            'FOREIGN KEY (company_id, reverses_movement_id) REFERENCES stock_movements (company_id, id) ON DELETE RESTRICT'
        );

        // Generated, STORED column: NULL for reversal rows (their own
        // uniqueness is governed by reverses_movement_id above instead -
        // MariaDB's multi-NULL tolerance lets unlimited reversal rows
        // coexist); otherwise a deterministic concatenation keyed on
        // posting_leg, not movement_type, so a source line can never
        // acquire two unrelated `single` effects merely because a caller
        // used a different post*() method the second time. 255 chars
        // comfortably covers the worst case (~163 chars: 10-digit
        // company_id + two 50-char type fields + two 20-digit id fields +
        // an 8-char leg value + five '|' separators).
        DB::statement(<<<'SQL'
            ALTER TABLE stock_movements
            ADD COLUMN source_posting_identity VARCHAR(255) GENERATED ALWAYS AS (
                CASE
                    WHEN posting_leg = 'reversal' THEN NULL
                    ELSE CONCAT(company_id, '|', source_document_type, '|', source_document_id, '|', source_line_type, '|', source_line_id, '|', posting_leg)
                END
            ) STORED
        SQL);

        DB::statement(
            'ALTER TABLE stock_movements ' .
            'ADD UNIQUE INDEX stock_movements_source_posting_identity_unique (source_posting_identity)'
        );

        // Named CHECK matrix (docs/erp/phase-1b/ledger-schema-proposal.md
        // "Database CHECK constraint matrix") - every expression is
        // same-row, deterministic, subquery-free, matching the exact
        // requirement MariaDB 10.4 already enforces live for Phase 1A's
        // product_inventory_settings table.
        DB::statement(
            'ALTER TABLE stock_movements ' .
            "ADD CONSTRAINT chk_stock_movements_quantity_nonzero CHECK (quantity <> 0), " .
            "ADD CONSTRAINT chk_stock_movements_receipt_positive CHECK (movement_type <> 'receipt' OR quantity > 0), " .
            "ADD CONSTRAINT chk_stock_movements_issue_negative CHECK (movement_type <> 'issue' OR quantity < 0), " .
            "ADD CONSTRAINT chk_stock_movements_reversal_target CHECK ((movement_type = 'reversal') = (reverses_movement_id IS NOT NULL)), " .
            "ADD CONSTRAINT chk_stock_movements_reversal_leg CHECK ((movement_type = 'reversal') = (posting_leg = 'reversal')), " .
            "ADD CONSTRAINT chk_stock_movements_transfer_leg CHECK (movement_type <> 'transfer' OR posting_leg IN ('outbound', 'inbound')), " .
            "ADD CONSTRAINT chk_stock_movements_transfer_group CHECK (movement_type <> 'transfer' OR posting_group_id IS NOT NULL), " .
            "ADD CONSTRAINT chk_stock_movements_single_no_group CHECK (posting_leg <> 'single' OR posting_group_id IS NULL), " .
            "ADD CONSTRAINT chk_stock_movements_single_movement_type CHECK (posting_leg <> 'single' OR movement_type IN ('receipt', 'issue', 'adjustment')), " .
            "ADD CONSTRAINT chk_stock_movements_adjustment_reason CHECK ((movement_type = 'adjustment') = (reason_id IS NOT NULL))"
        );

        // Immutability layer 3 - identical bypass mechanism/session
        // variable as stock_posting_groups (see that migration).
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_stock_movements_no_update
            BEFORE UPDATE ON stock_movements
            FOR EACH ROW
            BEGIN
                IF @stock_movements_maintenance_mode IS NULL OR @stock_movements_maintenance_mode <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements rows are immutable - update rejected';
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_stock_movements_no_delete
            BEFORE DELETE ON stock_movements
            FOR EACH ROW
            BEGIN
                IF @stock_movements_maintenance_mode IS NULL OR @stock_movements_maintenance_mode <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements rows are immutable - delete rejected';
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
