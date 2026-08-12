# Phase 1 — Proposed Canonical Architecture (Task 3, Revision 3)

> **Status update (post-implementation):** the Phase 1A portions of this
> document (schema, composite tenant indexes, lifecycle state machine,
> warehouse/bin services, preparation command, company provisioning/
> deletion, permissions/UI) are now **implemented** — see
> `phase-1a-implementation.md` for what was actually built and any
> deviations, and `phase-1a-test-report.md`/`phase-1a-final-report.md`
> for verification evidence. Everything scoped to Phase 1B/1C/1D
> (stock movements/positions, opening balances, conversion, batches,
> serials, reservations, purchase integration, Delivery Challan, GST,
> accounting) remains **design only** — no code exists for it.

**Revision 3** — the final Phase 1A correction pass, narrowly scoped:
the decimal library decision, a correction to Revision 2's own claim
about conditional `NOT NULL` requiring a trigger (it doesn't, for the
same-row case — see §10a), removing `warehouses.is_default` in favor of
single-authority `inventory_settings.default_warehouse_id`, generated-column
default-bin uniqueness, schema-only Phase 1A migrations plus a separate
guarded preparation command, an actual audit of every company-creation
and company-deletion code path (not a design assumption), and
composite-index migration guards. Revision 2's Phase 1B/1C/1D-scoped
content (§1, §2 restated, §4 partially, §6-§9, §11-§14) is materially
unchanged except where explicitly noted below. Still design only — no
migration or application code exists.

## 1. Batch identity — corrected

**Rejected**: Revision 1's `product_batches.batch_number` (single field,
no uniqueness). **Replaced** with two distinct fields:

- `lot_code` — internal, **mandatory**, `UNIQUE(company_id, product_id,
  lot_code)`. This is the identity the ledger and every batch-position
  row key against.
- `manufacturer_batch_number` — external/supplier value, **nullable**,
  no uniqueness constraint of any kind (suppliers legitimately reuse
  their own numbering across shipments/products; nothing about this
  application can or should assert otherwise).

If a future UI exposes only one field to the user, that field populates
`lot_code` — the internal identity always exists, regardless of whether
the external number is ever captured. This resolves the ambiguity
Revision 1 left open (a rejected, undecided design point) into a
concrete rule.

**Also corrected**: `product_batches` no longer stores
`received_quantity`, `warehouse_id`, or `bin_id` as authoritative
fields. A batch can be received more than once and split across
multiple warehouses/bins — a single "current location"/"received
quantity" field on the identity row would misrepresent that from day
one. `product_batches` is now **identity and descriptive lifecycle
facts only**: `lot_code`, `manufacturer_batch_number`,
`manufactured_date`, `expiry_date`, `status`. All quantity and location
facts move to the location-granular projection in §8.

## 2. Negative stock — approved, sharpened

Approved as proposed: company-level default (`inventory_settings.negative_stock_policy`,
new table, §5), per-product override
(`product_inventory_settings.negative_stock_policy`,
`inherit_company|block|allow`), company default is **`block`**.

**Sharpened per instruction**: the check happens against the **same
locked `stock_positions`/`stock_bin_positions` row** the posting
transaction already holds under `SELECT ... FOR UPDATE` (§`posting-service-design.md`
§7) — never a separate, later, unlocked re-check. This was already the
design intent in Revision 1; restated here as an explicit invariant
because it's load-bearing for correctness under concurrency (a
second, unlocked check could pass against a balance that's since
changed).

**New, explicit rule**: legacy negative balances found during migration
analysis (`migration-and-cutover-plan.md` §8) **halt that product for
human review and nothing else** — they never cause
`inventory_settings.negative_stock_policy` (or any product's override)
to be silently set to `allow`. The migration tool has no code path that
writes to `negative_stock_policy` at all; policy is set only by explicit
admin action, structurally incapable of being an automatic side effect
of what the tool happens to find.

## 3. Precision — corrected

**Rejected**: Revision 1's `DECIMAL(15,4)`/`DECIMAL(15,2)`.
**Replaced**:

| Column class | Type |
|---|---|
| Quantities (`stock_movements.quantity`, every position/reservation quantity) | `DECIMAL(18,4)` |
| Unit cost | `DECIMAL(18,6)` |
| Value deltas, stock value | `DECIMAL(18,2)` |

**PHP-side arithmetic — decided**: `brick/math`'s `BigDecimal` (not
`bcmath`) is the library, confirmed already present transitively in
`composer.lock` (pulled in by `laravel/framework` itself, plus
`ramsey/uuid` and others — version `0.17.2` currently resolved). **This
applies to Phase 1B, not Phase 1A**: Phase 1A performs no ledger
arithmetic at all (no `stock_movements`, no posting service exist yet in
this slice), so no dependency change happens now. When Phase 1B is
implemented, `brick/math` is added as an **explicit root dependency** in
`composer.json` (currently absent — verified: `grep brick/math
composer.json` finds nothing today, only `composer.lock`) — inventory
correctness must not rely on it continuing to be pulled in transitively
by an unrelated package; if that package ever drops the dependency in a
future `composer update`, this subsystem's own requirement must survive
that unaffected. Every quantity/cost/value computation in the posting
service and reconciliation tooling (Phase 1B) wraps values in
`BigDecimal`, never a native PHP `float`, for every add/subtract
touching `stock_positions.quantity_on_hand`,
`stock_batch_positions`/`stock_bin_positions` balances, and any
weighted-average cost recomputation. Binary floating-point is
structurally excluded from this subsystem's math, not just avoided by
convention — the service's internal value objects wrap `BigDecimal`
specifically, so a future contributor cannot accidentally reintroduce a
plain PHP scalar `+`/`-` expression without a type error.

**Precision validation against real data**: checked directly —
`civicdemo`'s only quantity values in existence today
(`products.opening_stock=25`, `purchase_stock_adjustments.net_quantity=25`,
`quantity_adjustment=0`) are all whole numbers. **This gives no
evidence either way about whether four decimal places are sufficient
for real fractional-quantity goods** (weight/length/volume-tracked
products), because no such data exists in this environment to check
against. This is reported, not assumed: **re-validate this specific
question at Phase 1C**, when the legacy-data conversion tool runs
against a real customer's actual historical quantities for the first
time — if any existing value requires more than four decimal places to
represent exactly, Phase 1C's dry-run analyzer must detect and report
it (a new, explicit check added to that tool's design, not left
implicit) before any opening balance referencing that value is posted.

## 4. Ledger immutability — defense in depth

Four independent layers, not one:

1. **Eloquent model layer**: `StockMovement` overrides `update()`,
   `delete()`, and any soft-delete trait entirely absent — the model
   throws `LedgerMovementImmutableException` from `update()`/`delete()`
   unconditionally once the model `exists` (i.e., has already been
   persisted); creation (`save()` on a new instance) remains the only
   permitted write. Mass-assignment is guarded the same way this
   codebase already guards `PurchaseStockAdjustment`/`PurchaseProduct`
   (empty `$fillable` — every field set individually inside the posting
   service, never from raw request input).
2. **No repository/service method exists to modify a movement.**
   `InventoryPostingService` has no `updateMovement()`/`deleteMovement()`
   — the class's public surface is exhaustively enumerated in
   `posting-service-design.md`, and correction is always `reverse()`,
   never an edit.
3. **Database triggers** (`BEFORE UPDATE`, `BEFORE DELETE` on
   `stock_movements`) — `SIGNAL SQLSTATE '45000'` unconditionally,
   independent of and redundant with layers 1-2, so a raw
   `DB::table('stock_movements')->where(...)->update(...)` or a future
   contributor bypassing the Eloquent model entirely is still stopped at
   the database, not just at the ORM. Confirmed available: MariaDB
   10.4.32 (`inventory-data-profile.md` §1) supports triggers and
   `SIGNAL`.
4. **Corrections are new reversal movements only** (§12). **Rebuild
   tooling** (`operations-plan.md`) may only rewrite `stock_positions`/
   `stock_bin_positions`/batch-position projections — it has no code
   path touching `stock_movements` at all, enforced by the same
   trigger layer 3 already blocks it.

**FK delete behavior, corrected**: no `ON DELETE CASCADE` from
`companies`, `products`, `warehouses`, `warehouse_bins`,
`product_batches`, or `product_serials` to `stock_movements` (or to any
position/reservation table referencing them) — **every one of these FKs
is `RESTRICT`**, including `company_id` (a company with any posted
movement cannot be hard-deleted at all; since `RESTRICT` only blocks
when a referencing row genuinely exists, a company that has never
activated inventory is unaffected). This is a deliberate reversal of
this codebase's own app-wide `companies.id ON DELETE CASCADE`
convention, scoped narrowly to ledger-adjacent tables only — every other
table's existing cascade behavior is untouched.

**Archival policy, in place of physical deletion**: a company/product/
warehouse/bin with ledger history cannot be deleted; it is
**deactivated** instead (`companies`/`products` already have a
`status`-style concept in places, `warehouses`/`warehouse_bins` already
propose `status='inactive'` in this design — reused rather than
inventing a parallel mechanism). A masters-deletion attempt against a
row with ledger history surfaces the specific `RESTRICT` violation as a
clean, actionable error ("cannot delete: N posted movements reference
this warehouse — deactivate it instead"), not a raw SQL exception.

**Test teardown / `migrate:fresh` compatibility, explained**:
- `migrate:fresh`/`DROP TABLE` never triggers row-level `BEFORE
  UPDATE`/`BEFORE DELETE` triggers — dropping a table is DDL, not a
  per-row DML operation, so the immutability triggers never fire during
  a guarded fresh-migration test cycle. No special handling needed.
- Tests using `DatabaseTransactions` (this codebase's default pattern)
  roll back at the storage-engine level, which also never invokes
  row-level triggers — naturally compatible.
- The one real conflict: this codebase's own established **real
  multi-process concurrency tests** (`EstimateNumberingConcurrencyTest`
  and siblings) run outside any shared transaction and clean up their
  own rows explicitly in `tearDown()` via targeted `Model::delete()`
  calls, since separate OS processes can't share a parent transaction to
  roll back. A genuine, unconditional `BEFORE DELETE` trigger would
  block that cleanup too. **Resolution**: the trigger checks for a
  session variable (`@stock_movements_maintenance_mode`), set only by a
  new test-support helper that itself requires
  `DatabaseSafetyGuard::ensureSafeToDestroy()` to have already passed
  (i.e., provably not `civicdemo`) before it will set the variable —
  tying the one sanctioned bypass to the exact same safety mechanism
  every other destructive test operation in this codebase already
  trusts, rather than inventing a second, parallel escape hatch.
  Application code never sets this variable under any circumstance.

## 5. Company inventory configuration and cutover — corrected

**Rejected**: Revision 1's single `companies.uses_inventory_ledger`
boolean. **Replaced** with a dedicated `inventory_settings` table (one
row per company, created in `disabled` state alongside every company —
see `migration-and-cutover-plan.md`):

`company_id` (PK, FK `companies.id` RESTRICT — not CASCADE, per §4),
`lifecycle_state` (`ENUM('disabled','preparing','active','suspended')`
NOT NULL DEFAULT `'disabled'`), `negative_stock_policy`
(`ENUM('block','allow')` NOT NULL DEFAULT `'block'`),
`default_warehouse_id` (nullable FK `warehouses.id` RESTRICT — nullable
because it's set during `preparing`, before which no warehouse need
exist yet), `cutover_at` (nullable `DATETIME` — set once, on
`preparing → active`), `opening_balance_review_status`
(`ENUM('not_started','in_progress','completed_with_balances','completed_zero_confirmed')`
NOT NULL DEFAULT `'not_started'` — the last two values distinguish "we
reviewed and posted real balances" from "we reviewed and explicitly
confirmed there was nothing to migrate," per the instruction that zero
opening balance must be an explicit confirmation, not an assumption),
`activated_by` (nullable FK `users.id` SET NULL), `activated_at`
(nullable `DATETIME`), `created_at`/`updated_at`.

**Lifecycle service**: a dedicated
`App\Services\InventorySettingsLifecycleService` is the only writer of
`lifecycle_state`. Valid transitions, enforced explicitly (an invalid
transition attempt throws, never silently no-ops):

```
disabled   -> preparing   (admin starts setup - no gate)
preparing  -> active      (all five activation gates below must pass)
preparing  -> disabled    (admin abandons setup before any movement posted - allowed, since nothing irreversible has happened yet)
active     -> suspended   (admin pauses posting - always allowed)
suspended  -> active      (admin resumes - re-checks the same five gates, since e.g. the default warehouse could have been deactivated while suspended)
active     -> disabled    (NEVER - would imply erasing/hiding ledger history; not a reachable transition)
suspended  -> disabled    (NEVER, same reason)
```

**Activation gates** (`preparing → active`, and re-checked on
`suspended → active`), all five required:

1. `default_warehouse_id` is set and references an `active`-status
   warehouse.
2. Every product with `track_inventory='1'` (or, post-cutover, every
   product the company has explicitly enabled) has a valid
   `product_inventory_settings` row (§10's `inventory_unit_id`
   populated, `tracking_mode` set).
3. The legacy-data conversion tool (`migration-and-cutover-plan.md`)
   reports zero halted/ambiguous products remaining for this company.
4. `opening_balance_review_status` is `completed_with_balances` or
   `completed_zero_confirmed` — never `not_started`/`in_progress`.
5. `inventory:reconcile --company={id}` reports zero drift.

**§5a. One authoritative default warehouse — corrected**: `warehouses.is_default`
is **removed entirely** from this design (it existed in Revision 2
alongside `inventory_settings.default_warehouse_id` — two independent
fields recording the same fact would eventually drift, exactly the kind
of "two structurally different, uncoordinated" state this whole phase
exists to eliminate, per `docs/erp/phase-0/phase-1-schema-proposal.md`'s
own opening rationale). `inventory_settings.default_warehouse_id` is the
**sole** authoritative company default, for every purpose, everywhere.

A new `App\Services\WarehouseService` (Phase 1A scope) owns every
default-warehouse-affecting action:

- **Set/change the default**: updates `inventory_settings.default_warehouse_id`
  inside one transaction — there is no second field to keep in sync, so
  this is a single-row `UPDATE`, not a flip-old-off/flip-new-on pair
  (simpler than Revision 2's mechanism, and only possible because the
  is_default removal collapses two operations into one).
- **Cross-company rejection**: the composite FK
  `inventory_settings(company_id, default_warehouse_id) → warehouses(company_id, id)`
  (§6) makes assigning another company's warehouse as default
  structurally impossible, backed by the same explicit service-level
  check as every other relationship in this design.
- **Prevent deactivating the current default**: `WarehouseService::deactivate()`
  checks whether the target warehouse is the calling company's current
  `inventory_settings.default_warehouse_id` and rejects with a clear
  error ("cannot deactivate: this is the company's default warehouse —
  choose a different default first") if so — checked before the status
  flip, not discovered afterward as a broken reference.
- **Prevent deletion of a referenced/default warehouse**: the same
  `RESTRICT` FK from `inventory_settings.default_warehouse_id` (and,
  once Phase 1B/1D exist, from `stock_movements`/`stock_positions`/
  `product_batches`/`product_serials`) already makes this structurally
  true; `WarehouseService::delete()` checks and surfaces the specific
  reason before attempting the query, per §4's "clean, actionable
  error" standard.
- **Require an active default before `preparing → active`**: gate 1
  (§ below) is restated precisely against this single field —
  `inventory_settings.default_warehouse_id IS NOT NULL AND` that
  warehouse's `status = 'active'`.

**The seeded `MAIN` warehouse is not automatically authoritative.**
Per the corrected §5b/preparation-command design below, a company's
`MAIN` warehouse can exist while `inventory_settings.default_warehouse_id`
is still `NULL` — existence and "is the chosen default" are two
different facts, and only the second is gated. Assigning `MAIN` as the
actual default is one explicit `WarehouseService::setDefault()` call
(itself part of the guarded preparation flow, but a distinct, visible
step, not an implicit side effect of the warehouse merely existing).

**§5b. Default-bin uniqueness — database-enforced, not service-only**:
`warehouse_bins.is_default_receiving`/`is_default_shipping` each get a
generated, stored column expressing "this bin's warehouse identity, but
only when the flag is set":

```
default_receiving_key BIGINT UNSIGNED
  GENERATED ALWAYS AS (CASE WHEN is_default_receiving = 1 THEN warehouse_id ELSE NULL END) STORED,
default_shipping_key BIGINT UNSIGNED
  GENERATED ALWAYS AS (CASE WHEN is_default_shipping = 1 THEN warehouse_id ELSE NULL END) STORED,
UNIQUE(company_id, default_receiving_key),
UNIQUE(company_id, default_shipping_key)
```

For any bin with the flag off, the generated column is `NULL`, and
MariaDB permits unlimited `NULL`s in a unique index without collision
(the same mechanism already used for `reversal_target_key`/
`source_posting_identity` in Phase 1B's design) — so only the *one* bin
per warehouse that has the flag *on* participates in the uniqueness
check at all, and a second attempt to flip the flag on for a different
bin in the same warehouse collides cleanly at the database level, not
merely in application code. **Transactional service logic is retained**
(`WarehouseBinService::setDefaultReceiving()`/`setDefaultShipping()`
flip the old default off and the new one on inside one locked
transaction, exactly like Revision 2's original warehouse-default
mechanism) — the generated column is the enforcement backstop, not a
replacement for doing the flip correctly in the first place; a
service that got the flip order wrong would still hit the unique
constraint and roll back cleanly rather than silently leaving two
defaults or zero.

**Rollback/suspension behavior after activation**: `suspended` **stops
all new postings** (the posting service's first validation step checks
`inventory_settings.lifecycle_state === 'active'` and rejects otherwise
— principle-level, applies to every movement type uniformly) but
**never deletes, hides, or alters existing `stock_movements` history** —
suspension is a forward-only pause, fully reversible back to `active`
once whatever issue caused it is resolved. There is no "rollback to
before activation" — per §4's immutability guarantee, that would require
deleting ledger history, which this design never permits. A company
that activated in error is suspended and, if truly necessary, a fresh
company/tenant is the only way to get a clean slate — noted as a real,
accepted limitation, not hidden.

## 6. Database-enforced tenant coherence — corrected

**Rejected**: relying on `HasCompany`/observers/service checks alone.
**Replaced**: composite foreign keys wherever the referenced table's own
identity permits it.

**Mechanism**: MariaDB (InnoDB) supports a composite FK against a
composite unique key on the parent. Every table this design's children
reference against gets an **additional** `UNIQUE(company_id, id)` index
(alongside its existing single-column `PRIMARY KEY(id)` — both coexist;
this is purely additive, confirmed via `SHOW INDEX` that no such
composite index exists on `products` today). A child row's FK is then
declared as `FOREIGN KEY (company_id, warehouse_id) REFERENCES
warehouses(company_id, id)` — which makes it **structurally impossible**
for a child row to reference a parent whose `company_id` differs from
its own, because the FK requires both columns to jointly match a real
parent row.

Applied to:

| Child table | Composite FK |
|---|---|
| `warehouse_bins` | `(company_id, warehouse_id) → warehouses(company_id, id)` |
| `product_inventory_settings` | `(company_id, product_id) → products(company_id, id)`; `(company_id, default_warehouse_id) → warehouses(company_id, id)`; `(company_id, inventory_unit_id) → unit_types(company_id, id)` |
| `stock_movements` | `(company_id, product_id) → products(company_id, id)`; `(company_id, warehouse_id) → warehouses(company_id, id)`; `(company_id, bin_id) → warehouse_bins(company_id, id)` when set; `(company_id, batch_id) → product_batches(company_id, id)` when set; `(company_id, serial_id) → product_serials(company_id, id)` when set; `(company_id, unit_id) → unit_types(company_id, id)` |
| `stock_positions`, `stock_bin_positions`, `stock_batch_positions`, `stock_bin_batch_positions` | Same pattern against `products`/`warehouses`/`warehouse_bins`/`product_batches` |
| `stock_reservations` | Same pattern against `products`/`warehouses`/`warehouse_bins`/`product_batches`/`product_serials` (all nullable-optional per §13) |
| `product_batches`, `product_serials` | `(company_id, product_id) → products(company_id, id)` |
| `inventory_settings` | `(company_id, default_warehouse_id) → warehouses(company_id, id)` |

**New composite unique indexes required on pre-existing tables**
(additive, safe, no behavior change): `products` gains
`UNIQUE(company_id, id)`; `unit_types` gains `UNIQUE(company_id, id)`;
`purchase_stock_adjustment_reasons` gains `UNIQUE(company_id, id)` (so
`stock_movements.reason_id` can be composite-enforced too, reusing this
existing master-data table rather than inventing a parallel one, per
the "avoid speculative complexity" constraint).

**Explicit service validation is retained as defense in depth** —
`InventoryPostingService::validate()` still checks every relationship's
`company_id` match explicitly before ever reaching the database, both
because a clean application-level error is better UX than a raw FK
violation, and because principle 4 from the original design
(`proposed-architecture.md` Revision 1) — never trust one layer alone —
still applies.

**What MariaDB genuinely cannot enforce, and why**:

- **"Only one default warehouse per company"** — no longer a conditional-uniqueness
  problem at all, corrected in §5a: removing `warehouses.is_default`
  and making `inventory_settings.default_warehouse_id` the sole field
  makes "at most one default" trivially true by construction (it's a
  single nullable column, not a predicate over many rows). **"Only one
  `active` `inventory_settings` row per company"** is likewise trivially
  true since `inventory_settings.company_id` is itself the primary key.
  Both examples from Revision 2 are retired by this correction — the
  *default-bin* case below is the real remaining instance of this
  category.
- **"At most one `is_default_receiving=1` and one `is_default_shipping=1`
  bin per warehouse"** — genuinely conditional uniqueness, and genuinely
  needed (unlike the warehouse case above, there's no single-column
  redesign that eliminates it — a warehouse can have many bins, so
  "the default one" is inherently a predicate over a one-to-many
  relationship). **Enforced at the database level** via generated
  columns, not application code alone — see §5b.
- **`reverses_movement_id`'s "at most one reversal per movement"** and
  **§12's "one source line cannot post twice per movement type"** — both
  are *conditional* uniqueness over a nullable/typed subset of rows, not
  expressible as a plain unique index; both use the generated-stored-column
  workaround already established in Revision 1's `reversal_target_key`
  pattern (extended in §12).
- **Actor columns** (`added_by`, `posted_by`, `activated_by`,
  `created_by`) are **intentionally excluded** from composite tenant
  enforcement — an acting user's own company is not required to equal
  the record's company (e.g., a superadmin or a future cross-company
  support action), so these remain plain single-column FKs to
  `users.id`, `SET NULL`, exactly as `products.added_by` already works
  today. This is a deliberate exclusion, not an oversight.
- **`warehouses.gst_registration_id`** — no target table exists in this
  phase (forward-compatible column only, per Revision 1); no FK of any
  kind is defined yet, composite or otherwise, until whichever future
  phase creates the referenced table.

## 7. Bin-level stock — corrected

**Rejected**: Revision 1's single `stock_positions` keyed only by
`(company_id, product_id, warehouse_id)`, with bin-level balance "computed
on demand" and no maintained projection.

**Replaced** with two separate, always-consistent, both-rebuildable
tables — chosen as two tables specifically to avoid a nullable `bin_id`
inside a uniqueness identity (MariaDB, like standard SQL, treats
multiple `NULL`s in a unique index as non-conflicting, which would
silently permit duplicate "no bin" rows if `bin_id` were nullable inside
a single table's unique key):

- **`stock_positions`** — `UNIQUE(company_id, product_id, warehouse_id)`,
  **always** updated on every posting against that product+warehouse,
  regardless of whether a bin was specified. This is the warehouse-level
  aggregate.
- **`stock_bin_positions`** — `UNIQUE(company_id, product_id,
  warehouse_id, bin_id)`, `bin_id` **NOT NULL** in this table (a row
  only ever exists when a bin was actually specified) — updated
  atomically alongside `stock_positions` in the same posting
  transaction whenever a movement carries a `bin_id`.

Both are independently rebuildable from `stock_movements` by the same
reconciliation tooling (`operations-plan.md`), and — because
`stock_bin_positions` rows only exist for bin-specified postings —
`SUM(stock_bin_positions.quantity_on_hand) WHERE warehouse_id = X`
should always equal `stock_positions.quantity_on_hand` for that same
warehouse **if and only if** that warehouse is fully bin-tracked (see
next paragraph); the reconciliation tool checks this specific
sub-invariant too, not just each table's own agreement with the ledger.

**Whether a posting requires a bin — resolved, not left ambiguous**: a
warehouse is either **bin-tracked** (it has at least one `active`
`warehouse_bins` row) or **not bin-tracked** (zero bins). The posting
service checks this at validation time: if the target warehouse is
bin-tracked, `bin_id` is **required** on the request (rejected if
omitted); if not bin-tracked, `bin_id` must be `NULL`/absent (rejected
if supplied). This is a simple, deterministic, warehouse-level binary
rule — no per-product override, no partial-bin-tracking state — chosen
specifically so stock can never "disappear into an ambiguous null-bin
bucket": once a warehouse has bins, every movement against it is
bin-attributed, full stop.

## 8. Batch placement — corrected

**Rejected**: Revision 1's one-row-per-batch `stock_batch_positions`
keyed only by `batch_id`. **Replaced**, mirroring §7's split exactly
(same nullable-bin-in-unique-key reasoning):

- **`stock_batch_positions`** — `UNIQUE(company_id, batch_id,
  warehouse_id)` — a batch's balance **per warehouse** (a batch/lot
  commonly gets distributed across multiple warehouses after a single
  receipt, so warehouse-granularity, not a single row, is required from
  day one).
- **`stock_bin_batch_positions`** — `UNIQUE(company_id, batch_id,
  warehouse_id, bin_id)`, `bin_id` NOT NULL, present only when the
  batch's movements were bin-attributed (governed by the exact same
  warehouse-is-bin-tracked rule as §7 — a batch inherits its
  bin-requirement from whichever warehouse it's being posted into, not
  a separate setting).

`product_id` is intentionally **not** part of either table's identity —
it's redundant (derivable via `batch_id → product_batches.product_id`)
and including it would only create a second place that value could
drift from the first; `company_id` is included directly (not only
inferred through the join) purely for the composite-FK tenant-coherence
mechanism in §6, which needs it present on the row itself.

`product_batches` (§1) carries no location or quantity field — full
stop; those facts live exclusively in these two projection tables, both
independently rebuildable from `stock_movements WHERE batch_id = ...`.

**FEFO selection**, revised to operate correctly against this design:
candidate batches are selected by joining `product_batches` (filtered
`status='active'`) to `stock_batch_positions` (filtered
`quantity_on_hand > 0`), ordered by `product_batches.expiry_date ASC` —
a real, positive, warehouse-scoped balance is what makes a batch a
legitimate FEFO candidate, not merely the batch record existing.

## 9. Serial-number rules — corrected and extended

`UNIQUE(company_id, product_id, serial_number)` retained (product-scoped,
not global — rationale unchanged from Revision 1: no universal serial
authority exists, and two different products can legitimately share a
serial string).

**New, explicit rules**:

- **Quantity is always exactly ±1** for any serial-linked movement
  (receipt/issue/transfer both legs) — enforced by the posting service
  rejecting any `serial_id`-carrying request where `abs(quantity) != 1`.
- **A serial belongs to one product permanently.** `product_serials.product_id`
  is immutable after the row is first created — enforced the same way
  as `stock_movements`' own immutability (model-layer rejection of any
  attempt to change `product_id` on an existing serial row; no business
  scenario in this design ever needs to "move" a serial to a different
  product — a data-entry error here is corrected by disposing the
  wrong-product serial and creating a fresh one, not by editing it).
- **Current status/location is a rebuildable projection, and — unlike a
  batch — legitimately a single mutable field on the identity row
  itself.** This is a deliberate difference from §8's batch design, not
  an inconsistency: a serial is physically atomic (one unit can only be
  in exactly one place at a time), so `product_serials.status`/
  `current_warehouse_id`/`current_bin_id` is exactly analogous to
  `stock_positions` — a single-valued, always-current, rebuildable cache
  of "what does the ledger say right now" — whereas a batch is
  physically divisible across many locations simultaneously, which is
  why it needs a genuine multi-row projection table instead. The
  physical semantics of the two entities are different, so their
  storage shapes are different by design.
- **Transfers update serial location atomically with both movement
  legs** — a serial transfer posts both `transfer_out`/`transfer_in`
  legs (§11's posting-group mechanism) **and** updates
  `product_serials.current_warehouse_id`/`current_bin_id`/`status` in
  the same transaction — never a separate, later update.
- **Receipt of an already-active serial is rejected** (retained from
  Revision 1: any `(company_id, product_id, serial_number)` currently in
  a non-`disposed` state cannot be received again).
- **Returns follow an explicit, enumerated state transition table** —
  not an open-ended status field:

  ```
  in_stock  -> reserved   (reservation created, §13)
  reserved  -> in_stock   (reservation released)
  reserved  -> issued     (fulfillment)
  in_stock  -> issued     (direct issue, no prior reservation)
  issued    -> returned   (customer/document return)
  returned  -> in_stock   (return accepted back into saleable stock)
  returned  -> disposed   (damaged/unsellable return)
  in_stock  -> disposed   (direct write-off)
  ```
  Any transition not listed (e.g., `issued -> disposed` directly,
  skipping `returned`) is rejected by the posting service — a business
  rule, not a database CHECK constraint (MariaDB CHECK constraints
  cannot reference the row's *previous* value, only the row being
  written), enforced in the same validation step as every other posting
  rule.

- **Case sensitivity — resolved**: `serial_number` is stored and
  displayed exactly as entered (preserving the user's original
  casing/formatting), but uniqueness and lookup are enforced against a
  **normalized comparison identity** — a generated, stored column
  `serial_number_normalized` (uppercased, trimmed), with the actual
  `UNIQUE(company_id, product_id, serial_number_normalized)` constraint
  placed on *that* column, not the display column. This prevents
  `"ABC123"` and `"abc123"` being treated as two different physical
  units (the overwhelmingly likely real-world intent) while never
  discarding what the user actually typed.

## 10. Unit handling — corrected

**New column**: `product_inventory_settings.inventory_unit_id` — the
product's one canonical/base unit for every ledger purpose, required
(`NOT NULL`) once `tracking_mode != 'none'`.

**New posting-service rule**: a movement's `unit_id` must equal the
product's `inventory_unit_id` exactly — **any mismatch is rejected
outright**, never silently accepted or converted. No conversion table,
factor, or logic exists anywhere in this design (confirmed, per
`stock-semantics-audit.md` §1, none exists in the current application
either). Unit conversion is explicitly named as a **separate, future,
independently-reviewed capability** — Phase 1 does not attempt a partial
or implicit version of it.

## 10a. Inventory-unit presence — corrected (CHECK, not a trigger)

**Revision 2 incorrectly claimed** that enforcing "`inventory_unit_id`
is required once `tracking_mode != 'none'`" at the database level
"isn't expressible without a trigger." **This was wrong, and is
corrected here.** MariaDB 10.4's `CHECK` constraints evaluate a boolean
expression against the row being written, and **can reference multiple
columns on that same row** — they cannot reference other rows, other
tables, or a row's *previous* value (which is genuinely why the
reversal-uniqueness and serial-state-transition rules in §9/§12 need a
trigger or generated column instead), but a same-row conditional
requirement like this one is exactly what `CHECK` is for:

```sql
ALTER TABLE product_inventory_settings
  ADD CONSTRAINT chk_inventory_unit_required
  CHECK (tracking_mode = 'none' OR inventory_unit_id IS NOT NULL);
```

Added alongside a second, equally same-row `CHECK`:

```sql
ALTER TABLE product_inventory_settings
  ADD CONSTRAINT chk_reorder_level_non_negative
  CHECK (reorder_level IS NULL OR reorder_level >= 0);
```

**Application-level validation is retained as defense in depth**
(unchanged principle) — a clean, specific error from the request
validation layer is better UX than a raw `CHECK` violation reaching the
user, and the constraint is the backstop that makes the invariant true
even for a write path that bypasses application validation entirely
(a console command, a direct query, a future bug). Both migrations
creating these constraints include a **live-schema test** (proposed in
`test-strategy.md`) that attempts a raw, application-bypassing `INSERT`
violating each `CHECK` directly against the database and asserts MariaDB
itself rejects it — proving the constraint is real and active, not just
present in a migration file that might silently no-op on this MariaDB
version.

## 11. Transfers and posting groups — new

**New table**: `stock_posting_groups` — `id`, `company_id`,
`group_type` (`ENUM('transfer', ...)`, extensible), `source_document_type`/
`source_document_id` (nullable), `created_at`. `stock_movements` gains a
nullable `posting_group_id` FK (`RESTRICT`) to this table.

A transfer between two warehouses (or two bins within one warehouse)
always posts **two** movements — `transfer_out` at the source,
`transfer_in` at the destination — sharing one `posting_group_id`,
**inside one transaction**:

- **Posting keys are structured and distinct per leg**:
  `"transfer:{transfer_id}:{line_id}:out"` and
  `"transfer:{transfer_id}:{line_id}:in"` — both still protected by
  `UNIQUE(company_id, posting_key)`.
- **Deterministic lock ordering**: both target position rows (and bin
  position rows, if either side is bin-tracked) are locked in a single
  fixed order — sorted by `(warehouse_id, product_id)` ascending,
  regardless of which is logically "source" or "destination" — the
  general form of the ordering rule Revision 1 already established,
  now stated precisely for the two-row case a transfer actually needs.
- **Both legs post atomically or neither does** — one `DB::transaction()`
  covering both movement inserts and both position updates; any failure
  on either leg rolls back both.
- **Retry behavior**: if the exact same transfer is submitted again
  (both posting keys already exist), the service does **not** throw a
  raw duplicate-key error — it catches the collision, loads the existing
  `stock_posting_groups` row and its two movements, and returns them,
  exactly matching this codebase's own established "resolves to the
  existing result" idempotency pattern (`PublicUrlController::estimateAccept()`).

## 12. Source and reversal identity — strengthened

**Rejected**: Revision 1's free-form, caller-supplied `posting_key`
string as the *only* idempotency mechanism (a caller could accidentally
use two different key strings for what should be the same logical
event, defeating the protection).

**Replaced**: `posting_key` is no longer accepted as caller input at
all — the posting service **computes it deterministically** from
structured fields (`source_document_type`, `source_document_id`,
`source_line_type`, `source_line_id`, `movement_type`, and, for
transfers, the leg) using the exact templates in `proposed-schema.md`.
A caller cannot get this wrong, because a caller never writes it.

**Additional, independent, database-enforced structural uniqueness**
(defense in depth, on top of the computed `posting_key`): a generated,
stored column `source_posting_identity` on `stock_movements`, equal to
a concatenation of `(company_id, source_document_type,
source_document_id, source_line_type, source_line_id, movement_type)`
**when `movement_type != 'reversal'`, else `NULL`**, with
`UNIQUE(source_posting_identity)`. This guarantees, at the schema level
and independent of the posting-key mechanism entirely, that one source
line cannot post twice under the same movement type — reversals are
excluded from this constraint (a reversal legitimately shares its
original's source-line reference) and rely on §4/Revision 1's existing
`reversal_target_key` mechanism instead.

**Reversal requirements, restated precisely**:

- `reverse()` **copies** `company_id`/`product_id`/`warehouse_id`/
  `bin_id`/`batch_id`/`serial_id` from the original movement — none of
  these are accepted as separate caller input to `reverse()`, which
  makes "reversal belongs to the same company/product/location context"
  a structural guarantee, not a checked-and-hopefully-not-violated rule.
- `quantity` is the exact negation of the original.
- `UNIQUE(company_id, reversal_target_key)` (Revision 1's mechanism,
  retained) guarantees exactly one reversal per movement.
- **A reversal cannot itself be reversed** — `reverse()` rejects being
  called with a movement whose own `movement_type = 'reversal'`.
  Correcting a bad reversal requires an explicitly designed correction
  chain, which is **not designed in Phase 1** — noted as a deliberate,
  reported gap (review-gate response), not a silent omission, since no
  current workflow needs it yet (nothing posts to the ledger at all
  until a future phase wires a real document).
- Original and reversal both remain permanently visible — trivially
  true given §4's immutability guarantees; no hide/archive mechanism
  exists for either.

## 13. Reservations — foundation only, revised identity and history model

**Still not activated** in any implementation slice through Phase 1D —
restated per instruction. Schema/design only.

**Revised identity**: `stock_reservations` now optionally targets
`warehouse_id` (required), `bin_id`, `batch_id`, `serial_id` (all
nullable — a reservation can be as coarse as "any unit of this product
in this warehouse" or as specific as "this exact serial"), in addition
to the existing `product_id`/`source_document_type`/`source_document_id`/
`source_line_id` identity.

**Partial fulfillment — audit history, corrected**: Revision 1 proposed
mutating `stock_reservations.quantity` in place, explicitly rejected by
this review. **Replaced** with the same ledger/position split pattern
used everywhere else in this design: `stock_reservations` becomes the
**current-state** row (`quantity_outstanding`, `status`) — a projection,
exactly like `stock_positions` — and a new, append-only
`stock_reservation_events` table (`id`, `company_id`, `reservation_id`,
`event_type` (`ENUM('created','partially_fulfilled','fully_fulfilled',
'released','expired')`), `quantity_delta`, `created_at`) provides the
actual audit trail. Every change to `stock_reservations.quantity_outstanding`
happens **only** as the derived effect of inserting a new
`stock_reservation_events` row in the same transaction — never a bare
`UPDATE`. This is a direct architectural echo of the
movement-ledger-plus-position-projection pattern, applied consistently
to reservations rather than inventing a second, weaker pattern for them.

## 14. Inventory posting service — updated summary

Full design in `posting-service-design.md` (revised). Every principle
from Revision 1 is retained (one posting path, transactional
atomicity, `RECOMMENDED_RETRY_ATTEMPTS` retry contract, after-commit
side effects only); this revision adds: `inventory_settings.lifecycle_state`
gating, deterministic `posting_key` computation (§12), bin-requirement
validation (§7), unit-mismatch rejection (§10), transfer/posting-group
handling (§11), and decimal-safe arithmetic throughout (§3).

## 14a. Schema migrations versus tenant preparation — corrected

**Revision 2's `migration-and-cutover-plan.md` §1/§3 had schema
migrations themselves create a default warehouse and `product_inventory_settings`
rows for every existing company.** Rejected: a schema migration that
performs unbounded per-company data creation is not "schema-only," has
no dry-run, no restart granularity finer than the whole migration, and
— critically — is exactly the kind of automatic, migration-time
transformation this phase's own guiding rule ("no migration step may
guess," `migration-and-cutover-plan.md`'s opening principle) already
argues against for the *legacy-adjustment-conversion* case; the same
argument applies equally to warehouse/settings backfill, just with
lower stakes.

**Corrected**: Phase 1A's schema migrations create tables, indexes, and
constraints **only** — no row is inserted for any existing company by
any migration. A separate, guarded, restartable **company-preparation
command** (§14b) performs the actual per-company work, invoked
explicitly, one company at a time, with a dry-run mode — the same
halt-safe posture already established for Phase 1C's legacy-conversion
tool, applied here to what is structurally the same kind of operation
(bulk per-tenant data creation) even though the data itself is simpler.

## 14b. Guarded company-preparation command — new

`php artisan inventory:prepare-company {company} [--dry-run]`
(exact command name/signature decided at implementation time; behavior
fixed here):

- **One company at a time**, `{company}` a required, explicit ID — no
  "prepare all companies" mode on this command (mirroring
  `inventory:rebuild-position`'s existing "no blanket shortcut"
  precedent from `operations-plan.md` §2), so a single run's blast
  radius is always exactly one tenant.
- **Idempotent**: re-running against an already-prepared company is a
  clean no-op (checked via `inventory_settings`'s existing
  `company_id` primary key and `product_inventory_settings`'s own
  `UNIQUE(company_id, product_id)` — both already prevent duplicate
  creation structurally, not just via an application-level "already
  done" flag).
- **Dry-run mode**: reports exactly what it would create (one
  `warehouses` row, one `inventory_settings` row, N
  `product_inventory_settings` rows) and every halt condition it finds,
  without writing anything.
- **What it creates**, per company, when not halted: the `MAIN`
  warehouse (§1 of `migration-and-cutover-plan.md`, unchanged content,
  now command-driven instead of migration-driven); one `inventory_settings`
  row in `disabled` state (`default_warehouse_id` left `NULL` — per
  §5a, existence and "chosen as default" are separate; this command
  does not call `WarehouseService::setDefault()` automatically); one
  `product_inventory_settings` row per `track_inventory='1'` product
  (§3 of `migration-and-cutover-plan.md`, unchanged content).
- **What it explicitly does not do**: no `stock_movements`/ledger
  posting of any kind (none exist in Phase 1A); no legacy
  `purchase_stock_adjustments` conversion or opening-balance creation
  (Phase 1C's job, not this command's); no `inventory_settings.lifecycle_state`
  transition of any kind, including `disabled → preparing` (a company
  stays `disabled` after this command runs, full stop — the lifecycle
  transition is a separate, later, explicit admin action via
  `InventorySettingsLifecycleService`, not a side effect of running
  preparation).
- **Halt conditions** (per-product, does not abort the whole company's
  run — mirrors Phase 1C's own "skip and report, don't abort" posture):
  a `track_inventory='1'` product whose `unit_id` is `NULL` (cannot
  populate `inventory_unit_id`, itself now required by §10a's `CHECK`);
  a product whose `unit_id` references a `unit_types` row belonging to
  a **different** company (a cross-company reference that should be
  structurally impossible today but is checked defensively, consistent
  with this whole audit's standard of not trusting a clean-integrity
  finding from one snapshot as a permanent guarantee); a product whose
  ownership is otherwise ambiguous (e.g., `company_id` mismatched
  against the session/request company context the command was invoked
  for — shouldn't happen given `products.company_id` is a plain,
  reliable column, but checked rather than assumed).
- **Safe aggregate report**: N products prepared, M halted with
  reasons, warehouse/settings creation confirmed — no product name or
  other business content in the report, counts and IDs only, matching
  this whole audit's own documentation standard.

## 14c. Company creation — audited, not assumed

**Audited directly** (not designed against an assumption): every
production path that creates a `Company` row.

- `Company::create(...)` (Eloquent's static mass-assignment helper) is
  used **only** in test files and one seeder
  (`OrganisationSettingsTableSeeder`) — confirmed by a repo-wide search;
  **zero production controller uses it**.
- The two real production paths both use `new Company(); ...; $company->save();`:
  `App\Http\Controllers\SuperAdmin\CompanyController::store()` (via its
  own `storeAndUpdate()` helper, `app/Http/Controllers/SuperAdmin/CompanyController.php:94-195`,
  wrapped in a manual `DB::beginTransaction()`/`commit()` at the
  controller level) and `App\Http\Controllers\SuperAdmin\CompanyRegisterController::register()`
  (`app/Http/Controllers/SuperAdmin/CompanyRegisterController.php:78-100`,
  same manual transaction pattern, public self-signup flow).
- No raw `DB::table('companies')->insert(...)` bypass exists anywhere in
  application code (confirmed by search) — every real company-creation
  path goes through `Eloquent::save()`, which means **`CompanyObserver`'s
  hooks fire reliably for every real company**, with no gap to design
  around.
- `CompanyObserver::created()` (`app/Observers/CompanyObserver.php:169`)
  is already the established, single, app-wide integration point for
  "everything a new company needs" — it already provisions currencies,
  roles, module settings, invoice settings, and a dozen other
  per-company defaults in this exact hook, for both production creation
  paths simultaneously, without either controller needing its own
  copy of that logic.

**Integration decision**: `CompanyObserver::created()` gains one new
call, alongside its existing provisioning calls: create the company's
`inventory_settings` row (`disabled` state, `default_warehouse_id`
`NULL`) — **transactionally consistent with every other per-company
default already created in this same hook** (if `created()`'s own
surrounding transaction, where one exists, rolls back, this row rolls
back with it identically to how a currency or role row would). This
does **not** create a `MAIN` warehouse or `product_inventory_settings`
rows automatically at company-creation time — those remain the
preparation command's job (§14b), invoked explicitly, since a
brand-new company has no products yet for `product_inventory_settings`
to meaningfully cover, and creating an unused `MAIN` warehouse for
every signup regardless of whether the company ever uses inventory
would be exactly the "speculative complexity not justified by current
workflows" this phase's own constraints prohibit. A new company is
`inventory_settings`-ready immediately (so its dashboard/settings UI can
show "inventory: not yet configured" from day one) without any
heavier automatic provisioning.

## 14d. Company deletion — audited, and a compatibility policy defined

**Audited directly**: `companies` has no `deleted_at` column
(`inventory-data-profile.md` §5, re-confirmed) — every company deletion
in this application is a **hard delete**. The one production path found:
`App\Http\Controllers\SuperAdmin\CompanyController::destroy()`
(`app/Http/Controllers/SuperAdmin/CompanyController.php:259-268`) —
`Company::destroy($id)`, which fires `CompanyObserver::deleting()`
(`:213`, currently: file-storage cleanup + notification cleanup only,
confirmed in this audit's own earlier Task 0 pass) then the actual row
delete, relying entirely on each related table's own `ON DELETE`
behavior (mostly `CASCADE` app-wide, per this codebase's established
convention) to clean up everything else.

**The risk, stated plainly**: with `inventory_settings.company_id →
companies.id` as `RESTRICT` (per §4, deliberately, so a company with
ledger history can't be silently destroyed) and *every* company backfilled
with an `inventory_settings` row (per §14c, now happening at creation
for new companies, and via §14b for existing ones once prepared) —
**`Company::destroy($id)` would fail with a raw foreign-key violation
for every company that has ever been prepared, even one that never
activated inventory at all**, breaking existing SuperAdmin
functionality that has nothing to do with this phase. This is
corrected before it ships, not discovered after.

**Policy, enforced in `CompanyObserver::deleting()`** (the same,
already-established hook, extended rather than duplicated elsewhere):

| `inventory_settings.lifecycle_state` | Deletion behavior |
|---|---|
| No `inventory_settings` row at all (company never prepared) | Unaffected — deletion proceeds exactly as today. |
| `disabled`, and no `stock_movements` reference this company (trivially true in Phase 1A — the table doesn't exist yet; checked explicitly once Phase 1B ships, not assumed) | **Automatically cleaned up as part of deletion**: a new `CompanyInventoryCleanupService::cleanupDisabled(Company $company)` deletes, in dependency order (children before parents, mirroring `PurchaseProductController::destroy()`'s own established manual-cleanup-before-delete pattern from Task 0's audit), any `product_inventory_settings` rows, `warehouse_bins` rows, `warehouses` rows, and finally the `inventory_settings` row itself for this company — then the company delete proceeds normally. |
| `preparing` | **Deletion is rejected** with a specific, actionable error ("cannot delete: inventory setup is in progress — cancel preparation first"). Cancelling is a **separate, explicit** admin action (`InventorySettingsLifecycleService`'s existing `preparing → disabled` transition, §5, which itself has no gate) that must be performed **before** retrying deletion — not an automatic side effect of the delete attempt itself, so an admin can't accidentally discard in-progress setup by clicking "delete company" once. |
| `active` or `suspended`, **or** any company with at least one `stock_movements` row regardless of current `lifecycle_state` (defensive: state and history existence are checked independently, not assumed to always agree) | **Deletion is rejected outright** — "use archival/deactivation instead." No cleanup path, no override. Matches §4's archival-policy principle applied at the company level, not just the warehouse/product level. |

**No cascade ever deletes ledger history** — restated: even the
`disabled`-state automatic cleanup path only ever touches
`inventory_settings`/`warehouses`/`warehouse_bins`/`product_inventory_settings`,
never `stock_movements` (which, for a `disabled` company, cannot exist
in the first place — enforced transitively, since reaching `active`,
the only state that ever posts, requires passing gate 5's reconciliation
check, itself impossible without first leaving `disabled`).

**Forward-compatibility note for Phase 1A specifically**: since Phase 1A
alone never lets any company reach `active` in practice (gates 3-5
depend on Phase 1B/1C tooling that doesn't exist yet), the realistic
Phase 1A state space is just `disabled` and `preparing` — both handled
above — but the `active`/`suspended`/has-history branch is designed and
tested now (via direct `InventorySettingsLifecycleService` manipulation
in tests, bypassing the practically-unreachable-in-1A gates) so nothing
about company deletion needs to change when Phase 1B/1C ship real
history.

## 14e. Composite-index migration guards — new

Before `ALTER TABLE {products|unit_types|purchase_stock_adjustment_reasons}
ADD UNIQUE KEY ..._company_id_id_unique (company_id, id)` runs, each
migration's `up()` performs pre-flight checks and **aborts before any
schema mutation** if any fails — the same `guardNoDuplicates()`-style
defensive-migration precedent already established in this codebase's
own Phase A work (numbering constraints), applied here:

1. **No `NULL` `company_id`** — `SELECT COUNT(*) FROM {table} WHERE
   company_id IS NULL`; abort if non-zero. A `NULL`-`company_id` row
   wouldn't itself violate the new unique index (MariaDB permits
   multiple `NULL`s), but such a row could never be safely referenced
   by a composite tenant-scoped FK, and its existence signals an
   orphaned or legacy-global record needing separate handling first.
2. **No orphaned `company_id`** — `LEFT JOIN companies` and confirm
   zero unmatched rows; abort if any found. Re-verified at migration-run
   time, not trusted from this audit's own earlier snapshot
   (`inventory-data-profile.md` confirmed zero at audit time, but a
   migration must not assume that's still true whenever it actually
   runs).
3. **No duplicate `(company_id, id)`** — `GROUP BY company_id, id HAVING
   COUNT(*) > 1`; abort if any found. Logically impossible since `id` is
   already the table's primary key, checked anyway as a defensive,
   near-zero-cost guard against an unforeseen corruption scenario, per
   this phase's "do not assume" standard.
4. **Exact existing index names** — query `information_schema.STATISTICS`
   for the target table and abort cleanly (with a clear message, not a
   raw "duplicate key name" SQL error) if an index with the intended new
   name already exists, rather than letting the `ALTER TABLE` fail
   loudly.
5. **Column order and types** — confirm `company_id`/`id` are exactly
   the expected types (`int(10) unsigned` for both, per
   `inventory-data-profile.md`'s live schema check) via
   `information_schema.COLUMNS` before proceeding; abort if a prior,
   unrelated schema change has drifted from what this design assumed.

Each of these three migrations is independently guarded (a failure on
`products` does not prevent `unit_types`'s own migration from running
its own checks) — and each is proposed to have both a forward and a
rollback test (§`test-strategy.md`), run twice, per this whole
engagement's established standard for migration verification.

## 15. Revised implementation sequence

Full detail in the review-gate response and each document's own
"Phase 1A/1B/1C/1D scope" notes.

**Phase 1A implementation boundary (final, corrected)** — the only
scope approved to proceed after this revision:

*In scope*: schema migrations for the three composite tenant indexes
(§14e-guarded) and the four Phase 1A tables (`inventory_settings`,
`warehouses` — no `is_default` — `warehouse_bins` — with generated
default-bin-uniqueness columns — `product_inventory_settings` — with
the two `CHECK` constraints); Eloquent models and relationships;
`InventorySettingsLifecycleService`; `WarehouseService`/
`WarehouseBinService`; the guarded `inventory:prepare-company` command
(§14b); the `CompanyObserver::created()` integration (§14c); the
`CompanyObserver::deleting()`/`CompanyInventoryCleanupService`
compatibility handling (§14d); requests/controllers/routes/permissions
and minimal warehouse/bin configuration UI, only as needed to make the
masters usable; the full tenant-isolation/constraint/lifecycle/migration/
concurrency test matrix (`test-strategy.md`); Phase 1A documentation and
final report.

*Explicitly not in scope*: `stock_movements`; any position table;
opening-balance posting; legacy `purchase_stock_adjustments` conversion;
`product_batches`/`product_serials` and their positions; reservations;
any Purchase Order/Goods Receipt/Delivery Challan/Return DC/invoice
integration; GST; accounting.

**Phase 1B** (after separate approval) — the ledger itself, both
position projections, posting groups, the posting service (now with
`brick/math` as an explicit dependency), reversal, immutability
enforcement, reconciliation tooling, concurrency tests, **stop for
review**. **Phase 1C** — legacy-data conversion tooling, opening-balance
workflow, activation gating, **stop for review**, no document wired
yet. **Phase 1D** — batches, serials, their positions and posting
validation. **Deferred beyond Phase 1 entirely**: reservations actually
wired to a real workflow, any Purchase Order/Goods Receipt/Delivery
Challan/Return DC/invoice integration, valuation/FIFO layers beyond this
foundation, GST, accounting.
