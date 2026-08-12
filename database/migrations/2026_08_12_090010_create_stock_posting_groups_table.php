<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1B (docs/erp/phase-1b/ledger-schema-proposal.md §1). Groups
 * multiple `stock_movements` rows that must be posted together as one
 * logical operation - in this phase, transfers only (an original
 * transfer's two legs, or reverseTransferGroup()'s two compensating
 * legs). `group_type` is a closed, single-value enum today - extending
 * it later requires a real migration, not something this design makes
 * free.
 *
 * `reverses_posting_group_id` is the explicit, queryable relationship
 * between a reversal group and the original transfer group it
 * compensates - never inferred indirectly from the individual legs'
 * own `reverses_movement_id` values.
 *
 * Schema only - inserts no rows. Empty until InventoryPostingService (not
 * integrated anywhere in this phase) writes to it via tests/internal
 * tooling.
 */
return new class extends Migration
{
    // Issues CREATE TRIGGER below, which - like every DDL statement in
    // MySQL/MariaDB - auto-commits regardless of any surrounding
    // transaction.
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('stock_posting_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id');
            $table->enum('group_type', ['transfer']);
            $table->string('group_key', 191);
            $table->unsignedBigInteger('reverses_posting_group_id')->nullable();
            $table->string('source_document_type', 50)->nullable();
            $table->unsignedBigInteger('source_document_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies')->onDelete('restrict');

            $table->unique(['company_id', 'id'], 'stock_posting_groups_company_id_id_unique');
            $table->unique(['company_id', 'group_key'], 'stock_posting_groups_company_id_group_key_unique');
            $table->unique(['company_id', 'reverses_posting_group_id'], 'stock_posting_groups_company_id_reverses_group_unique');
        });

        // Self-referential composite FK added as its own ALTER TABLE,
        // strictly after the table is fully created (including its own
        // UNIQUE(company_id, id) target index) - MariaDB's ALTER-TABLE-
        // via-table-copy algorithm rejects a self-referencing composite
        // FK declared inside the same CREATE TABLE statement's own
        // Blueprint (errno 150, "foreign key constraint is incorrectly
        // formed", surfaced as a rename failure on the temporary copy
        // table) even though the referenced unique index already exists
        // earlier in that same statement. Adding it afterward, against
        // the now fully-materialized table, avoids the issue entirely -
        // discovered empirically against this exact MariaDB 10.4.32
        // instance during Phase 1B implementation, not merely assumed
        // safe from the Stage 1 design's own compatibility notes.
        DB::statement(
            'ALTER TABLE stock_posting_groups ' .
            'ADD CONSTRAINT stock_posting_groups_reverses_group_foreign ' .
            'FOREIGN KEY (company_id, reverses_posting_group_id) REFERENCES stock_posting_groups (company_id, id) ON DELETE RESTRICT'
        );

        // chk_stock_posting_groups_no_self_reversal, proposed in
        // docs/erp/phase-1b/ledger-schema-proposal.md, is NOT created as
        // a CHECK constraint - schema deviation discovered empirically
        // against this exact MariaDB 10.4.32 instance, not assumed from
        // the design docs. MariaDB rejects any CHECK clause that
        // references an AUTO_INCREMENT column at all (errno 1901:
        // "Function or expression 'AUTO_INCREMENT' cannot be used in the
        // CHECK clause of `id`"), unconditionally, regardless of the rest
        // of the expression - and `id` is this table's AUTO_INCREMENT
        // primary key, so this rule is structurally unenforceable as a
        // database CHECK on this database version, not merely
        // inconvenient. Corrected to a three-mechanism enforcement
        // instead, approved as the fallback for this deviation (numbered
        // A/B/C here deliberately, distinct from immutability-design.md's
        // own Layer 1-4 numbering just below, to avoid confusing the two
        // unrelated schemes):
        //
        // Mechanism A - ordinary auto-increment ordering: a row's own
        // `id` is assigned by MySQL only at INSERT time, strictly after
        // every value being inserted (including
        // reverses_posting_group_id) is already fixed - a normal INSERT
        // that omits `id` (every INSERT this phase's posting service or
        // Eloquent model ever issues) can never reference an id that does
        // not exist yet, let alone its own. Covers every ordinary code
        // path by construction, requiring no runtime check at all.
        //
        // Mechanism B - a narrowly-scoped BEFORE INSERT trigger (below),
        // empirically confirmed on this exact MariaDB instance to
        // reliably distinguish the two cases: for a normal, id-omitted
        // insert, NEW.id is NULL/0 at BEFORE INSERT time (the real
        // auto-generated value isn't assigned until after the trigger
        // runs), so the guard condition never spuriously fires; for an
        // INSERT that explicitly supplies both `id` and
        // `reverses_posting_group_id` equal to each other, NEW.id already
        // reflects the supplied value at BEFORE INSERT time, and the
        // trigger rejects it. This closes the one gap Mechanism A alone
        // leaves open - a deliberately-crafted direct SQL statement with
        // an explicit, pre-chosen self-referencing id.
        //
        // Mechanism C - application-level: InventoryPostingService and
        // the StockPostingGroup model additionally never construct a
        // request capable of self-reference in the first place (see
        // app/Models/StockPostingGroup.php and
        // app/Services/InventoryPostingService.php) - defense in depth,
        // not the primary mechanism.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_stock_posting_groups_no_self_reversal
            BEFORE INSERT ON stock_posting_groups
            FOR EACH ROW
            BEGIN
                IF NEW.reverses_posting_group_id IS NOT NULL AND NEW.id IS NOT NULL AND NEW.id <> 0 AND NEW.id = NEW.reverses_posting_group_id THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_posting_groups rows cannot reverse themselves';
                END IF;
            END
        SQL);

        // Immutability layer 3 (docs/erp/phase-1b/immutability-design.md):
        // BEFORE UPDATE/DELETE triggers unconditionally reject the
        // statement unless the per-connection session variable
        // @stock_movements_maintenance_mode is explicitly set to 1 -
        // never persisted, never visible to any other connection. The
        // same variable name/bypass covers both stock_posting_groups and
        // stock_movements (created next), since they are immutable for
        // the same reason and always maintained together.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_stock_posting_groups_no_update
            BEFORE UPDATE ON stock_posting_groups
            FOR EACH ROW
            BEGIN
                IF @stock_movements_maintenance_mode IS NULL OR @stock_movements_maintenance_mode <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_posting_groups rows are immutable - update rejected';
                END IF;
            END
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER trg_stock_posting_groups_no_delete
            BEFORE DELETE ON stock_posting_groups
            FOR EACH ROW
            BEGIN
                IF @stock_movements_maintenance_mode IS NULL OR @stock_movements_maintenance_mode <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_posting_groups rows are immutable - delete rejected';
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        // Schema::dropIfExists() removes the table's triggers along with
        // it (triggers belong to their table in MySQL/MariaDB) - no
        // explicit DROP TRIGGER needed.
        Schema::dropIfExists('stock_posting_groups');
    }
};
