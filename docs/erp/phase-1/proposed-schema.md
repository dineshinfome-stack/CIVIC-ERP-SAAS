# Phase 1 — Proposed Schema Reference (Task 3, Revision 3)

> **Status update (post-implementation):** the Phase 1A tables described
> here (`warehouses`, `warehouse_bins`, `inventory_settings`,
> `product_inventory_settings`, and the three composite tenant indexes)
> are now **implemented** exactly as specified below, confirmed via
> `SHOW CREATE TABLE` and live constraint-enforcement testing — see
> `phase-1a-implementation.md` and `phase-1a-test-report.md`. Any table
> or column scoped to Phase 1B+ described elsewhere in this document
> remains design only.

Precise column-level reference, corrected per the second review-gate
decision. Design only — nothing applied. Written against MariaDB
10.4.32 (confirmed: composite FKs, generated/virtual stored columns
with unique indexes, `CHECK` constraints — including same-row
conditional expressions, corrected from Revision 2's mistaken claim
otherwise, see `proposed-architecture.md` §10a — and triggers with
`SIGNAL` are all available on this version).

**Revision 3 changes in this document**: `warehouses.is_default`
removed; `warehouse_bins` gains generated default-bin-uniqueness
columns; `product_inventory_settings` gains two `CHECK` constraints
(replacing the app-layer-only note from Revision 2); the Phase 1A
migration order is corrected to schema-only (no per-company data
insertion), with composite-index pre-flight guards specified explicitly.

## Conventions (updated)

- `id` — `BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY` for every new
  table.
- `company_id` — `INT UNSIGNED NOT NULL`, matching `companies.id`'s own
  `int(10) unsigned` type.
- **Composite tenant-coherence FKs are used wherever the referenced
  table's identity permits** (see `proposed-architecture.md` §6) — every
  table below states its composite FKs explicitly; a plain single-column
  FK is used only where §6 explains why composite enforcement doesn't
  apply (actor columns, or a table with no target to reference yet).
- Quantity columns: `DECIMAL(18,4)`. Unit cost: `DECIMAL(18,6)`. Value/
  monetary columns: `DECIMAL(18,2)`. (Corrected from Revision 1's
  `15,x` — see `proposed-architecture.md` §3.)
- Every FK from a movement/position/batch/serial/reservation row back to
  `companies`/`products`/`warehouses`/`warehouse_bins`/`product_batches`/
  `product_serials` is `ON DELETE RESTRICT` — no exceptions, including
  `company_id` (see `proposed-architecture.md` §4).

## Composite unique indexes added to pre-existing tables (additive)

Required before any composite FK below can be declared:

- `ALTER TABLE products ADD UNIQUE KEY products_company_id_id_unique (company_id, id);`
- `ALTER TABLE unit_types ADD UNIQUE KEY unit_types_company_id_id_unique (company_id, id);`
- `ALTER TABLE purchase_stock_adjustment_reasons ADD UNIQUE KEY psar_company_id_id_unique (company_id, id);`

Each is a new index only — no existing column, data, or behavior
changes. Confirmed via `SHOW INDEX` (`inventory-data-profile.md`) that
none of these three tables currently has such an index, so this is
purely additive.

## `inventory_settings`

One row per company. **Table created empty by its migration** (no
per-company backfill in the migration itself — corrected in Revision 3,
see `proposed-architecture.md` §14a). For companies created after
Phase 1A ships, a row is created by `CompanyObserver::created()`
(§14c); for companies that already existed beforehand, a row is created
by the guarded `inventory:prepare-company` command (§14b), run
explicitly per company.

| Column | Type | Notes |
|---|---|---|
| `company_id` | `INT UNSIGNED` PK | FK `companies.id` RESTRICT — the PK itself, not a separate `id` |
| `lifecycle_state` | `ENUM('disabled','preparing','active','suspended')` NOT NULL DEFAULT `'disabled'` | |
| `negative_stock_policy` | `ENUM('block','allow')` NOT NULL DEFAULT `'block'` | |
| `default_warehouse_id` | `BIGINT UNSIGNED` NULL | composite FK `(company_id, default_warehouse_id) → warehouses(company_id, id)` RESTRICT |
| `cutover_at` | `DATETIME` NULL | set once, on `preparing → active` |
| `opening_balance_review_status` | `ENUM('not_started','in_progress','completed_with_balances','completed_zero_confirmed')` NOT NULL DEFAULT `'not_started'` | |
| `activated_by` | `INT UNSIGNED` NULL | FK `users.id` SET NULL — actor column, not composite (§6) |
| `activated_at` | `DATETIME` NULL | |
| `created_at`, `updated_at` | timestamp | |

No separate `id`/uniqueness needed beyond the `company_id` primary key
— by construction, exactly one row per company.

## `warehouses`

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | FK `companies.id` RESTRICT |
| `code` | `VARCHAR(50)` NOT NULL | |
| `name` | `VARCHAR(191)` NOT NULL | |
| `address_line` | `VARCHAR(255)` NULL | |
| `gst_registration_id` | `BIGINT UNSIGNED` NULL | forward-compatible only, no FK target exists yet |
| `status` | `ENUM('active','inactive')` NOT NULL DEFAULT 'active' | |
| `added_by`, `last_updated_by` | `INT UNSIGNED` NULL | FK `users.id` SET NULL — actor columns |
| `created_at`, `updated_at` | timestamp | |

**`is_default` removed** (Revision 3 — see `proposed-architecture.md`
§5a): `inventory_settings.default_warehouse_id` is the sole
authoritative default, eliminating this column and the two-field-drift
risk it carried. Constraints: `UNIQUE(company_id, code)`;
**`UNIQUE(company_id, id)`** (composite-FK target for every child
table, including `inventory_settings.default_warehouse_id` itself).

## `warehouse_bins`

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `warehouse_id` | `BIGINT UNSIGNED` NOT NULL | composite FK `(company_id, warehouse_id) → warehouses(company_id, id)` RESTRICT |
| `code` | `VARCHAR(50)` NOT NULL | |
| `name` | `VARCHAR(191)` NOT NULL | |
| `is_default_receiving` | `TINYINT(1)` NOT NULL DEFAULT 0 | |
| `is_default_shipping` | `TINYINT(1)` NOT NULL DEFAULT 0 | |
| `default_receiving_key` | `BIGINT UNSIGNED` **GENERATED ALWAYS AS** (`CASE WHEN is_default_receiving = 1 THEN warehouse_id ELSE NULL END`) **STORED** NULL | see below |
| `default_shipping_key` | `BIGINT UNSIGNED` **GENERATED ALWAYS AS** (`CASE WHEN is_default_shipping = 1 THEN warehouse_id ELSE NULL END`) **STORED** NULL | see below |
| `status` | `ENUM('active','inactive')` NOT NULL DEFAULT 'active' | |
| `created_at`, `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, warehouse_id, code)`;
**`UNIQUE(company_id, id)`** (composite-FK target);
**`UNIQUE(company_id, default_receiving_key)`**; **`UNIQUE(company_id,
default_shipping_key)`** (new in Revision 3 — database-enforced "at
most one default receiving/shipping bin per warehouse," per
`proposed-architecture.md` §5b; both generated columns are `NULL` for
any bin with the corresponding flag off, and MariaDB's multiple-`NULL`
tolerance in unique indexes means only the flagged bin, if any,
participates in the check). The composite FK to `warehouses(company_id,
id)` makes cross-company warehouse/bin pairing **structurally
impossible** — corrected from Revision 1, which only prevented this in
application code.

## `product_inventory_settings`

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `product_id` | `INT UNSIGNED` NOT NULL | composite FK `(company_id, product_id) → products(company_id, id)` RESTRICT |
| `tracking_mode` | `ENUM('none','quantity_only','batch','serial')` NOT NULL DEFAULT 'none' | |
| `valuation_method` | `ENUM('none','fifo','weighted_average')` NOT NULL DEFAULT 'none' | |
| `inventory_unit_id` | `BIGINT UNSIGNED` NULL | composite FK `(company_id, inventory_unit_id) → unit_types(company_id, id)` RESTRICT; **required once `tracking_mode != 'none'`, enforced by a `CHECK` constraint** (corrected in Revision 3 — see below) |
| `reorder_level` | `DECIMAL(18,4)` NULL | **`CHECK (reorder_level IS NULL OR reorder_level >= 0)`** (new in Revision 3) |
| `default_warehouse_id` | `BIGINT UNSIGNED` NULL | composite FK `(company_id, default_warehouse_id) → warehouses(company_id, id)` RESTRICT |
| `negative_stock_policy` | `ENUM('inherit_company','block','allow')` NOT NULL DEFAULT 'inherit_company' | |
| `created_at`, `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, product_id)`; and, corrected from
Revision 2's mistaken "isn't expressible without a trigger" claim
(`proposed-architecture.md` §10a — same-row conditional logic is exactly
what `CHECK` handles):

```sql
ALTER TABLE product_inventory_settings
  ADD CONSTRAINT chk_inventory_unit_required
  CHECK (tracking_mode = 'none' OR inventory_unit_id IS NOT NULL),
  ADD CONSTRAINT chk_reorder_level_non_negative
  CHECK (reorder_level IS NULL OR reorder_level >= 0);
```

## `stock_posting_groups`

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | FK `companies.id` RESTRICT |
| `group_type` | `ENUM('transfer')` NOT NULL | extensible; only `transfer` used in Phase 1B |
| `source_document_type` | `VARCHAR(50)` NULL | |
| `source_document_id` | `BIGINT UNSIGNED` NULL | |
| `created_at` | timestamp | |

## `stock_movements` — the ledger

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `product_id` | `INT UNSIGNED` NOT NULL | composite FK → `products(company_id, id)` RESTRICT |
| `warehouse_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `warehouses(company_id, id)` RESTRICT |
| `bin_id` | `BIGINT UNSIGNED` NULL | composite FK → `warehouse_bins(company_id, id)` RESTRICT; required/forbidden per §7's bin-tracked rule, enforced by the posting service |
| `unit_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `unit_types(company_id, id)` RESTRICT; must equal the product's `inventory_unit_id` (posting-service check, §10) |
| `movement_type` | `ENUM('opening_balance','purchase_receipt','sales_issue','adjustment_increase','adjustment_decrease','transfer_in','transfer_out','reversal')` NOT NULL | |
| `quantity` | `DECIMAL(18,4)` NOT NULL | signed; exactly ±1 when `serial_id` is set |
| `unit_cost` | `DECIMAL(18,6)` NULL | |
| `value_delta` | `DECIMAL(18,2)` NULL | signed |
| `source_document_type` | `VARCHAR(50)` NULL | |
| `source_document_id` | `BIGINT UNSIGNED` NULL | |
| `source_line_type` | `VARCHAR(50)` NULL | |
| `source_line_id` | `BIGINT UNSIGNED` NULL | |
| `posting_group_id` | `BIGINT UNSIGNED` NULL | FK `stock_posting_groups.id` RESTRICT |
| `posting_key` | `VARCHAR(150)` NOT NULL | **service-computed only, never caller-supplied** — see `proposed-architecture.md` §12 |
| `batch_id` | `BIGINT UNSIGNED` NULL | composite FK → `product_batches(company_id, id)` RESTRICT |
| `serial_id` | `BIGINT UNSIGNED` NULL | composite FK → `product_serials(company_id, id)` RESTRICT |
| `reverses_movement_id` | `BIGINT UNSIGNED` NULL | self-referencing FK RESTRICT |
| `reason_id` | `INT UNSIGNED` NULL | composite FK → `purchase_stock_adjustment_reasons(company_id, id)` RESTRICT |
| `occurred_at` | `DATE` NOT NULL | |
| `posted_at` | `DATETIME` NOT NULL DEFAULT CURRENT_TIMESTAMP | |
| `posted_by` | `INT UNSIGNED` NULL | FK `users.id` SET NULL — actor column |
| `note` | `TEXT` NULL | |
| `metadata` | `JSON` NULL | MariaDB: LONGTEXT-backed, non-authoritative context only |
| `reversal_target_key` | `BIGINT UNSIGNED` **GENERATED ALWAYS AS** (`reverses_movement_id`) **STORED** NULL | see below |
| `source_posting_identity` | `VARCHAR(300)` **GENERATED ALWAYS AS** (`CASE WHEN movement_type = 'reversal' THEN NULL ELSE CONCAT_WS(':', company_id, source_document_type, source_document_id, source_line_type, source_line_id, movement_type) END`) **STORED** NULL | see below |

Constraints:
- `UNIQUE(company_id, posting_key)` — idempotency backbone (now
  service-computed, not caller-trusted).
- `UNIQUE(company_id, reversal_target_key)` — at most one reversal per
  movement; MariaDB permits multiple `NULL`s (the vast majority of
  rows, which are never reversed) without collision.
- **`UNIQUE(source_posting_identity)`** — new in this revision; the
  independent, structural "one source line cannot post twice under the
  same movement type" guarantee from `proposed-architecture.md` §12,
  redundant with but independent of the `posting_key` mechanism.
  `company_id` is embedded in the generated expression itself (not a
  separate index column) since a generated column's expression can only
  reference other columns on the same row — functionally equivalent to
  a composite unique index scoped per company.
- No triggers are declared in this DDL reference itself (trigger DDL is
  implementation-detail SQL, not schema-shape); their existence and
  behavior are specified in `proposed-architecture.md` §4 and must be
  created in the same migration that creates this table.
- Indexes: `(company_id, product_id, warehouse_id, posted_at)`,
  `(company_id, source_document_type, source_document_id)`,
  `(company_id, batch_id)`, `(company_id, serial_id)`,
  `(company_id, posting_group_id)`.
- No `deleted_at`.

**`posting_key` computation templates** (service-internal, not
caller-supplied — see `posting-service-design.md`):
- Document-driven: `"{source_document_type}:{source_document_id}:{source_line_id}:{movement_type}"`
- Opening balance: `"opening_balance:{stock_opening_balances.id}"`
- Manual adjustment: `"stock_adjustment:{header_id}:{product_id}"`
- Transfer legs: `"transfer:{transfer_id}:{line_id}:out"` /
  `"transfer:{transfer_id}:{line_id}:in"`
- Reversal: `"reversal:{original_movement_id}"`

## `stock_positions` — warehouse-level projection

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `product_id` | `INT UNSIGNED` NOT NULL | composite FK → `products(company_id, id)` RESTRICT |
| `warehouse_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `warehouses(company_id, id)` RESTRICT |
| `quantity_on_hand` | `DECIMAL(18,4)` NOT NULL DEFAULT 0 | |
| `average_cost` | `DECIMAL(18,6)` NULL | |
| `stock_value` | `DECIMAL(18,2)` NOT NULL DEFAULT 0 | |
| `last_movement_id` | `BIGINT UNSIGNED` NULL | FK `stock_movements.id` RESTRICT |
| `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, product_id, warehouse_id)`. **Always**
updated on every posting for that product+warehouse, bin-specified or
not (corrected — see `proposed-architecture.md` §7).

## `stock_bin_positions` — bin-level projection (new, split from Revision 1)

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `product_id` | `INT UNSIGNED` NOT NULL | composite FK → `products(company_id, id)` RESTRICT |
| `warehouse_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `warehouses(company_id, id)` RESTRICT |
| `bin_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `warehouse_bins(company_id, id)` RESTRICT — **NOT NULL in this table**, unlike a nullable column inside a shared identity |
| `quantity_on_hand` | `DECIMAL(18,4)` NOT NULL DEFAULT 0 | |
| `last_movement_id` | `BIGINT UNSIGNED` NULL | FK `stock_movements.id` RESTRICT |
| `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, product_id, warehouse_id, bin_id)`. A
row exists only when at least one bin-attributed movement has posted
for that combination — created on first use, exactly like
`stock_positions`.

## `stock_reservations`

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `product_id` | `INT UNSIGNED` NOT NULL | composite FK → `products(company_id, id)` RESTRICT |
| `warehouse_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `warehouses(company_id, id)` RESTRICT |
| `bin_id` | `BIGINT UNSIGNED` NULL | composite FK → `warehouse_bins(company_id, id)` RESTRICT |
| `batch_id` | `BIGINT UNSIGNED` NULL | composite FK → `product_batches(company_id, id)` RESTRICT |
| `serial_id` | `BIGINT UNSIGNED` NULL | composite FK → `product_serials(company_id, id)` RESTRICT |
| `quantity_outstanding` | `DECIMAL(18,4)` NOT NULL | **derived-only** — never directly `UPDATE`d, only changed via a `stock_reservation_events` insert in the same transaction |
| `source_document_type` | `VARCHAR(50)` NOT NULL | |
| `source_document_id` | `BIGINT UNSIGNED` NOT NULL | |
| `source_line_id` | `BIGINT UNSIGNED` NULL | |
| `status` | `ENUM('active','released','fulfilled','expired')` NOT NULL DEFAULT 'active' | |
| `posting_key` | `VARCHAR(150)` NOT NULL | service-computed, same convention as movements |
| `expires_at` | `DATETIME` NULL | |
| `created_at`, `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, posting_key)`. Index `(company_id,
product_id, warehouse_id, status)`.

## `stock_reservation_events` — append-only audit history (new)

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `reservation_id` | `BIGINT UNSIGNED` NOT NULL | FK `stock_reservations.id` RESTRICT |
| `event_type` | `ENUM('created','partially_fulfilled','fully_fulfilled','released','expired')` NOT NULL | |
| `quantity_delta` | `DECIMAL(18,4)` NOT NULL | |
| `created_at` | timestamp | |

No `updated_at` — append-only, same immutability spirit as
`stock_movements` (not given the full trigger-enforced treatment in
Phase 1, since reservations aren't activated in any implementation
slice through Phase 1D — revisit when they are).

## `stock_opening_balances`

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `product_id` | `INT UNSIGNED` NOT NULL | composite FK → `products(company_id, id)` RESTRICT |
| `warehouse_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `warehouses(company_id, id)` RESTRICT |
| `quantity` | `DECIMAL(18,4)` NOT NULL | |
| `unit_cost` | `DECIMAL(18,6)` NULL | |
| `as_of_date` | `DATE` NOT NULL | |
| `status` | `ENUM('draft','posted')` NOT NULL DEFAULT 'draft' | |
| `posted_movement_id` | `BIGINT UNSIGNED` NULL | FK `stock_movements.id` RESTRICT |
| `created_by` | `INT UNSIGNED` NULL | FK `users.id` SET NULL |
| `created_at`, `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, product_id, warehouse_id)`.

## `product_batches` — identity and lifecycle only (corrected)

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `product_id` | `INT UNSIGNED` NOT NULL | composite FK → `products(company_id, id)` RESTRICT |
| `lot_code` | `VARCHAR(100)` NOT NULL | internal, mandatory identity |
| `manufacturer_batch_number` | `VARCHAR(100)` NULL | external, no uniqueness |
| `manufactured_date` | `DATE` NULL | |
| `expiry_date` | `DATE` NULL | |
| `status` | `ENUM('active','quarantined','blocked','expired','exhausted')` NOT NULL DEFAULT 'active' | |
| `created_at`, `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, product_id, lot_code)`; **`UNIQUE(company_id,
id)`** (composite-FK target). **No `received_quantity`, `warehouse_id`,
or `bin_id`** — removed per the review decision; see `stock_batch_positions`/
`stock_bin_batch_positions` below. **No uniqueness on
`manufacturer_batch_number`** — deliberate (`proposed-architecture.md` §1).

## `stock_batch_positions` — batch balance per warehouse (new, split)

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `batch_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `product_batches(company_id, id)` RESTRICT |
| `warehouse_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `warehouses(company_id, id)` RESTRICT |
| `quantity_on_hand` | `DECIMAL(18,4)` NOT NULL DEFAULT 0 | |
| `last_movement_id` | `BIGINT UNSIGNED` NULL | FK `stock_movements.id` RESTRICT |
| `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, batch_id, warehouse_id)`. `product_id`
intentionally omitted — derivable via `batch_id`, would only create a
second place to drift (`proposed-architecture.md` §8).

## `stock_bin_batch_positions` — batch balance per bin (new, split)

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | |
| `batch_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `product_batches(company_id, id)` RESTRICT |
| `warehouse_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `warehouses(company_id, id)` RESTRICT |
| `bin_id` | `BIGINT UNSIGNED` NOT NULL | composite FK → `warehouse_bins(company_id, id)` RESTRICT |
| `quantity_on_hand` | `DECIMAL(18,4)` NOT NULL DEFAULT 0 | |
| `last_movement_id` | `BIGINT UNSIGNED` NULL | FK `stock_movements.id` RESTRICT |
| `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, batch_id, warehouse_id, bin_id)`. Row
exists only when the batch's movement was bin-attributed (same
warehouse-is-bin-tracked rule as `stock_bin_positions`).

## `product_serials`

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `company_id` | `INT UNSIGNED` NOT NULL | explicit, not inferred through `product_id` alone |
| `product_id` | `INT UNSIGNED` NOT NULL | composite FK → `products(company_id, id)` RESTRICT; **immutable after creation** (application-enforced, `proposed-architecture.md` §9) |
| `serial_number` | `VARCHAR(150)` NOT NULL | as entered, display value |
| `serial_number_normalized` | `VARCHAR(150)` **GENERATED ALWAYS AS** (`UPPER(TRIM(serial_number))`) **STORED** NOT NULL | comparison identity |
| `current_warehouse_id` | `BIGINT UNSIGNED` NULL | composite FK → `warehouses(company_id, id)` RESTRICT |
| `current_bin_id` | `BIGINT UNSIGNED` NULL | composite FK → `warehouse_bins(company_id, id)` RESTRICT |
| `status` | `ENUM('in_stock','reserved','issued','returned','disposed')` NOT NULL DEFAULT 'in_stock' | governed by the explicit transition table in `proposed-architecture.md` §9 |
| `created_at`, `updated_at` | timestamp | |

Constraints: `UNIQUE(company_id, product_id, serial_number_normalized)`
— corrected from Revision 1's constraint on the raw `serial_number`
column. `UNIQUE(company_id, id)` (composite-FK target). Index
`(company_id, product_id, status)`.

## Migration file order — Phase 1A only (corrected: schema-only, no data)

Per `proposed-architecture.md` §14a, **no Phase 1A migration inserts a
row for any existing company** — every migration below is schema
(tables/columns/indexes/constraints) only. Per-company data creation is
exclusively the guarded `inventory:prepare-company` command's job
(§14b), run explicitly and separately after these migrations are
applied, never as part of them.

1. `add_company_id_id_unique_index_to_products_table` — **guarded**
   (`proposed-architecture.md` §14e: aborts before mutation if any
   pre-flight check fails).
2. `add_company_id_id_unique_index_to_unit_types_table` — guarded,
   independently of migration 1.
3. `add_company_id_id_unique_index_to_purchase_stock_adjustment_reasons_table`
   — guarded, independently of migrations 1-2.
4. `create_warehouses_table` (no `is_default` column; includes
   `UNIQUE(company_id, id)`).
5. `create_warehouse_bins_table` (composite FK to migration 4; includes
   the two generated default-bin-uniqueness columns and their unique
   indexes).
6. `create_inventory_settings_table` (depends on 4, for
   `default_warehouse_id`'s composite FK — table created **empty**, no
   backfill row for any existing company in this migration).
7. `create_product_inventory_settings_table` (depends on 1-3 for its
   composite FKs to `products`/`unit_types`, and on 4; includes the two
   `CHECK` constraints — table created **empty**).

**No "backfill" migration exists in this revision** — Revision 2's step
7 (`backfill_inventory_settings_for_existing_companies`) is removed
entirely; that data creation now happens exclusively via
`inventory:prepare-company`, run once per company, explicitly, with a
dry-run and a report, never automatically as a side effect of deploying
these migrations.

Migrations after these seven (`stock_movements`, both position tables,
posting groups, reservations, opening balances, batches, serials, and
their position tables) belong to Phase 1B/1C/1D respectively and are
**not** proposed for creation in this slice — listed for completeness
in `proposed-architecture.md` §15 and detailed again, with exact
ordering, at each phase's own review-gate submission.

**Reordering note, retained from Revision 2**: `warehouses`/
`warehouse_bins` are created before `inventory_settings` because
`inventory_settings.default_warehouse_id` needs `warehouses` to already
exist for its composite FK to be declared in the same migration that
creates the table, avoiding a later ALTER-to-add-FK step.
