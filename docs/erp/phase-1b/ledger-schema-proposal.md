# Phase 1B — Ledger Schema Proposal

> **IMPLEMENTATION STATUS: IMPLEMENTED**, against `civicdemo_test` on MariaDB 10.4.32, verified via guarded fresh rebuild (`test-db:rebuild --seed`) and a full regression run. Migrations: `database/migrations/2026_08_12_090009_add_bin_tracking_enabled_to_warehouses_table.php` through `..._090013_create_stock_bin_positions_table.php`. Models: `app/Models/StockPostingGroup.php`, `StockMovement.php`, `StockPosition.php`, `StockBinPosition.php`. Everything below was implemented exactly as designed **except one deviation, discovered empirically during implementation and approved before proceeding**: `chk_stock_posting_groups_no_self_reversal` cannot exist as a MariaDB CHECK constraint at all — MariaDB unconditionally rejects any CHECK clause referencing an `AUTO_INCREMENT` column (errno 1901), and `id` is this table's auto-increment primary key. See the corrected entry in "Rules that cannot be expressed as a CHECK" below and `migration-plan.md`'s implementation-status note for the full three-mechanism replacement (auto-increment insert ordering + a narrowly-scoped `BEFORE INSERT` trigger + application-level construction that never supplies an explicit `id`). Two further, purely mechanical deviations (not semantic changes) are also documented in `migration-plan.md`: a self-referential composite FK cannot be declared inside the same `CREATE TABLE` statement's own Blueprint on this MariaDB version, and `stock_movements.reason_id` had to be typed `unsignedInteger`, not `unsignedBigInteger`, to match `purchase_stock_adjustment_reasons.id`'s actual column type.

Four new tables, all additive, all under `database/migrations/` following the existing `2026_08_12_0900NN_*` naming convention (see `migration-plan.md` for exact filenames/order). No batch, serial, or reservation table is created in this phase.

**Correction (this revision): one existing table's columns *is* altered.** The claim above used to read "no existing table's columns are altered" without qualification — no longer accurate. `warehouses` (a Phase 1A table) gains one new column, `bin_tracking_enabled`, added by its own dedicated, additive-only migration that runs *before* any of the four new ledger tables — see "0. `warehouses` (altered — new in this revision)" immediately below, and `migration-plan.md` for the corrected migration order. Every other statement about the four ledger tables below being purely additive, new-table creations remains accurate and unchanged.

Every quantity column is `DECIMAL(15,4)` per this phase's instruction (not the `DECIMAL(18,4)` an earlier design document proposed — see `current-foundation-audit.md`'s corrected-assumptions section). No `unit_cost`/`value_delta`/valuation column exists anywhere in this schema — valuation is out of scope for Phase 1B by instruction, and adding cost columns later via an additive `ALTER TABLE ADD COLUMN` (nullable, existing rows read as "cost unknown, valuation wasn't live yet") is safe and consistent with this codebase's established additive-migration discipline.

## 0. `warehouses` (altered — new in this revision)

One new column, added via `Schema::table('warehouses', ...)` in its own migration (`migration-plan.md`'s new first migration), not bundled into any table-creation migration:

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `bin_tracking_enabled` | `BOOLEAN` | no | `false` | **Replaces a derived, unlocked existence query as the authority for "is this warehouse bin-tracked."** Read by the posting service directly off the `warehouses` row already locked in its own fixed lock order (`posting-service-proposal.md` Step B, item 3) — a single stored fact, not a query across an unbounded set of `warehouse_bins` rows. See "Bin requirement" in `posting-service-proposal.md` for the full rationale and the lifecycle rules (`WarehouseService::enableBinTracking()`/`disableBinTracking()`) governing when it may change |

**Why this belongs on `warehouses` and not as a new table or a `warehouse_bins`-level fact**: the earlier architectural decision (Phase 1A/Stage 1) already established bin requirement as "a property of the warehouse, not the product" — this column makes that decision literal and lockable, rather than leaving it implicit in whether bin rows happen to exist. No new table is justified for a single boolean that belongs to exactly one existing row per warehouse.

**Safe upgrade default**: every pre-existing `warehouses` row (Phase 1A's own test fixtures, and any real row already in `civicdemo`) receives `bin_tracking_enabled = false` from the column's own `DEFAULT` clause — never inferred as `true` from existing bin rows. See "Safe upgrade behavior for existing warehouses" in `posting-service-proposal.md`.

**Indexing note for `stock_bin_positions`** (table 4 below): `disableBinTracking()`'s "no ledger history" check (`posting-service-proposal.md`) needs an efficient "does any `stock_bin_positions` row exist for this `warehouse_id`" lookup. The table's own `UNIQUE(company_id, product_id, warehouse_id, bin_id)` index leads with `product_id`, not `warehouse_id`, so it does not serve that query efficiently — a supporting `INDEX(company_id, warehouse_id)` is added to `stock_bin_positions` for exactly this purpose (see table 4's own entry below and `migration-plan.md`).

## 1. `stock_posting_groups`

Groups multiple `stock_movements` rows that must be posted together as one logical operation (in Phase 1B, transfers only — a transfer always posts exactly two movement legs sharing one group).

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `id` | `BIGINT UNSIGNED` | no | — | PK, auto-increment |
| `company_id` | `INT UNSIGNED` | no | — | FK → `companies.id`, **RESTRICT** |
| `group_type` | `ENUM('transfer')` | no | — | **Honest correction (was "left open for a future value"): this is a closed, single-value enum.** Only `transfer` is legal today, and it is the only value any Phase 1B code path ever writes — for an original transfer group *and* for a group created by `reverseTransferGroup()` (see `posting-service-proposal.md`), since a compensating pair of legs is structurally a transfer regardless of which direction it moves in. Adding a second legal value later requires a real `ALTER TABLE ... MODIFY COLUMN` migration, exactly like any other enum change in this codebase — there is no mechanism here that makes extension free, and this document no longer implies otherwise |
| `group_key` | `VARCHAR(191)` | no | — | Service-computed, never caller-supplied — see `posting-service-proposal.md` for the exact template. Idempotency key at the group level, distinct from each leg's own `posting_key` |
| `reverses_posting_group_id` | `BIGINT UNSIGNED` | yes | null | Composite FK → `stock_posting_groups(company_id, id)`, **RESTRICT**, self-referential. Set only on a reversal group, pointing at the original transfer group it compensates — see "Atomic transfer reversal" in `posting-service-proposal.md`. This is the schema-level answer to how a reversal group relates to its original: an explicit, queryable column, never inferred from timing or from the individual legs' own `reverses_movement_id` values |
| `source_document_type` | `VARCHAR(50)` | yes | null | Set only when the group originates from a real document type (none does in Phase 1B — populated by tests/internal tooling only) |
| `source_document_id` | `BIGINT UNSIGNED` | yes | null | |
| `created_at` | `DATETIME` | no | `CURRENT_TIMESTAMP` | Immutable — see below. No `updated_at`: a row that can never be updated does not need a column that would always equal `created_at` |

**Indexes / constraints**: `UNIQUE(company_id, id)` (composite-FK target for `stock_movements.posting_group_id` and this table's own self-referential `reverses_posting_group_id`); `UNIQUE(company_id, group_key)`; `UNIQUE(company_id, reverses_posting_group_id)` — MariaDB's multi-NULL tolerance gives "at most one reversal group per original group, unlimited non-reversal groups with `reverses_posting_group_id = NULL`" for free, the identical pattern already used by `stock_movements.reverses_movement_id`. Group-level and leg-level reversal uniqueness are therefore two independent, redundant guarantees — see "Idempotent transfer-group reversal" in `posting-service-proposal.md`.

**Immutability**: `stock_posting_groups` rows are immutable for the same reason their child `stock_movements` rows are — a group header describing a permanently-recorded transfer must not silently change shape after the fact. Protected by the same trigger mechanism as `stock_movements` (see `immutability-design.md`).

**Deletion behavior**: `company_id` FK is `RESTRICT`. `stock_movements.posting_group_id` and this table's own `reverses_posting_group_id` are the only FKs targeting a posting group, both `RESTRICT` — a posting group can never be deleted while movements reference it or while a reversal group points back at it, and movements can never be deleted at all.

## 2. `stock_movements`

The immutable ledger — the single authoritative source of every stock-affecting fact recorded by Phase 1B.

| Column | Type | Null | Default | Company-owned | Notes |
|---|---|---|---|---|---|
| `id` | `BIGINT UNSIGNED` | no | — | — | PK, auto-increment |
| `company_id` | `INT UNSIGNED` | no | — | yes | FK → `companies.id`, **RESTRICT** |
| `movement_type` | `ENUM('receipt','issue','adjustment','transfer','reversal')` | no | — | — | Exactly the five types named in this phase's instruction. Direction for `adjustment`/`transfer` legs is carried by the sign of `quantity`, not by separate enum values — see "Movement type design" below. **Reporting/business-meaning column only** — it no longer participates in the idempotency identity; see `posting_leg` below and "Corrected source identity" |
| `posting_leg` | `ENUM('single','outbound','inbound','reversal')` | no | — | — | **New in this revision.** Service-computed, never caller-supplied. Decouples "what kind of event is this, for reporting" (`movement_type`) from "what logical stock effect does this represent, for idempotency" (`posting_leg`). `single` for `receipt`/`issue`/`adjustment`; `outbound`/`inbound` for the two legs of a `transfer`; `reversal` for any `reverses_movement_id`-carrying row, whether it reverses a standalone movement or is one leg of a `reverseTransferGroup()` compensating pair. See "Corrected source identity" below for why this column exists |
| `product_id` | `INT UNSIGNED` | no | — | yes | Composite FK → `products(company_id, id)`, **RESTRICT** |
| `warehouse_id` | `BIGINT UNSIGNED` | no | — | yes | Composite FK → `warehouses(company_id, id)`, **RESTRICT** |
| `bin_id` | `BIGINT UNSIGNED` | yes | null | yes | Composite FK → `warehouse_bins(company_id, id)`, **RESTRICT**. Required when the target warehouse is bin-tracked, forbidden otherwise — enforced by the service, not the schema (see "Bin requirement" below) |
| `unit_id` | `BIGINT UNSIGNED` | no | — | yes | Composite FK → `unit_types(company_id, id)`, **RESTRICT**. Must equal the product's canonical `product_inventory_settings.inventory_unit_id` exactly — enforced by the service, no conversion |
| `reason_id` | `BIGINT UNSIGNED` | yes | null | yes | Composite FK → `purchase_stock_adjustment_reasons(company_id, id)`, **RESTRICT**. Only meaningful (and required by the service) for `movement_type='adjustment'` |
| `quantity` | `DECIMAL(15,4)` | no | — | — | **Signed.** Positive = stock increases at this location (`receipt`, `transfer` inbound leg, positive `adjustment`), negative = stock decreases (`issue`, `transfer` outbound leg, negative `adjustment`). Never zero — rejected by the service |
| `source_document_type` | `VARCHAR(50)` | no | — | — | Always required, never null — see "Source identity is always required" below |
| `source_document_id` | `BIGINT UNSIGNED` | no | — | — | Always required |
| `source_line_type` | `VARCHAR(50)` | no | — | — | Always required |
| `source_line_id` | `BIGINT UNSIGNED` | no | — | — | Always required |
| `posting_group_id` | `BIGINT UNSIGNED` | yes | null | yes | Composite FK → `stock_posting_groups(company_id, id)`, **RESTRICT**. Set for both legs of an original transfer; null for standalone `receipt`/`issue`/`adjustment`; null for a reversal of a standalone movement; set to the **new reversal group's own id** (never the original group's id) for the two compensating legs `reverseTransferGroup()` creates — see "Atomic transfer reversal" in `posting-service-proposal.md`. A movement's `posting_group_id` therefore always names the group *this row itself belongs to*, never a group it merely relates to by reversal — that relationship lives on `stock_posting_groups.reverses_posting_group_id` instead |
| `posting_key` | `VARCHAR(191)` | no | — | — | Service-computed, never caller-supplied — see `posting-service-proposal.md` |
| `reverses_movement_id` | `BIGINT UNSIGNED` | yes | null | yes | Composite FK → `stock_movements(company_id, id)`, **RESTRICT**, self-referential. Set only on a reversal row, pointing at the movement it reverses |
| `occurred_at` | `DATE` | no | — | — | Business-effective date (may be backdated for a correction); distinct from `posted_at` |
| `posted_at` | `DATETIME` | no | `CURRENT_TIMESTAMP` | — | Real wall-clock insert time — the row's creation timestamp, and also its only timestamp (see immutability note below) |
| `posted_by` | `INT UNSIGNED` | yes | null | — | FK → `users.id`, **SET NULL** (actor column — single-column FK per this codebase's established convention, not composite) |
| `note` | `TEXT` | yes | null | — | Free-text, never parsed by any logic |

**No `created_at`/`updated_at` pair, and no `deleted_at`.** `posted_at` already serves as the creation timestamp. A column that can never legitimately change (`updated_at`) or be set (`deleted_at`, since rows are never soft- or hard-deleted) would be actively misleading on a table whose entire point is that rows never change after insertion.

### Movement type design (a deliberate simplification vs. the earlier 8-value proposal)

An earlier design document proposed a wider enum (`purchase_receipt`, `sales_issue`, `adjustment_increase`, `adjustment_decrease`, `transfer_in`, `transfer_out`, `opening_balance`, `reversal`). This proposal uses the five types named explicitly in this phase's instruction instead, for two reasons: (1) direction is already fully carried by the sign of `quantity` — a separate `adjustment_increase`/`adjustment_decrease` pair is redundant information that could disagree with the sign column if a future bug ever set them inconsistently; (2) `transfer_in`/`transfer_out` are already fully distinguished by `posting_group_id` (both legs share one) plus `warehouse_id` (the two legs target different warehouses) plus sign — a single `transfer` value carries no ambiguity. `opening_balance` is excluded entirely: this phase's own instruction lists only receipt/issue/adjustment/transfer/reversal, and opening-balance posting belongs to Phase 1C's cutover workflow. When Phase 1C begins, adding `'opening_balance'` to the enum is a small, additive `ALTER TABLE ... MODIFY COLUMN` — not designed or built now.

### Corrected source identity — `posting_leg` closes the "same line, different effect" hole

**The problem with the original design**: the first-draft `source_posting_identity` included `movement_type` in its concatenation. That let one source line create a `receipt` under one `movement_type` value and then, on a later "retry," a completely different `issue` or `adjustment` against the same line — the two rows never collided, because they differed in the one field (`movement_type`) that was part of the uniqueness key. A single logical source line could therefore produce multiple, unrelated stock effects, defeating the entire point of "one source line, one recorded effect."

**The fix**: `posting_leg` (above) replaces `movement_type` in the identity computation. `posting_leg` is fixed by *which kind of effect* the service is recording (`single` covers `receipt`/`issue`/`adjustment` uniformly, regardless of which of those three the caller invoked), not by the caller's own method choice. A source line that already has a `single`-leg movement now collides — and is routed into the exact-retry/conflict comparison below — no matter which of `postReceipt()`/`postIssue()`/`postAdjustment()` the second call uses. Transfers still get two rows per source line (`outbound` + `inbound`) because a transfer genuinely is two effects at two locations; those two legs never collide with each other because they carry different `posting_leg` values, but a source line can still never acquire a *third* transfer leg or a competing `single` effect.

Every `stock_movements` row must carry a fully-populated `(source_document_type, source_document_id, source_line_type, source_line_id)` tuple, even for a manual/internal-tool-driven posting with no real backing document. A caller posting without a real document (which, in Phase 1B, is every caller — no document controller is integrated yet) must still supply a stable logical identifier: for example `source_document_type='manual_adjustment'`, `source_document_id=<a caller-chosen stable identifier>`, `source_line_type='manual'`, `source_line_id=1`. This is a deliberate correction against the earlier design, which allowed these fields to be nullable — a null/empty source identity would make the generated `source_posting_identity` uniqueness column (below) collide across every unrelated manual posting that also happened to have no source, silently defeating the idempotency guarantee for exactly the callers (internal tools, tests) most likely to use it in this phase.

**Synthetic/manual identifiers stay `BIGINT UNSIGNED` — no UUID column is introduced in Phase 1B.** `source_document_id`/`source_line_id` remain integers. A test or internal tool that has no real document must supply a genuinely stable, caller-tracked integer (e.g. a fixture's own auto-increment id, or an explicit counter the test itself owns) — never `random_int()`, never a hash of the current timestamp, never anything that would produce a different value on a legitimate retry. An unstable "identifier" that changes between the original call and its retry is not an identifier at all; it would silently defeat every idempotency guarantee in this design by construction, since the retry would simply look like a brand-new source line. If a future phase's real integration genuinely needs a non-integer stable key (e.g. a UUID minted by an external system), that phase must add its own additional string identity column additively at that time (a column type that can actually hold a UUID, e.g. `CHAR(36)` or `BINARY(16)`) rather than this design forcing a token into a `BIGINT` column that cannot represent it. Phase 1B does not need this today because it has no external-system caller.

### Idempotency — two independent, database-enforced mechanisms

1. **`posting_key`** — `UNIQUE(company_id, posting_key)`. Computed deterministically by the service from the request's own fields; never accepted as caller input. Retrying an identical request produces an identical `posting_key`, so the second attempt collides and is translated into "already posted, return the existing row" (exact retry) or a conflict (materially different retry) — see "Exact retry vs. conflicting retry" in `posting-service-proposal.md`.
2. **`source_posting_identity`** (generated, `STORED`) = `CASE WHEN posting_leg = 'reversal' THEN NULL ELSE CONCAT(company_id, '|', source_document_type, '|', source_document_id, '|', source_line_type, '|', source_line_id, '|', posting_leg) END`, `UNIQUE(source_posting_identity)`. A second, independent uniqueness guarantee derived from the same source fields but computed by the database itself, not the application — defense in depth against a hypothetical bug in the service's own `posting_key` computation. **`posting_leg`, not `movement_type`, is now the discriminator** — see "Corrected source identity" above. NULL for reversal rows (a reversal's uniqueness is governed by `reverses_movement_id` instead, below), and MariaDB's multi-NULL tolerance means any number of reversal rows can coexist without colliding on this column.

**Reversal uniqueness**: `UNIQUE(company_id, reverses_movement_id)` directly on the real column — no generated-column indirection is needed here (unlike `source_posting_identity`, this isn't a computed expression, just a plain nullable column), and MariaDB's multi-NULL tolerance already gives "at most one row can reverse a given movement, any number of non-reversal rows can have `reverses_movement_id = NULL`" for free. A second attempt to reverse the same movement collides on this constraint and is translated the same way as a `posting_key` collision.

**Indexes**: `UNIQUE(company_id, id)` (composite-FK target for `stock_positions.last_movement_id`, `stock_bin_positions.last_movement_id`, and this table's own self-referential `reverses_movement_id`); `INDEX(company_id, product_id, warehouse_id, occurred_at)` (position/ledger range queries); `INDEX(company_id, source_document_type, source_document_id)`; `INDEX(company_id, posting_group_id)`.

**Deletion behavior**: every FK into or out of this table is `RESTRICT`. A movement can never be deleted while anything references it (nothing legitimately would, since nothing may reference a movement for deletion purposes — only for lookup), and a movement's own parent rows (company/product/warehouse/bin/unit/reason/posting group) can never be deleted while a movement referencing them exists. This is a deliberate, narrow reversal of this codebase's app-wide `companies.id ON DELETE CASCADE` convention — the same reversal Phase 1A already established for its own four tables.

**Mutability**: **fully immutable** after insert. See `immutability-design.md` for the four enforcement layers.

## 3. `stock_positions`

The warehouse-level current-balance projection. One row per `(company, product, warehouse)`. Always updated on every posting that touches that warehouse, regardless of whether the warehouse is bin-tracked.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `id` | `BIGINT UNSIGNED` | no | — | PK, auto-increment |
| `company_id` | `INT UNSIGNED` | no | — | FK → `companies.id`, **RESTRICT** |
| `product_id` | `INT UNSIGNED` | no | — | Composite FK → `products(company_id, id)`, **RESTRICT** |
| `warehouse_id` | `BIGINT UNSIGNED` | no | — | Composite FK → `warehouses(company_id, id)`, **RESTRICT** |
| `quantity_on_hand` | `DECIMAL(15,4)` | no | `0.0000` | **Mutable** — updated in place, under lock, by the posting service only |
| `last_movement_id` | `BIGINT UNSIGNED` | yes | null | Composite FK → `stock_movements(company_id, id)`, **RESTRICT**. Points at the most recent movement that updated this row — an audit/debugging aid, not itself load-bearing for balance correctness (the ledger sum is) |
| `created_at` | `DATETIME` | no | `CURRENT_TIMESTAMP` | |
| `updated_at` | `DATETIME` | no | `CURRENT_TIMESTAMP` | Genuinely mutable table, so this column is meaningful here (unlike `stock_movements`) |

**Indexes / constraints**: `UNIQUE(company_id, product_id, warehouse_id)` — the row identity itself; created lazily on first posting against that `(product, warehouse)` pair (`firstOrCreate` under lock), not pre-seeded.

**Deletion behavior**: `RESTRICT` on every FK — a position row can never be silently orphaned by a company/product/warehouse deletion; the reverse also holds (a product/warehouse with an existing position row cannot itself be deleted while the row exists), consistent with Phase 1A's own RESTRICT convention for these same parent tables.

**Immutability**: **not** immutable — this is a projection, intentionally mutable, protected only by locking (see `posting-service-proposal.md`) and reconciliation tooling (see `operations-plan.md`), never by a trigger. The ledger, not this table, is authoritative; see "Projection consistency" in `posting-service-proposal.md`.

## 4. `stock_bin_positions`

The bin-level current-balance projection. One row per `(company, product, warehouse, bin)`. Created only when a posting is bin-attributed; a warehouse with no active bins never has rows here at all.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `id` | `BIGINT UNSIGNED` | no | — | PK, auto-increment |
| `company_id` | `INT UNSIGNED` | no | — | FK → `companies.id`, **RESTRICT** |
| `product_id` | `INT UNSIGNED` | no | — | Composite FK → `products(company_id, id)`, **RESTRICT** |
| `warehouse_id` | `BIGINT UNSIGNED` | no | — | Composite FK → `warehouses(company_id, id)`, **RESTRICT** |
| `bin_id` | `BIGINT UNSIGNED` | **no** | — | Composite FK → `warehouse_bins(company_id, id)`, **RESTRICT**. Deliberately **NOT NULL** — see below |
| `quantity_on_hand` | `DECIMAL(15,4)` | no | `0.0000` | Mutable, same discipline as `stock_positions` |
| `last_movement_id` | `BIGINT UNSIGNED` | yes | null | Composite FK → `stock_movements(company_id, id)`, **RESTRICT** |
| `created_at` / `updated_at` | `DATETIME` | no | `CURRENT_TIMESTAMP` | |

**Indexes / constraints**: `UNIQUE(company_id, product_id, warehouse_id, bin_id)`; `INDEX(company_id, warehouse_id)` (new in this revision — supports `WarehouseService::disableBinTracking()`'s "no ledger history for this warehouse" existence check without a full-table or leading-column-mismatched scan; see table 0 above).

**Why a separate table instead of a nullable `bin_id` on one shared position table**: a single table with a nullable `bin_id` inside its uniqueness key would rely on MariaDB's multi-NULL tolerance to (mis)represent "no bin" — but that tolerance means MariaDB would happily allow *multiple* "no bin" rows for the same `(company, product, warehouse)`, since NULL never equals NULL in a unique index. That's exactly wrong for the warehouse-level row, which must be a true singleton. Two tables — one with no bin column at all (`stock_positions`, always singleton per warehouse) and one with a mandatory, non-null bin column (`stock_bin_positions`, singleton per bin) — makes both uniqueness guarantees exact instead of relying on a NULL-tolerance side effect for the wrong purpose.

**Deletion behavior**: identical `RESTRICT` discipline to `stock_positions`.

**Immutability**: not immutable, same as `stock_positions`.

## Database CHECK constraint matrix (new in this revision)

MariaDB 10.4 supports `CHECK` constraints (already used live, on this exact database version, by Phase 1A's `product_inventory_settings` — see `current-foundation-audit.md`). A `CHECK` in MariaDB may only reference columns of the *same row*, with a deterministic, subquery-free expression — so this matrix covers only same-row invariants. Every constraint below is deliberately a small, separately-named rule (matching Phase 1A's own precedent of multiple named `CHECK`s per table) so a violation's error message identifies exactly which rule failed, rather than one large opaque boolean expression.

### `stock_movements`

| Constraint name | Expression | Rule enforced |
|---|---|---|
| `chk_stock_movements_quantity_nonzero` | `quantity <> 0` | Quantity is never zero (§ instruction item 1) |
| `chk_stock_movements_receipt_positive` | `movement_type <> 'receipt' OR quantity > 0` | A `receipt` is always an increase — unambiguous, so enforced (§ instruction item 1, "movement type/sign compatibility where unambiguous") |
| `chk_stock_movements_issue_negative` | `movement_type <> 'issue' OR quantity < 0` | An `issue` is always a decrease — unambiguous, so enforced |
| `chk_stock_movements_reversal_target` | `(movement_type = 'reversal') = (reverses_movement_id IS NOT NULL)` | Reversal rows require `reverses_movement_id`; non-reversal rows forbid it — both directions in one expression |
| `chk_stock_movements_reversal_leg` | `(movement_type = 'reversal') = (posting_leg = 'reversal')` | `movement_type` and `posting_leg` can never disagree about whether a row is a reversal |
| `chk_stock_movements_transfer_leg` | `movement_type <> 'transfer' OR posting_leg IN ('outbound','inbound')` | A `transfer` row must be one of the two real transfer legs |
| `chk_stock_movements_transfer_group` | `movement_type <> 'transfer' OR posting_group_id IS NOT NULL` | A `transfer` row (original leg) always belongs to a posting group |
| `chk_stock_movements_single_no_group` | `posting_leg <> 'single' OR posting_group_id IS NULL` | A `single`-leg row (receipt/issue/adjustment) never belongs to a posting group |
| `chk_stock_movements_single_movement_type` | `posting_leg <> 'single' OR movement_type IN ('receipt','issue','adjustment')` | Only these three types may carry `posting_leg='single'` |
| `chk_stock_movements_adjustment_reason` | `(movement_type = 'adjustment') = (reason_id IS NOT NULL)` | Adjustment rows require a reason; every other type forbids one — the "adjustment reason requirements" item from the instruction, expressed exactly |

### `stock_posting_groups`

**No CHECK constraints exist on this table.** The one rule originally proposed here (`chk_stock_posting_groups_no_self_reversal`) is not implementable as a MariaDB CHECK at all — see the corrected entry in "Rules that cannot be expressed as a MariaDB CHECK" below for the three-mechanism replacement actually implemented.

### Rules that cannot be expressed as a MariaDB `CHECK`, and how they're enforced instead

| Rule | Why not a `CHECK` | Enforced by | Tested by |
|---|---|---|---|
| A transfer's two legs (`outbound`+`inbound`) always exist together, opposite-signed, same group | Requires counting/comparing *sibling rows* — `CHECK` is same-row only | The posting service, which always inserts both legs in one transaction (`posting-service-proposal.md` §"The posting sequence") | test-plan.md §13 (transfer atomicity) plus a new group-integrity assertion (test-plan.md §13) |
| `unit_id` equals the product's canonical `product_inventory_settings.inventory_unit_id` | Cross-table reference — `CHECK` cannot read another table | The posting service, under lock, inside the transaction (see "Authoritative validation inside the transaction" in `posting-service-proposal.md`) | test-plan.md §4 |
| Warehouse is active; bin is active and belongs to the stated warehouse | Cross-table reference | The posting service, under lock (warehouse/bin rows), inside the transaction | test-plan.md §5a (new) |
| `inventory_settings.lifecycle_state = 'active'` for the row's company | Cross-table reference | The posting service, under lock, inside the transaction | test-plan.md §5 |
| Negative-stock policy resolution (`product_inventory_settings` vs. `inventory_settings`) | Cross-table reference | The posting service, under lock, inside the transaction | test-plan.md §12 |
| `stock_positions.quantity_on_hand == SUM(stock_bin_positions.quantity_on_hand)` per bin-tracked warehouse | Cross-table aggregate | The posting service (same-transaction, same-lock-order writes) plus `inventory:reconcile` | test-plan.md §15 |
| Exact-retry payload equality / conflicting-retry detection | Requires comparing the incoming request against a *different, already-existing* row | The posting service's collision-handling step | test-plan.md §7/§8 (expanded) |
| `stock_posting_groups` cannot reverse itself (`reverses_posting_group_id <> id`) | **Discovered during implementation, not anticipated in this design's original proposal**: MariaDB rejects any CHECK clause referencing an `AUTO_INCREMENT` column outright (errno 1901), regardless of the expression — `id` is this table's auto-increment primary key, so this specific rule is structurally impossible as a database CHECK on this database version | Three mechanisms together: (1) ordinary auto-increment insert ordering — a row's `id` is assigned only at INSERT time, after every other value is already fixed, so no normal INSERT can reference its own not-yet-assigned id; (2) a narrowly-scoped `BEFORE INSERT` trigger (`trg_stock_posting_groups_no_self_reversal` in the `090010` migration) that catches the one case (1) can't — an explicit, pre-chosen self-referencing `id` supplied directly via raw SQL; (3) the application layer (`InventoryPostingService`, `StockPostingGroup`) never constructs a request capable of self-reference, since it never supplies an explicit `id` | `tests/Feature/Inventory/LedgerSchemaTest.php`: `test_stock_posting_group_self_reversal_is_rejected_via_explicit_id_insert`, `test_stock_posting_group_normal_auto_increment_insert_referencing_a_real_different_group_succeeds`, `test_a_second_group_cannot_reverse_the_same_original_group` |

## Cross-table invariant enforced by the posting service, not the schema

For a given `(company, product, warehouse)`: `stock_positions.quantity_on_hand` must always equal `SUM(stock_bin_positions.quantity_on_hand)` across every bin in that warehouse, whenever the warehouse is bin-tracked. Not a database constraint (a same-transaction, cross-table aggregate CHECK isn't expressible in MariaDB 10.4) — enforced procedurally, by the posting service always writing both rows in the same transaction under the same lock ordering, and verified by the reconciliation tool described in `operations-plan.md`.
