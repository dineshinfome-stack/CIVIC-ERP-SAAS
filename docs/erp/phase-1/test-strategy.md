# Phase 1 — Test Strategy (Task 5, Revision 3)

Proposed test matrix for when implementation begins (post-approval).
Every test named here is a **proposal**, not yet written — Stage 1 is
audit/design only, per the phase's own precondition #10. Follows this
codebase's established testing conventions from Phase A/A.1: real
`civicdemo_test` database (`DatabaseSafetyGuard`-gated), real
multi-process concurrency tests via `Symfony\Component\Process\Process`
child scripts under `tests/Support/`, `DB::transaction($closure,
RECOMMENDED_RETRY_ATTEMPTS)` retry-contract tests modeled on
`DocumentNumberServiceConcurrencyTest`/`DocumentNumberServiceNestedTransactionTest`.

## Phase 1A test plan (the only slice in scope for the next implementation step)

Everything below §1-§25 remains the full Phase 1 matrix, spanning
Phase 1A-1D; **only the following subset is proposed to be written for
Phase 1A specifically**, since Phase 1A's own scope is limited to
`inventory_settings`, `warehouses`, `warehouse_bins`,
`product_inventory_settings`, and the composite tenant-FK
infrastructure — no ledger, no posting service, no movements exist yet
to test:

- §1 (warehouse/bin tenant isolation) — full.
- §2 (cross-company relationship rejection) — the subset applicable
  without a posting service: composite-FK rejection tests at the
  database layer directly (attempt an `INSERT` with a mismatched
  `company_id`/`warehouse_id` pair via raw query builder, assert the FK
  violation) for every Phase 1A table, plus `product_inventory_settings`'
  own composite FKs (§27, below).
- §3 (default warehouse behavior, corrected) — full.
- §26: `inventory_settings` lifecycle transition tests.
- §27: composite tenant-FK enforcement tests, one per Phase 1A
  relationship.
- §34 (new): `CHECK` constraint live-schema enforcement tests.
- §35 (new): default-bin generated-column uniqueness tests.
- §36 (new): `inventory:prepare-company` command tests.
- §37 (new): company-creation `inventory_settings` integration test.
- §38 (new): company-deletion compatibility tests.
- §39 (new): composite-index migration guard tests (forward + rollback).
- The migrations themselves: `migrate:fresh` against `civicdemo_test`
  succeeds with the three new composite unique indexes
  (`products`/`unit_types`/`purchase_stock_adjustment_reasons`) and the
  four new (empty) tables in place, and the full existing regression
  suite still passes unchanged (§25).

§4-§25 and §28-§33 (immutable movements, posting, concurrency, batches,
serials, reservations, migration/backfill) are Phase 1B/1C/1D tests,
proposed now for completeness but not written until their owning phase
is reached.

## 1. Warehouse/bin tenant isolation

- Two companies can each create a warehouse with the same `code`.
- The same company cannot create two warehouses with the same `code`.
- A bin cannot be created referencing a warehouse belonging to a
  different company — asserted at **both** layers per
  `proposed-architecture.md` §6: the application-level check raises a
  specific, clean exception before any query runs, and (§27, new,
  below) a raw query bypassing the application layer entirely is still
  stopped by the composite FK to `warehouses(company_id, id)`.
- A bin's `company_id` always matches its warehouse's `company_id`,
  even when set via direct attribute assignment bypassing normal
  controller flow (mirrors Phase 0's `PurchaseVendorItemObserver`
  overwrite-protection test pattern).

## 2. Cross-company relationship rejection

- `InventoryPostingService::postReceipt()` rejects a request whose
  `productId` belongs to a different company than `companyId` — even
  when `product_id`'s own FK is structurally valid (it just points at
  the wrong tenant's row).
- Same for `warehouseId`, `binId`, `batchId`, `serialId` — one test per
  relationship, each proving the explicit application-layer check (not
  the global scope) is what catches it, by constructing the request
  with `CompanyScope` deliberately bypassed (`withoutGlobalScopes()`) to
  prove the check doesn't rely on the scope being active.

## 3. Default warehouse behavior (corrected — single-authority design)

- `inventory:prepare-company` creates exactly one `MAIN` warehouse per
  company, idempotently (running it twice does not create a second
  one) — **not** a migration/seed step, per the corrected design.
- `WarehouseService::setDefault()` updates
  `inventory_settings.default_warehouse_id` in one transaction; since
  `warehouses.is_default` no longer exists, there is no second field
  that could disagree — a concurrent "set default" test proves the
  single `UPDATE` is race-safe (last-writer-wins under a lock, never a
  torn/partial state), not that two independent flags stay in sync.
- `WarehouseService::deactivate()` rejects deactivating the warehouse
  currently referenced by `inventory_settings.default_warehouse_id`,
  with a specific, actionable error — both when called directly and
  under concurrent "deactivate" + "set as default" requests (proving
  the check is race-safe, not just correct in isolation).
- `WarehouseService::delete()` rejects deleting a warehouse that is
  either the current default or referenced by any
  `product_inventory_settings.default_warehouse_id` row, before
  attempting the query (surfacing the specific reason, not a raw FK
  error) — and, independently, a raw query bypassing the service
  entirely is still stopped by the `RESTRICT` FK itself (defense in
  depth, same pattern as §27).
- `preparing → active` is rejected when
  `inventory_settings.default_warehouse_id` is `NULL`, and separately
  rejected when it references a warehouse whose `status='inactive'` —
  two distinct gate-1 failure tests, not one combined test.

## 4. Immutable movement enforcement

- No application code path exists that updates or deletes a
  `stock_movements` row — a static/structural test (grep-based, similar
  in spirit to this codebase's own precedent of asserting a class
  doesn't rely on a specific broken pattern) asserting no
  `StockMovement::update(`/`::where(...)->update(`/`::delete(`/`::destroy(`
  call exists outside the reversal path itself creating a new row.
- Direct attempt to call `->update()`/`->delete()` on a
  `StockMovement` model instance in a test is either structurally
  prevented (e.g., the model overrides these to throw) or, at minimum,
  never exercised by any real code path — decide the enforcement
  mechanism at implementation time (see review-gate response §20) and
  test whichever is chosen.

## 5. Duplicate posting-key rejection

- Calling `postReceipt()` twice with the identical `postingKey`
  returns/throws `DuplicatePostingException` on the second call, and
  `stock_positions.quantity_on_hand` reflects exactly one application of
  the quantity, not two.
- Same test shape repeated for `postIssue`, `postAdjustment`,
  `postTransfer`, `postOpeningBalance`, `reverse`.

## 6. Atomic movement plus balance update

- A forced failure injected between the movement insert and the
  position update (e.g., a test double that throws after the movement
  commits) results in the movement being rolled back too — proving they
  share one transaction, not two sequential ones (this is the direct
  regression test for the current `PurchaseInventoryController::store()`
  no-rollback-path gap).

## 7. Rollback safety

- An invalid request that fails validation (§2 of
  `posting-service-design.md`) never opens a transaction at all —
  assert zero rows written to either table.
- A request that fails the negative-stock policy check rolls back
  cleanly with zero movement/position rows created.

## 8. Deadlock retry

- Mirrors `DocumentNumberServiceNestedTransactionTest`: force a genuine
  MySQL/MariaDB deadlock (two processes intentionally locking rows in
  conflicting order) and prove the posting service's retry wrapper
  recovers cleanly, exactly once per logical posting, with no lost or
  duplicated movement.
- A **non**-retryable exception (e.g., `DuplicatePostingException`
  itself, or a validation failure) is attempted exactly once, never
  retried — same contract `DocumentNumberService` already documents and
  tests for numbering.

## 9. Concurrent receipts

- N parallel OS processes (`tests/Support/post_receipt_process.php`,
  modeled on `create_estimate_process.php`'s established shape) each
  post a receipt for the same product+warehouse with distinct posting
  keys; assert the final `stock_positions.quantity_on_hand` equals the
  exact sum of all N quantities, and N distinct `stock_movements` rows
  exist — no lost update.

## 10. Concurrent issues

- Same shape as §9, for `postIssue` (negative direction), starting from
  a known on-hand balance comfortably above the total requested —
  proving no lost update in the decrement direction either.

## 11. Concurrent issue against limited stock

- Starting balance set deliberately lower than the sum of what N
  concurrent processes will request. With `negative_stock_policy=block`:
  assert exactly the processes that fit succeed, the remainder receive
  a clean rejection (not a race-dependent silent overdraw), and the
  final balance never goes negative. With `negative_stock_policy=allow`:
  assert all N succeed and the final balance is exactly the (possibly
  negative) arithmetic sum — proving the policy is honored deterministically
  under real contention, not just in the single-threaded case.

## 12. Negative-stock prevention / configured policy

- Single-threaded version of §11's two policy branches, plus a test
  that `product_inventory_settings.negative_stock_policy='inherit_company'`
  correctly falls through to a company-level default setting.

## 13. Transfer atomicity

- `postTransfer()` between two warehouses either applies both the
  `transfer_out` and `transfer_in` movements (and both position updates)
  or neither — forced mid-transfer failure test, same pattern as §6.
- Deterministic lock ordering test: two concurrent transfers between
  the same warehouse pair in opposite directions do not deadlock
  (proving the `(warehouse_id, product_id)`-ascending lock order in
  `posting-service-design.md` actually prevents the classic
  opposite-order deadlock, not just asserting "no exception thrown" but
  running it enough iterations under real concurrency to be a
  meaningful proof).

## 14. Reversal behavior

- Reversing a movement creates a new movement with the exact negated
  quantity; the net effect on `stock_positions.quantity_on_hand` after
  both movements is exactly zero.
- Attempting to reverse the same movement twice (including
  concurrently, from two processes) succeeds exactly once — the second
  attempt hits the `reversal_target_key` uniqueness and is rejected
  cleanly, not silently duplicated.
- A reversal's own `posting_key` (`"reversal:{id}"`) participates in the
  same duplicate-posting-key protection as any other movement.

## 15. Batch expiry and status

- A movement referencing a batch with `status != 'active'` is rejected
  by the posting service (except the specific status-transition write
  path itself, which isn't a movement — see `posting-service-design.md`
  §6).
- FEFO ordering: given batches with different `expiry_date`s, a
  (future, not-Phase-1) consuming query orders them earliest-expiry-first
  — test the `ORDER BY` directly against `product_batches`, not a full
  issue workflow that doesn't exist yet.

## 16. Duplicate batch rules

- Confirms `product_batches` has no uniqueness constraint on
  `(company_id, product_id, batch_number)` by inserting two rows with
  identical values and asserting both succeed — a deliberate
  "prove the absence of a constraint" test, since the design decision
  (§ `proposed-architecture.md`) explicitly rejected that uniqueness.

## 17. Serial uniqueness

- `UNIQUE(company_id, product_id, serial_number)` rejects a duplicate
  insert.
- The same serial number IS accepted for a *different* product in the
  same company, and for the *same* serial string in a *different*
  company — both proving the constraint's exact, deliberately
  product-scoped boundary, not accidentally broader or narrower.

## 18. Serial double-issue prevention

- Receiving the same `(company_id, product_id, serial_number)` while it
  is still `in_stock`/`reserved`/`issued` (not `disposed`) is rejected.
- Issuing a serial that is not currently `in_stock`/`reserved` is
  rejected by the posting service, under concurrency (two processes
  attempting to issue the same serial simultaneously — exactly one
  succeeds).

## 19. Reservation concurrency

- Two concurrent reservation requests against the same
  product+warehouse, where only one can fit within `available`, resolve
  deterministically (one succeeds, one is rejected) — same shape as §11
  applied to `stock_reservations`.
- A reservation's `posting_key` uniqueness prevents double-reservation
  of the same source line.

## 20. Stock reconciliation

- Given a `stock_positions` row deliberately desynced from its own
  movements (test-only direct manipulation, simulating drift), the
  reconciliation tool (`operations-plan.md`) detects the discrepancy and
  the rebuild procedure restores the position to exactly `SUM(stock_movements.quantity)`.

## 21. Migration halt behavior

- The conversion tool halts (does not write) for each of
  `migration-and-cutover-plan.md` §8's enumerated ambiguous cases —
  one test per case, asserting zero `stock_opening_balances` rows are
  created for the halted product and the halt reason is reported
  correctly, while an unrelated, unambiguous product in the same run
  still converts successfully (proving one halted product does not
  abort the whole batch).

## 22. Backfill restartability

- Running the conversion tool twice against the same data is a clean
  no-op the second time (no duplicate `stock_opening_balances` rows,
  no error) — proven via the table's own `UNIQUE(company_id, product_id,
  warehouse_id)` constraint plus an explicit idempotent-check test.
- Interrupting the tool mid-run (kill the process after N of M products)
  and restarting it completes the remaining M-N without reprocessing
  the first N.

## 23. Real multi-process concurrency

Every "concurrent" test above (§9-13, §19) is implemented as genuine OS
process concurrency, not simulated single-process interleaving —
matching this codebase's own established standard
(`DocumentNumberServiceConcurrencyTest`, `EstimateNumberingConcurrencyTest`,
etc.), not an exception invented for this phase.

## 24. Guarded fresh migration

Once schema migrations exist, `migrate:fresh` against the disposable
`civicdemo_test` database (never `civicdemo`) must succeed cleanly with
the new tables in place, gated by `DatabaseSafetyGuard` exactly as every
other destructive test operation in this codebase already is.

## 25. Full regression suite

The complete existing PHPUnit suite (Phase 0 through Phase A.1's tests)
must continue to pass unchanged, run twice with identical results,
alongside every new Phase 1 test — the same standard every prior phase
in this codebase has held itself to, not a lighter bar for this phase.

## 26. `inventory_settings` lifecycle (new — Phase 1A)

- Every valid transition (`disabled→preparing`, `preparing→active` with
  all five gates satisfied, `preparing→disabled`, `active→suspended`,
  `suspended→active` re-checking all five gates) succeeds.
- Every invalid transition (`active→disabled`, `suspended→disabled`, any
  transition attempted with one or more gates unsatisfied) is rejected
  by `InventorySettingsLifecycleService`, not silently ignored.
- `preparing→active` fails specifically and identifiably when exactly
  one gate is unsatisfied (five separate tests, one per gate), proving
  the service reports *which* gate blocked activation, not just "no."
- `suspended→active` re-validates gate 1 (default warehouse) and fails
  if the previously-valid default warehouse was deactivated while
  suspended — proving gates are re-checked, not cached from the
  original activation.

## 27. Composite tenant-FK enforcement (new — Phase 1A)

One test per relationship in `proposed-architecture.md` §6's table,
each constructing a row with a `company_id` that does **not** match its
referenced parent's actual `company_id` and asserting the database
itself rejects it (a raw FK violation, not merely an application-level
check) — proving the composite FK, not just
`InventoryPostingService::validate()`'s redundant check, is what
ultimately stops it. Covers: `warehouse_bins→warehouses`,
`product_inventory_settings→products/warehouses/unit_types`, and (once
Phase 1B exists) every `stock_movements`/position-table relationship.
A companion test confirms the **new composite unique indexes** on
`products`/`unit_types`/`purchase_stock_adjustment_reasons` don't change
those tables' existing query behavior (a plain regression check: every
existing test touching these tables still passes unmodified).

## 28. Bin-split position projections (new — Phase 1B)

- Posting against a non-bin-tracked warehouse updates `stock_positions`
  only; no `stock_bin_positions` row is created.
- Posting against a bin-tracked warehouse updates **both**
  `stock_positions` and `stock_bin_positions` atomically (forced
  mid-update failure test proves both roll back together, matching §6's
  pattern).
- Attempting to post to a bin-tracked warehouse **without** a `binId`
  is rejected (`validateBinRequirement()`); attempting to post **with**
  a `binId` to a non-bin-tracked warehouse is also rejected — both
  directions of the rule.
- `SUM(stock_bin_positions.quantity_on_hand)` for a fully bin-tracked
  warehouse+product equals `stock_positions.quantity_on_hand` for the
  same pair, proven after a real multi-process concurrent-posting run
  (§9/§10 applied here), not just a single-threaded check.

## 29. Batch-split position projections (new — Phase 1D)

Mirrors §28 exactly, for `stock_batch_positions`/`stock_bin_batch_positions`
instead of `stock_positions`/`stock_bin_positions` — same atomicity,
same both-directions bin-requirement rule (inherited from the batch's
target warehouse), same cross-table sum-agreement check.

## 30. Transfer posting groups (new — Phase 1B)

- `postTransfer()` creates exactly one `stock_posting_groups` row and
  exactly two `stock_movements` rows (`transfer_out`/`transfer_in`),
  both referencing it.
- Forced failure on the second leg rolls back the first leg's movement
  and position update too — full atomicity, not "first leg committed,
  second failed."
- Two concurrent transfers between the same warehouse pair in opposite
  directions do not deadlock, run repeatedly (e.g., 50 iterations) to
  make the deterministic-lock-ordering proof meaningful rather than
  coincidental.
- Retrying an identical transfer (same `transferId`/`lineId`) returns
  the existing posting group and its two movements rather than erroring
  or duplicating.

## 31. Reservation event history (new — schema-only until reservations are activated, beyond Phase 1D)

- Creating a reservation writes exactly one `stock_reservation_events`
  row (`event_type='created'`) and sets
  `stock_reservations.quantity_outstanding` to match — proving the
  position-style field is only ever set as a derived effect of an event
  insert, never independently.
- A partial fulfillment writes a `partially_fulfilled` event and
  decrements `quantity_outstanding` by exactly the event's
  `quantity_delta`; a full fulfillment's event zeroes it and flips
  `status='fulfilled'`.
- `stock_reservation_events` has no code path that updates or deletes
  an existing row (structural/grep-based test, same style as §4).

## 32. Serial normalization, unit policy, negative-balance-halt isolation, and decimal precision (new)

- `product_serials`: inserting `"ABC123"` then attempting `"abc123"`
  for the same `(company_id, product_id)` is rejected by the
  `serial_number_normalized` unique constraint; both display values, if
  only one was ever actually inserted, are preserved exactly as entered
  (no case-mangling of the stored `serial_number` column itself).
- Unit mismatch: `postReceipt()`/`postIssue()` reject a request whose
  `unitId` differs from the product's `inventory_unit_id`, with no
  silent conversion attempted.
- **Negative-balance-halt isolation** (directly testing the review's
  correction to §8 of `migration-and-cutover-plan.md`): running the
  legacy-data conversion tool against a product with a negative legacy
  balance halts that product **and** leaves
  `inventory_settings.negative_stock_policy` (company-level) and every
  product's `product_inventory_settings.negative_stock_policy`
  completely untouched — asserted by reading those columns before and
  after the tool run and diffing, not merely checking the halted
  product's own state.
- Decimal precision: a sequence of many small postings (e.g., 10,000 ×
  `0.0001`) against one position sums to an *exact* expected
  `DECIMAL(18,4)` value, asserted via exact string/decimal comparison —
  never an approximately-equal/epsilon-tolerant float assertion, since
  the whole point of this design is that such an assertion should never
  be necessary.

## 33. Immutability trigger and test-teardown compatibility (new — Phase 1B)

- Direct `DB::table('stock_movements')->where(...)->update(...)` and
  `->delete()` (bypassing the Eloquent model entirely) are both rejected
  by the database trigger — proving layer 3 of
  `proposed-architecture.md` §4's defense-in-depth independently of
  layers 1-2.
- The Eloquent-level rejection (`StockMovement::update()`/`delete()`
  throwing `LedgerMovementImmutableException`) is tested separately,
  proving layer 1 independently too.
- A real multi-process concurrency test's `tearDown()` — using the new
  test-support helper that sets `@stock_movements_maintenance_mode` only
  after `DatabaseSafetyGuard::ensureSafeToDestroy()` passes — succeeds
  in cleaning up test-created movement rows, proving the sanctioned
  bypass works for its one legitimate purpose.
- A test proves `DatabaseSafetyGuard::ensureSafeToDestroy()` failing
  (simulated against a `civicdemo`-named connection) prevents the
  maintenance-mode variable from ever being set — the bypass is provably
  inert outside a confirmed-disposable database.
- `migrate:fresh` against `civicdemo_test` succeeds with
  `stock_movements` and its triggers in place (DDL `DROP TABLE` does not
  invoke row-level triggers — a structural fact, verified empirically
  once implemented rather than only asserted here).

## 34. `CHECK` constraint live-schema enforcement (new — Phase 1A)

Directly tests the correction in `proposed-architecture.md` §10a (the
claim that this needs a trigger was wrong; `CHECK` handles it):

- A raw, application-bypassing `INSERT`/`UPDATE` on
  `product_inventory_settings` with `tracking_mode != 'none'` and
  `inventory_unit_id IS NULL` is rejected **by MariaDB itself** — the
  test issues the query directly (query builder or raw PDO), not
  through any model/service layer, proving the database, not just
  application validation, enforces it.
- The inverse is proven too: `tracking_mode='none'` with
  `inventory_unit_id IS NULL` succeeds (the constraint is genuinely
  conditional, not an accidental blanket `NOT NULL`).
- A raw `INSERT`/`UPDATE` with `reorder_level = -1` is rejected; `NULL`
  and `0` both succeed.
- Application-level validation is tested **separately** (a normal
  request through the eventual controller/service layer with the same
  bad input gets a clean, specific validation error, never a raw `CHECK`
  violation reaching a user) — proving defense in depth actually has two
  independently-working layers, not just one with a redundant-looking
  second check that never actually gets exercised.

## 35. Default-bin generated-column uniqueness (new — Phase 1A)

- Two bins in the same warehouse cannot both have
  `is_default_receiving=1` — the second attempt (whether via the
  service or a raw bypassing query) collides on
  `UNIQUE(company_id, default_receiving_key)`.
- The same bin can have `is_default_receiving=1` **and**
  `is_default_shipping=1` simultaneously (the two generated columns and
  their unique indexes are independent — proving they don't
  cross-interfere).
- Many bins in the same warehouse with **both** flags `0` coexist
  without any collision (proving MariaDB's multiple-`NULL` tolerance in
  the generated columns works as designed, not just for the single
  "default" bin).
- `WarehouseBinService::setDefaultReceiving()`/`setDefaultShipping()`
  atomically move the flag from the old default bin to the new one — a
  concurrent "set default" test proves no window exists with zero or
  two bins flagged, mirroring §3's warehouse-level test but at bin
  granularity.

## 36. `inventory:prepare-company` command (new — Phase 1A)

- Dry-run mode reports the exact warehouse/settings/product-settings it
  would create, without creating any of it — assert zero rows written.
- A real run is idempotent: running it twice against the same company
  produces the same end state, with the second run reporting "already
  prepared" / zero new rows, not an error and not duplicates (checked
  via `inventory_settings`'s primary key and
  `product_inventory_settings`'s own unique constraint doing the actual
  preventing, not merely an application-level flag).
- Requires an explicit company ID — no "prepare all companies" mode
  exists to test the absence of (a structural/API-shape assertion, not
  a behavioral one).
- Each halt condition from `proposed-architecture.md` §14b gets its own
  test: `NULL` `unit_id` on a tracked product; `unit_id` referencing a
  different company's `unit_types` row; a product `company_id` mismatch
  — each proven to skip **only** the affected product and report it,
  while an unrelated, unambiguous product in the same company still
  prepares successfully (the same "one halt doesn't abort the whole
  run" standard already required of Phase 1C's tool in §21).
- The command never transitions `inventory_settings.lifecycle_state`
  (stays `disabled` after a successful run) and never creates a
  `warehouse_bins` row — both asserted explicitly, not merely
  unasserted-and-assumed.

## 37. Company-creation `inventory_settings` integration (new — Phase 1A)

- Creating a company through `SuperAdmin\CompanyController::store()`
  results in exactly one `inventory_settings` row for it, `disabled`
  state, `default_warehouse_id` `NULL` — asserted immediately after the
  request, not via a separate provisioning step.
- Same test repeated against `SuperAdmin\CompanyRegisterController::register()`
  (the public self-signup path) — both production paths, not just one.
- A forced failure elsewhere in `CompanyObserver::created()`'s existing
  provisioning sequence (e.g., simulating the currency-provisioning step
  throwing) is proven to leave **no** `inventory_settings` row either,
  if and only if the surrounding transaction genuinely covers both —
  this test's actual purpose is to document and verify whatever
  transactional guarantee `CompanyObserver::created()` already has
  today (found, not assumed, during implementation), since this audit's
  new call is added to an existing hook rather than given its own new
  transaction boundary.

## 38. Company-deletion compatibility (new — Phase 1A)

Directly tests `proposed-architecture.md` §14d's policy table:

- A company with no `inventory_settings` row at all deletes exactly as
  it did before this phase (a plain regression test against existing
  SuperAdmin deletion behavior).
- A `disabled` company that has been through `inventory:prepare-company`
  (has a `MAIN` warehouse, `inventory_settings`, and
  `product_inventory_settings` rows) deletes successfully — proving
  `CompanyInventoryCleanupService::cleanupDisabled()` actually runs and
  cleans up all four row types in the correct dependency order, then the
  company itself is removed.
- A `preparing` company's deletion attempt is rejected with a specific,
  actionable error, and **nothing is deleted** (not the company, not
  its inventory rows) — proving the rejection happens before any
  destructive query, not partway through.
- Explicitly cancelling preparation first (`preparing → disabled`) and
  *then* deleting succeeds — proving the two-step path works end to end.
- An `active`/`suspended` company (constructed directly via
  `InventorySettingsLifecycleService` in the test, since Phase 1A alone
  can't reach these states through real gates) has its deletion
  rejected outright, with no cleanup path offered.
- A company with at least one `stock_movements` row (once Phase 1B
  exists; a placeholder/deferred test proposal for Phase 1A itself,
  written for real once that table exists) is rejected regardless of
  its current `lifecycle_state` — proving the check is history-based,
  not merely state-based.

## 39. Composite-index migration guard tests (new — Phase 1A)

One test per guard in `proposed-architecture.md` §14e, for each of the
three migrations (`products`/`unit_types`/`purchase_stock_adjustment_reasons`),
run twice (forward and rollback, per this engagement's standing
verification requirement):

- A seeded `NULL` `company_id` row causes the migration to abort before
  any `ALTER TABLE` runs — assert the index was never created and the
  table is otherwise untouched.
- A seeded orphaned `company_id` (referencing a non-existent company)
  causes the same clean abort.
- A pre-existing index with the exact target name causes a clean,
  specific abort message (not a raw "duplicate key name" SQL error
  surfacing to whoever runs the migration).
- The forward migration succeeds cleanly against unmodified
  `civicdemo_test` data (no seeded violations) and the new composite
  unique index is confirmed present via `SHOW INDEX`.
- The rollback migration removes exactly the new index and nothing
  else — confirmed via `SHOW INDEX` before/after, and via the full
  existing regression suite still passing after rollback (proving no
  behavior outside this one index was affected in either direction).
