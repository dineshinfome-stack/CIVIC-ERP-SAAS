# Phase 1 — Operational Tooling Plan (Task 5, Revision 3)

Proposed operational tools — none implemented yet (Stage 1 is
audit/design only). Modeled on this codebase's existing operational
command conventions (`RebuildTestDatabase`, `RecoverExternalOperations`,
`PruneIdempotencyKeys`) rather than inventing new patterns.

**Revision 3 adds two Phase 1A tools** (§0a, §0b, below) that didn't
exist in Revision 2, where the same per-company setup work was still
(incorrectly) a migration-time side effect rather than an explicit
operational action. §1-§6 are otherwise Phase 1B/1C tools, materially
unchanged.

## 0a. Guarded company preparation (new — Phase 1A)

`php artisan inventory:prepare-company {company} [--dry-run]`

Full behavior specified in `proposed-architecture.md` §14b and
`migration-and-cutover-plan.md` §1 — this entry exists so it's findable
alongside every other operational command, not a second design. One
company at a time, explicit ID required, dry-run capable, idempotent,
per-product halt-and-continue reporting, creates only the `MAIN`
warehouse/`inventory_settings`/`product_inventory_settings` rows — never
a lifecycle transition, never a `stock_movements` posting (none exist in
Phase 1A). This is the operational replacement for what Revision 2
mistakenly had a schema migration do automatically for every company at
once.

## 0b. Company-deletion inventory cleanup (new — Phase 1A)

Not a directly-invoked artisan command — `CompanyInventoryCleanupService::cleanupDisabled(Company $company)`
is called from `CompanyObserver::deleting()` automatically, as part of
the existing company-deletion flow (`proposed-architecture.md` §14d).
Documented here because it's the operational mechanism that makes
`Company::destroy($id)` keep working, unchanged from an operator's
perspective, for the overwhelming majority of companies (anything
`disabled`) despite the new `RESTRICT` relationships this phase
introduces. It performs no reporting/dry-run of its own (it's not
separately invoked — its behavior is exercised, and observable, only as
part of an actual company deletion) and touches only
`product_inventory_settings`/`warehouse_bins`/`warehouses`/
`inventory_settings` rows for the one company being deleted, in
dependency order, never `stock_movements` (which cannot exist for a
`disabled` company by construction).

## 1. Ledger-versus-balance reconciliation (revised — two projection tiers)

`php artisan inventory:reconcile [--company=] [--product=] [--dry-run]`

Read-only by default (`--dry-run` is implicit unless a `--fix` flag is
explicitly passed — inverted-default deliberately, so the safe mode is
what running the command without thinking about flags does). For each
`(company_id, product_id, warehouse_id)` combination in scope, computes
`SUM(stock_movements.quantity)` fresh and compares it against the live
`stock_positions.quantity_on_hand` — **and, corrected per the review's
bin-split design (`proposed-schema.md`), separately checks every
`(company_id, product_id, warehouse_id, bin_id)` combination against
`stock_bin_positions`, plus a third check that
`SUM(stock_bin_positions.quantity_on_hand)` for a bin-tracked
warehouse+product agrees with that same pair's `stock_positions` row** —
three distinct drift classes, reported separately, since a bug could in
principle affect one tier without the other. Once Phase 1D exists, the
same three-tier check is repeated for
`stock_batch_positions`/`stock_bin_batch_positions` keyed by `batch_id`
instead of `product_id`. Outputs a report: N positions checked (per
tier), M in agreement, K drifted (with the exact expected-vs-actual
delta for each). Never writes anything unless `--fix` is passed, in
which case each drifted row is corrected via the **same** locked
read-modify-write path the posting service itself uses (never a raw
`UPDATE`) — drift correction goes through
`InventoryPostingService`-adjacent code, not around it, so the
correction is itself auditable (though a reconciliation-driven
correction is not itself a new `stock_movements` row, since it isn't a
business event — it's recorded in the command's own log output and,
if warranted, an operational note, not the business ledger). This
command never needs to touch the ledger-immutability trigger's bypass
mechanism (§7, new, below) — every write it performs targets a
projection table, never `stock_movements` itself, which the immutability
design (`proposed-architecture.md` §4) already permits unconditionally
(rebuild tooling may rewrite projections; it has no code path touching
the ledger).

Scoping note: reconciliation is meaningful for a company in any
`inventory_settings.lifecycle_state` except `disabled` (a `disabled`
company has no `stock_movements` rows to compare against by
construction) — the command's `--company` scoping includes `preparing`
companies deliberately, since gate 5 of activation (§`proposed-architecture.md`
§5) requires a clean reconciliation *before* a company can reach
`active` in the first place.

Any drift found is treated as **an incident to investigate**, not a
routine occurrence — per `proposed-architecture.md`'s framing, the whole
point of the atomic movement+position update is that drift should be
structurally impossible; a drift finding means either a bug in the
posting service or an out-of-band write that bypassed it (evidence
someone violated the "no direct writes" architectural rule), and the
command's output is written to make that distinction investigable (it
logs the drifted row's `last_movement_id` so an operator can see exactly
what the position last claimed to reflect).

## 2. Balance rebuild

`php artisan inventory:rebuild-position --company= --product= --warehouse= [--bin=]`

A narrower, explicit, single-row version of §1's `--fix` path — rebuilds
one specific `stock_positions` row (or, when `--bin=` is supplied, the
corresponding `stock_bin_positions` row) from scratch (deletes and
re-derives, or upserts) under lock, for use when an operator already
knows which row is wrong (e.g., pointed at by a support ticket) rather
than running a full reconciliation sweep. Requires all three base
scoping flags (no "rebuild everything" shortcut on this command — that's
§1's `--fix` job, which has its own explicit reporting) to reduce the
chance of an accidental blanket rebuild. Rebuilding a `stock_positions`
row does **not** cascade into rebuilding its `stock_bin_positions`
children automatically — each tier is addressed explicitly, so an
operator who only meant to fix the warehouse-level row can't
accidentally overwrite bin-level data that was actually correct.

## 3. Stuck/failed posting visibility

`php artisan inventory:pending-review`

Lists every `stock_opening_balances` row still in `status='draft'`
(per `migration-and-cutover-plan.md` §7 — these are deliberately never
auto-posted) older than a configurable threshold, and every product the
conversion tool halted (§8 of the same document) with its halt reason,
grouped by company. This is the operational surface an admin uses to
work through the migration's own "ready for human review" queue — not a
generic error log, a specific worklist matching this phase's specific
halt-safety design.

## 4. Migration dry run

`php artisan inventory:convert-legacy-stock --company= [--dry-run]`

The conversion tool itself (`migration-and-cutover-plan.md` §4-§10),
with `--dry-run` producing the full "N converted, M halted, reasons"
report **without creating any `stock_opening_balances` rows at all** —
lets an operator see exactly what a real run would do, including every
halt reason, before committing to it. Idempotent and restartable per
the migration plan's own §10/§12 (safe to run for real afterward, safe
to interrupt and resume). Report output explicitly confirms, for every
halted-for-negative-balance product, that
`inventory_settings.negative_stock_policy` and every product's own
override were read but never written by this run — a visible line in
the report, not merely true by code inspection, so an operator reviewing
the output doesn't have to trust that invariant blindly.

**New — precision validation** (per `proposed-architecture.md` §3's
reporting requirement): the dry-run pass also checks every legacy
quantity value it examines (`products.opening_stock`,
`purchase_stock_adjustments.net_quantity`/`quantity_adjustment`) for
whether it requires more than four decimal places to represent exactly
(a value like `12.34567` would be flagged; `12.3400` would not). Any
such value is reported explicitly, by product, **before** any
conversion proceeds — this is the concrete mechanism satisfying "report
before implementation if real data requires greater scale." Run against
`civicdemo`'s own data at design time (`inventory-data-profile.md`/this
document's own precision finding), every existing value is a whole
number, so this check currently reports nothing — but the check itself
is part of the tool's design regardless, since `civicdemo`'s data is not
representative of every future customer's.

## 5. Safe diagnostics without modifying `civicdemo`

Every command above defaults to read-only behavior and explicitly
requires an opt-in flag (`--fix`, or simply not passing `--dry-run` for
the conversion tool) to write anything — consistent with this whole
audit's own operating rule ("use `civicdemo` only for read-only schema
and data inspection"). None of these commands are destructive in the
sense `DatabaseSafetyGuard` cares about (they don't drop/truncate/reset
a database), so that guard's specific protection doesn't directly apply
to them — but the same spirit (default-safe, explicit-opt-in-to-write)
is applied throughout this design regardless, and `--fix`/non-dry-run
invocations against `civicdemo` specifically should require the same
kind of deliberate, reviewed confirmation this engagement has applied to
every other write throughout Phase 0/A/A.1, not just whatever the
command's own flag parsing happens to allow.

## 6. `inventory:pending-review` scope, corrected

Per §5's `inventory_settings` lifecycle correction
(`proposed-architecture.md` §5), this command's grouping-by-company view
also surfaces each company's current `lifecycle_state` and which of the
five activation gates remain unsatisfied — the same underlying check
`InventorySettingsLifecycleService` performs on a `preparing→active`
attempt, exposed here read-only so an operator can see *why* a company
hasn't activated without triggering a real (and potentially
premature) activation attempt just to find out.

## 7. Ledger-immutability trigger bypass for test/ops tooling

Per `proposed-architecture.md` §4's test-teardown design: a new
test-support helper (`tests/Support/LedgerMaintenanceMode.php` or
similar, exact location decided at implementation time) sets the
session variable `@stock_movements_maintenance_mode` **only** after
calling `DatabaseSafetyGuard::ensureSafeToDestroy()` and confirming it
passes — this is the **only** sanctioned way any code, test or
operational, ever bypasses the `stock_movements` immutability triggers.
No operational command in this document (§1-§6) ever needs this bypass
— every one of them writes only to projection tables, which carry no
such trigger. This section exists so the mechanism is documented once,
in the operational-tooling context it's most likely to be asked about,
rather than only in the architecture document's test-teardown aside.

## 8. Monitoring/alerting hooks (noted, not designed in depth)

`inventory:reconcile`'s machine-readable output (exit code non-zero on
any drift found) is designed to be cron-schedulable and wired into
whatever alerting this operator already uses — not built in Phase 1,
since no such infrastructure was found to exist for any other subsystem
in this codebase's audit history either (no cron job anywhere touches
stock today, confirmed in `inventory-code-map.md` §14), so adding
monitoring infrastructure specifically for this one subsystem would be
scope creep beyond what the current workflows justify.
