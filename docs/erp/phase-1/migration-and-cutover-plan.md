# Phase 1 — Migration and Cutover Plan (Task 4, Revision 3)

Halt-safe transition design from today's `purchase_stock_adjustments`
model to the new ledger. **Consistent with `docs/erp/phase-0/phase-1-schema-proposal.md`'s
own backfill strategy** ("no automatic backfill in the migration
itself") — this plan sharpens that principle with the specific ambiguity
cases this audit's Task 0/2 found that Phase 0 didn't have visibility
into (the unfiltered-lookup row collisions, the shared-header
cross-product risk, the non-idempotent PO-delivery re-fire).

**Revision 3 note — phase boundaries, corrected once more**: §1 is
rewritten — Revision 2 still had a *migration* seed the default
warehouse and `inventory_settings` row per company; per this round's
review (`proposed-architecture.md` §14a), **schema migrations never
insert per-company data at all** — that work moves entirely to the new,
guarded `inventory:prepare-company` command (§1 below, rewritten) for
existing companies, and to `CompanyObserver::created()` (§1a, new) for
companies created after Phase 1A ships. §11a/§11b (new) cover the
company-creation and company-deletion audits and the deletion
compatibility policy. §3-§10 (the legacy `purchase_stock_adjustments`
analysis/conversion tool and opening-balance workflow) remain **Phase
1C** scope, unchanged in content, still not built until Phase 1A/1B are
separately approved and implemented. §13 remains corrected to the
`inventory_settings` lifecycle table.

## Guiding rule, stated once, applied throughout

**No migration step may guess.** Where the existing data is ambiguous
about what it means (which row is "the" current balance for a product;
whether a manual-adjustment row and an auto-tracked row for the same
product should merge or coexist), the migration **halts and reports**,
never silently picks an interpretation — the same standard the
`2026_04_14_090001` backfill migration violated (it collapsed multiple
rows per product to one via a `COALESCE(MAX(type='quantity'), MAX(id))`
heuristic and deleted the rest, exactly the "overly broad... mistake"
this phase is instructed not to repeat). **This round extends the same
rule to per-company data creation itself, not just legacy-adjustment
conversion** — a schema migration silently creating rows for every
existing company was itself a smaller instance of the same class of
mistake (automatic, unbounded, no dry-run, no per-company halt
granularity), corrected below.

## 1. Default warehouse and `inventory_settings` preparation — corrected (Phase 1A, command-driven, not migration-driven)

**Rejected**: Revision 2's design, where a schema migration itself
created one `warehouses` row (`code='MAIN'`, `is_default=1`) and one
`inventory_settings` row per existing company. **Replaced**: Phase 1A's
migrations (`proposed-schema.md`'s corrected, schema-only order) create
**no** per-company rows at all. Two separate mechanisms now do this
work, for two different populations of companies:

**For companies that already exist when Phase 1A ships** — the guarded
`php artisan inventory:prepare-company {company} [--dry-run]` command
(full behavior in `proposed-architecture.md` §14b and
`operations-plan.md`): one company at a time, explicit ID required, no
"prepare all" mode, dry-run capable, idempotent. Per company, when not
halted, it creates: one `warehouses` row (`code='MAIN'`,
`name='Main Warehouse'` — **no `is_default` field to set**, since that
column no longer exists, per `proposed-architecture.md` §5a), one
`inventory_settings` row (`lifecycle_state='disabled'`,
`default_warehouse_id` left `NULL`), and `product_inventory_settings`
rows for currently-tracked products (§3 below, unchanged content). It
does **not** call `WarehouseService::setDefault()` — the `MAIN`
warehouse existing and being *chosen* as the company's default are two
separate, explicit facts (`proposed-architecture.md` §5a); this command
only creates the former.

**For companies created after Phase 1A ships** — `CompanyObserver::created()`
(§1a below) creates the `inventory_settings` row (`disabled` state)
immediately, as part of ordinary company provisioning, alongside every
other per-company default that hook already creates. It does **not**
create a `MAIN` warehouse or any `product_inventory_settings` rows — a
brand-new company has no tracked products yet, and creating an unused
warehouse for every signup regardless of whether the company ever
enables inventory would be speculative complexity this phase's own
constraints prohibit (`proposed-architecture.md` §14c has the full
rationale). A brand-new company runs `inventory:prepare-company`
itself, later, if and when it actually wants a `MAIN` warehouse and
per-product settings — the same command as an existing company would,
with the `inventory_settings` row it needs already in place from
creation.

## 1a. Company-creation integration — audited, not assumed

Full audit in `proposed-architecture.md` §14c; summary: `Company::create(...)`
is test/seeder-only, never used in production. The two real production
paths (`SuperAdmin\CompanyController::store()` via `storeAndUpdate()`,
and the public-signup `SuperAdmin\CompanyRegisterController::register()`)
both use `new Company(); ...; $company->save();`, both wrapped in a
manual `DB::beginTransaction()`/`commit()` at the controller level, and
both — because neither bypasses Eloquent's save lifecycle — reliably
fire `CompanyObserver::created()`, the codebase's own single,
already-established hook for "everything a new company needs"
(currencies, roles, module settings, invoice settings, and more, all
provisioned there today for both paths simultaneously). This audit adds
one more call to that same hook: create the company's `inventory_settings`
row, `disabled` state. No new integration point invented; the existing
one extended, transactionally consistent with every other default it
already creates.

## 2. Default bin strategy

**No bin is created by default** — neither by a migration nor by the
guarded preparation command. Bins are optional at the schema level
(`proposed-schema.md`) and nothing in the current system has any concept
of sub-warehouse location — inventing one during preparation would be
exactly the kind of "speculative complexity not justified by current
workflows" this phase's constraints prohibit. A company that wants bins
creates them explicitly, later, through ordinary UI/admin action, using
`WarehouseBinService`.

## 3. Mapping existing products (Phase 1A, via the guarded command)

For each product this audit's Task 0/2 already flagged
(`track_inventory='1'`), `inventory:prepare-company` creates a
`product_inventory_settings` row (`tracking_mode='quantity_only'`,
`valuation_method='none'`, `inventory_unit_id` = the product's existing
`unit_id`, `default_warehouse_id` = the company's newly-created `MAIN`
warehouse — a per-product placement hint, distinct from and independent
of `inventory_settings.default_warehouse_id`'s company-wide
authoritative role, per `proposed-architecture.md` §5a). Products with
`track_inventory='0'` or `type='service'` get **no**
`product_inventory_settings` row at all — consistent with
`stock-semantics-audit.md`'s confirmed finding that services are never
stock-tracked today; adding a row for them would imply a tracking
decision nobody made. **New halt conditions**, per
`proposed-architecture.md` §14b, checked per product, skip-and-continue
(not abort-the-run): a `track_inventory='1'` product whose `unit_id` is
`NULL`; a product whose `unit_id` references a `unit_types` row
belonging to a **different** company (checked defensively even though
`inventory-data-profile.md` found zero such cases at audit time — a
migration/command must not assume a past snapshot still holds); a
product whose `company_id` doesn't match the company the command was
invoked for.

## 4. Translating historical `purchase_stock_adjustments`

This is the step requiring the most care, because — per
`stock-semantics-audit.md` §1 and `inventory-call-sites.json` W1-W4 —
today's rows are not a clean, single-formula history. The plan
distinguishes three row shapes and handles each differently:

- **A. The auto-tracked row** (`type='quantity' AND inventory_id IS
  NULL`, exactly one per product where it exists) — its `net_quantity`
  is a genuine running balance, but its *history* (which individual PO
  deliveries contributed to it) is not reconstructible from this row
  alone; only the current total is known. **Not migrated as movements**
  — see §9 (opening-balance treatment instead).
- **B. Manual-adjustment rows** (`inventory_id NOT NULL`) — each is a
  genuine historical event, in principle convertible to a
  `stock_movements` row directly (`movement_type` derived from
  `type`/sign of `quantity_adjustment`, `posting_key =
  "legacy_adjustment:{row.id}"`). **Convertible, but only where
  unambiguous** — see the halt conditions in §8.
- **C. Any product with BOTH an auto-tracked row and one or more
  manual-adjustment rows** — this is the exact ambiguous case §3 of
  `inventory-call-sites.json` (W3/W4) shows can already be corrupted by
  the current code's own unfiltered lookups (a manual/opening-stock edit
  may have already overwritten the wrong row). **This case always
  halts** for manual review before any conversion — see §8.

## 5. Distinguishing manual adjustment history from auto-tracked balance rows

The `inventory_id IS NULL` vs. `NOT NULL` distinction is the only
reliable signal available (per `stock-semantics-audit.md` §1) — used as
the primary classifier. A secondary check cross-references each row's
`company_id`/`product_id` pair against whether that product has ever had
a delivered `purchase_order` (join through `purchase_items` +
`purchase_orders.delivery_status='delivered'`) to sanity-check
classification A; a mismatch (an `inventory_id IS NULL` row for a
product with no delivered PO in its history, like `civicdemo`'s own
single row — see §2) is itself flagged as ambiguous and halts, since it
suggests the row is actually opening-stock (workflow W3), not a genuine
PO-delivery accumulation, and should be handled as an opening balance,
not a "purchase receipt" movement.

## 6. Avoiding the overly broad uniqueness mistake previously discovered

No migration step in this plan adds any new uniqueness constraint to
`purchase_stock_adjustments` itself, and no step deletes or consolidates
existing rows in that table. **`purchase_stock_adjustments` is left
completely untouched, forever, by this migration** — exactly matching
Phase 0's proposal ("the old path must show zero behavior change for
anyone not opted in"). All new constraints (`UNIQUE(company_id,
posting_key)` etc.) live only on the new tables, which start empty.

## 7. Opening-balance movements

For every product classified under §4's case A or C-after-manual-review,
one `stock_opening_balances` row is created: `quantity` = the
auto-tracked row's current `net_quantity` (case A) or the
manual-review-confirmed correct current balance (case C), `warehouse_id`
= the company's default, `as_of_date` = today (the date the conversion
ran, not a fabricated historical date — the true "as of" date for a
collapsed/ambiguous balance is not recoverable, and claiming otherwise
would be exactly the kind of silent historical reclassification this
plan prohibits), `status='draft'`. **Never auto-posted** — an
explicit, separate admin action reviews and posts each one (or a
batch), which is the one step that actually writes the corresponding
`stock_movements` row. This mirrors Phase 0's proposal exactly.

## 8. Handling ambiguous or inconsistent data — explicit halt conditions

The conversion tool (a console command, not a migration file — see §12)
halts entirely (writes nothing for the affected product, logs the
reason, continues to the next product rather than aborting the whole
run) when:

- A product has both an auto-tracked row and one or more manual-
  adjustment rows (§4 case C) — requires human judgment about whether
  they represent the same physical stock or need reconciliation.
- A product's classified "current balance" (from any row) is negative
  — per `stock-semantics-audit.md` §1, negative stock is possible today
  by omission, and migrating a negative balance forward without review
  risks encoding a data-entry error as permanent history. **This halt is
  absolute and one-directional**: a negative legacy balance halts that
  product for human review and has **no other effect of any kind** — in
  particular, the conversion tool has no code path that reads or writes
  `inventory_settings.negative_stock_policy` or any product's
  `product_inventory_settings.negative_stock_policy` at all. Finding
  negative legacy data can never silently cause a company's or a
  product's policy to become `allow` — policy is set only by a separate,
  explicit admin action, structurally unreachable from this tool's own
  execution path (the tool's Eloquent/query layer for the conversion
  simply has no reference to that column).
- A product's `purchase_stock_adjustments` row references a
  `reason_id` that no longer resolves (orphaned FK) — not expected given
  `ON DELETE CASCADE` on that relationship, but checked defensively
  since `inventory-data-profile.md`'s clean-integrity findings are
  correctness-at-current-volume, not a schema guarantee.
- A product is `track_inventory='1'` but has **no**
  `purchase_stock_adjustments` row at all — an internally inconsistent
  state (tracking enabled, no stock row ever created) that the
  migration flags rather than assumes means "zero stock."
- Detecting negative or malformed values generally: any `net_quantity`
  that fails to parse as a finite decimal, or a `quantity_adjustment`
  inconsistent in sign with `net_quantity`'s implied direction, halts
  that product specifically.

**Not every historical adjustment can be converted safely — this is a
stated assumption of the plan, not a gap in it.** The console command's
final output is a report: N products converted cleanly, M halted with
reasons, ready for human review before those M are individually
resolved and re-run.

## 9. Reconciliation against existing `net_quantity`

After any opening balance is posted (§7), the resulting
`stock_positions.quantity_on_hand` for that product+warehouse is
compared against the ORIGINAL (pre-migration, snapshotted) `net_quantity`
value it was derived from — this is a self-consistency check (they
should be identical, since the opening balance was set FROM that value),
not an independent verification, and exists to catch a bug in the
conversion tool itself, not a data problem.

## 10. Migration batching and restartability

The conversion tool processes one company at a time, and within a
company, one product at a time, each in its own short transaction
(create the `stock_opening_balances` row; posting is separate and
manual per §7). A crash or interruption mid-run leaves already-processed
products in their new `draft` opening-balance state and does not
re-process them on restart (idempotent — checked via `stock_opening_balances`'s
own `UNIQUE(company_id, product_id, warehouse_id)`, so re-running the
tool against an already-processed product is a clean no-op, not a
duplicate). Halted products (§8) are simply skipped again on restart
until manually resolved.

## 11. Forward migration

Every schema migration listed in `proposed-schema.md`'s order is
purely additive (new tables only — no column added to or dropped from
`products`, `purchase_stock_adjustments`, or any other existing table).
This satisfies the "prefer additive migrations" constraint by
construction, not by careful minimization of an otherwise-invasive
change.

## 11a. Company deletion — audited, and a compatibility policy defined

Full audit and policy table in `proposed-architecture.md` §14d;
summary: `companies` has no `deleted_at` (every deletion is a hard
delete); the one production path is
`SuperAdmin\CompanyController::destroy()` →
`Company::destroy($id)` → `CompanyObserver::deleting()` (today: file
storage + notification cleanup only) → the actual row delete, relying
on each related table's own `ON DELETE` behavior.

**The risk this migration plan must not introduce**: with
`inventory_settings.company_id → companies.id` as `RESTRICT` (§4/§14 of
`proposed-architecture.md`, deliberate, so ledger history can't be
silently destroyed) and every company eventually carrying an
`inventory_settings` row (via §1/§1a above), `Company::destroy($id)`
would fail with a raw FK violation for **any** prepared company, even
one that never activated inventory — breaking existing SuperAdmin
functionality unrelated to this phase.

**Policy, enforced in `CompanyObserver::deleting()`** (extending the
existing hook, not adding a new one): a company with no
`inventory_settings` row is unaffected (deletion proceeds exactly as
today); a `disabled` company (with no `stock_movements` — trivially
true throughout Phase 1A) has its `product_inventory_settings`/
`warehouse_bins`/`warehouses`/`inventory_settings` rows automatically
cleaned up, in that dependency order, by a new
`CompanyInventoryCleanupService::cleanupDisabled()`, then deletion
proceeds; a `preparing` company's deletion is **rejected** until an
admin explicitly cancels preparation first (a separate action, never an
automatic side effect of the delete attempt); an `active`/`suspended`
company, or any company with real ledger history regardless of its
current state, has its deletion **rejected outright** — archival/
deactivation only, no override. Full table and rationale in
`proposed-architecture.md` §14d.

## 12. Rollback limitations after ledger posting begins

Rolling back the **schema** migrations (before any company has any
`stock_movements` row at all) is a standard `migrate:rollback` — the new
tables are simply dropped, nothing existing is touched, zero data-loss
risk (matching Phase 0's proposal). **Once even one `stock_movements`
row has been posted for any company — which, per §7, happens no earlier
than the first opening-balance posting action in Phase 1C, always
strictly before that company can reach `inventory_settings.lifecycle_state='active'`
— schema rollback is no longer safe for the whole database**, not just
for that one company, since `stock_movements` is a single shared table
across all tenants. This plan's answer: rollback of the *schema*
remains available only up until the very first opening-balance posting
happens for *any* company on the whole install; past that point,
per-company "rollback" means transitioning that company's
`inventory_settings.lifecycle_state` to `suspended` (§13), never
touching the schema — the tables and that company's history stay,
simply not accepting new postings, until whatever issue triggered the
rollback is resolved.

## 13. Company inventory configuration and cutover (corrected)

**Replaces** the single-boolean flag this document proposed in
Revision 1, per the review-gate decision — see
`proposed-architecture.md` §5 and `proposed-schema.md`'s
`inventory_settings` table for the full lifecycle design
(`disabled → preparing → active → suspended`,
`InventorySettingsLifecycleService` as the sole writer, five explicit
activation gates).

This document's own role in that lifecycle: the Phase 1C tooling
described in §3-§10 above is what a company's transition through
`preparing` actually *does* — running the legacy-data conversion tool
(§4-§10), reviewing and posting (or explicitly confirming zero)
opening balances (§7, setting `opening_balance_review_status`
accordingly), and reconciling (§9) are the concrete actions that
satisfy activation gates 2-5. Gate 1 (an active default warehouse is
chosen) is satisfied once, for a given company, both
`inventory:prepare-company` has created its `MAIN` warehouse **and** an
admin has explicitly called `WarehouseService::setDefault()` to adopt
it (or another active warehouse) as `inventory_settings.default_warehouse_id`
— corrected from Revision 2's "already satisfied by seeding" framing,
which assumed the now-removed automatic-default behavior. **Phase 1
itself ships with no company ever
reaching `active`** — per the brief's "keep future Delivery
Challan/GST integration possible without implementing it" constraint,
nothing calls the posting service from any real document in this phase
(Phase 1D's batch/serial work and everything after remains
document-free too), so activation's only Phase 1-era purpose is to
prove the gating mechanism itself works end-to-end, exercised by tests
(`test-strategy.md`), not by any real production cutover decision yet.

## 14. Preventing dual writing after cutover

Not applicable within Phase 1 itself (no document writes to either
system yet, since no document is wired to the new ledger in this
phase). Recorded here as the explicit design constraint for whichever
future phase performs the first real integration (e.g., migrating
`PurchaseOrderObserver`'s delivery-triggered increment onto
`postReceipt()`): that phase must remove the OLD write path
(`PurchaseOrderObserver::incrementStockAdjustment()`) in the **same**
change that adds the new one, never run both simultaneously — dual
writing would silently reintroduce exactly the "which formula is
correct" problem this whole phase exists to eliminate.

## Summary: what Phase 1 actually changes in `civicdemo`/production data

**Nothing, automatically — corrected once more this round to mean it
even more strictly.** Migrations create new tables, empty, full stop —
not even a default warehouse. A `MAIN` warehouse, an `inventory_settings`
row, and `product_inventory_settings` rows for currently-tracked
products only appear for an existing company once an admin explicitly
runs `inventory:prepare-company {company}` for it — one company,
reviewed, dry-run-able first. A brand-new company gets only its
`inventory_settings` row automatically (via `CompanyObserver::created()`,
alongside every other per-company default that hook already
provisions) — never a warehouse, never product settings, until that
company's own preparation is explicitly run too. Everything past that —
opening-balance creation, review, and posting, and lifecycle activation
itself — remains an explicit, reviewable, restartable, per-company/
per-product admin action, never a blanket migration-time transformation.
Given `civicdemo`'s own near-zero data volume (`inventory-data-profile.md`
§6), this plan's halt-safety matters far more for the general case (a
real customer with meaningful transaction history) than for this
specific environment, and is written accordingly.
