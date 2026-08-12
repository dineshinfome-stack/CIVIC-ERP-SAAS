# Phase 1B — Stage 1 Review-Gate Report

Branch `feature/erp-phase-1b-stock-ledger`, branched from `main` at `579536e` (the Phase 1A permission-provisioning hotfix merge).

## Review-gate correction round (this document's current version)

The implementation review found three items requiring correction before approval. All three are fixed; "Implementation Report" below (unchanged as the closing implementation account except where this section points into it) and everything after it remain the historical record.

### C1. Bin-level negative-stock enforcement (root cause and fix)

**Root cause**: `InventoryPostingService::applyPositionUpdate()` computed both the warehouse-level and bin-level resulting quantities, but only ever passed the warehouse-level one to `enforceNegativeStockPolicy()`. When a movement carried a `binId`, the bin-level projection was still written unconditionally — so a bin could be driven negative under the `block` policy whenever the *warehouse's* aggregate stock happened to remain non-negative, even though the specific bin the movement targeted did not have enough.

**Fix** (`app/Services/InventoryPostingService.php`, `applyPositionUpdate()`): both `lockOrCreatePosition()` and (when `binId !== null`) `lockOrCreateBinPosition()` are now called and their resulting quantities computed *before* either row is validated or saved. `enforceNegativeStockPolicy()` runs against the warehouse-level quantity, then — only if a bin is involved — against the bin-level quantity, and only after both checks pass are the two rows written. A rejection at either tier therefore leaves both locked rows completely unmodified, and the caller's `DB::transaction()` rolls back the movement insert that already happened; no partial projection state is ever persisted.

**Bin-level policy semantics, by movement kind**:
- **Receipt**: always increases both tiers — the block policy can never reject a receipt (a positive delta can't produce a negative result from a non-negative starting point in either tier).
- **Issue / adjustment (decrease)**: now checked against both the warehouse aggregate and the specific bin. `block` rejects if *either* tier would go negative; `allow` permits both regardless.
- **Transfer**: the outbound leg's bin-level check applies to the `fromBinId` bin exactly as an issue would; the inbound leg's bin-level check applies to the `toBinId` bin exactly as a receipt would (so only the outbound leg can realistically be rejected by this policy). A rejection at either leg rolls back the whole group — no partial leg, no orphaned group row (see C2).
- **Reversal**: gets no special exemption from either tier's check — a reversal is just a negative-quantity `applyPositionUpdate()` call like any other, so if reversing a movement would (given whatever has happened to the position since) take a bin negative under `block`, it is rejected exactly as an issue would be. Proven by a dedicated test (`test_reversal_is_still_subject_to_the_bin_level_block_policy_not_exempt_from_it`) that deliberately builds an already-negative bin under `allow`, switches to `block`, and confirms the reversal that would push it further negative is rejected — not silently allowed because "it's undoing something."

**Tests added** (`tests/Feature/Inventory/InventoryPostingServiceTest.php`, 6 new; `tests/Feature/Inventory/StockLedgerConcurrencyTest.php`, 1 new real-concurrency test): warehouse-sufficient-but-bin-short rejected under `block`; the rejection leaves the ledger and both position tiers completely unchanged; the identical scenario succeeds under `allow`; a transfer is rejected when its outbound bin lacks stock even though the source warehouse's aggregate does not; a full-bin-receipt reversal succeeds and returns the bin to exactly zero (regression proof the new check doesn't over-reject a legitimate reversal); a reversal that would push an already-negative bin further negative is rejected under `block`; and a real multi-process test (`test_concurrent_limited_stock_issues_against_the_same_bin_never_go_below_zero_under_block_policy`, 6 concurrent issuers against a 50-unit bin, exactly 5 succeed and 1 is rejected, final position and bin-position both land at exactly `0.0000`).

### C2. Fault-injection atomicity proof

**Design**: `Tests\Support\PostingFaultInjector` (new, `tests/Support/PostingFaultInjector.php`) lets a test arm a named checkpoint; `InventoryPostingService` calls a private `injectTestFault(string $point)` helper at five points inside its open transactions, which throws `Tests\Support\PostingFaultInjectedException` (a plain `RuntimeException` subclass) if that checkpoint is currently armed, then immediately disarms (single-shot). Because the thrown exception is not a `QueryException`, Laravel's `DB::transaction($callback, $attempts)` retry logic — which only retries a recognized deadlock `QueryException` — never catches or retries it; it propagates out on the first attempt and the whole transaction rolls back exactly once, which is what every test below asserts against.

**Why this cannot be activated in production** (two independent, unrelated barriers, not just one flag):
1. `PostingFaultInjector::armAt()` calls `App\Support\Testing\DatabaseSafetyGuard::ensureSafeToDestroy()` first, unconditionally — the same gate every destructive test-database operation in this repository already passes through. It throws immediately unless the active connection is a recognizably disposable `_test`-suffixed database under `APP_ENV=testing` (never `civicdemo`).
2. `InventoryPostingService::injectTestFault()` checks `app()->environment('testing')` **before referencing `PostingFaultInjector` at all**, and `Tests\Support\` is mapped only under composer's `autoload-dev` (see `composer.json`) — a production install built with `composer install --no-dev` has no autoloader entry for the `Tests\` namespace, so the class does not exist to be loaded. The environment check is what prevents the class reference from ever being evaluated outside testing, so this holds regardless of whether a given deployment happens to ship the `tests/` directory.

**Checkpoints** (`InventoryPostingService`'s new `FAULT_*` constants): `movement_inserted` (after the ledger row is inserted, before any position mutation — wired into `postSingle()` and `reverse()`); `warehouse_position_saved` (after the warehouse-level position is saved, before the bin-level position is saved — wired into the shared `applyPositionUpdate()`); `leg_outbound_inserted` (after only the first of a two-leg group's rows is inserted — wired into both `postTransfer()` and `reverseTransferGroup()`); `before_commit` (after every write the call will make has happened, immediately before the transaction closure returns — wired into `postSingle()`, `reverse()`, `postTransfer()`, `reverseTransferGroup()`).

**Tests added** (`tests/Feature/Inventory/PostingAtomicityFaultInjectionTest.php`, new file, 6 tests) — each captures a complete snapshot (movement count, posting-group count, every warehouse's position quantity, every relevant bin's position quantity) before the call, forces the injected failure, catches `PostingFaultInjectedException`, and asserts the post-call snapshot is **exactly** equal to the pre-call one:
- `test_fault_after_movement_insert_before_position_mutation_rolls_back_the_whole_transaction` — single receipt, `movement_inserted`.
- `test_fault_after_warehouse_position_save_before_bin_position_save_rolls_back_both` — bin-attributed receipt, `warehouse_position_saved`; proves the *already-saved* warehouse position is itself rolled back, not just left un-worsened.
- `test_fault_after_projection_mutation_before_commit_rolls_back_everything` — single receipt, `before_commit`, after both the movement and the position have already been written.
- `test_transfer_fault_after_outbound_leg_before_inbound_leg_rolls_back_the_group_and_both_legs` — `postTransfer()`, `leg_outbound_inserted`; proves the posting group itself (created before either leg) and the one leg that did get inserted are both rolled back — never a one-legged transfer.
- `test_reversal_fault_after_movement_insert_before_position_mutation_rolls_back_everything` — `reverse()`, `movement_inserted`.
- `test_reverse_transfer_group_fault_after_outbound_leg_before_inbound_leg_rolls_back_the_reversal_group_and_both_legs` — `reverseTransferGroup()`, `leg_outbound_inserted`; proves the reversal group and its one written leg roll back while leaving the *original* transfer group and its legs completely untouched.

This closes the gap named in the review: the pre-existing atomicity tests proved a validation-rejected request (fails *before* any write) writes zero rows; these six prove a fault injected *after* some writes already executed inside the same open transaction still leaves zero trace, for every one of the five required checkpoints plus the transfer/reversal two-leg cases, without relying on timing or sleeps — the injector fires deterministically at a named point in the code, not a race window.

### C3. Stale CHECK-constraint documentation

`review-gate-report.md` (this file, Revision round 2 item 8 and item 10), `test-plan.md` (§2a), and `migration-plan.md` (the migration table) previously still described or implied a `chk_stock_posting_groups_no_self_reversal` **CHECK** constraint as part of the current schema, even though the Implementation Report above (§2, §8) already correctly documented its replacement. All three now explicitly state: **ten** `stock_movements` CHECK constraints, **zero** `stock_posting_groups` CHECK constraints (MariaDB 10.4 unconditionally rejects a CHECK referencing an `AUTO_INCREMENT` column, errno 1901), and the three-mechanism replacement actually implemented — the self-referential FK, the narrowly-scoped `trg_stock_posting_groups_no_self_reversal` `BEFORE INSERT` trigger, and `InventoryPostingService`'s construction (its two `StockPostingGroup::create()` call sites never supply an explicit `id`) — each with the exact test that proves it (`LedgerSchemaTest.php`'s three self-reversal tests, named in `test-plan.md` §2a). `ledger-schema-proposal.md` already stated this correctly and needed no change.

### C4. Verification (all three items together)

- **Focused suite** (`--filter=Inventory`): **208 passed**, 0 failures — 116 Phase 1B tests (103 original + 13 added this round: 6 bin-level sequential, 6 fault-injection atomicity, 1 bin-level concurrency) plus the 92 pre-existing Phase 1A/1B tests, all unaffected.
- **Full suite, run twice**: Pass 1 — `478 passed (1257 assertions)`, 0 failures, 0 errors. Pass 2 — run identically immediately after — `478 passed (1257 assertions)`, 0 failures, 0 errors. Identical both times; exactly 465 + 13 as expected.
- **`git diff --check`**: clean — only the same pre-existing LF/CRLF advisories on `composer.json`/`composer.lock` as every prior check in this engagement, not a content issue (exit code 0).
- **`civicdemo` fingerprint**: re-checked read-only against the default (non-testing) connection — `tables=519, companies=1, max_batch=41, perm_exists=YES, warehouses_has_bin_tracking=NO, stock_movements_exists=NO` — byte-identical to every prior check in this engagement, including the one taken immediately before this correction round began.
- **Exact changed-file list**: 6 modified (unchanged from before this round — `app/Models/InventorySetting.php`, `app/Models/Warehouse.php`, `app/Services/WarehouseBinService.php`, `app/Services/WarehouseService.php`, `composer.json`, `composer.lock`), plus 3 new files this round (`tests/Support/PostingFaultInjector.php`, `tests/Support/PostingFaultInjectedException.php`, `tests/Feature/Inventory/PostingAtomicityFaultInjectionTest.php`) on top of the 37 already-new application/test files from the original implementation pass (**correcting §16 below, which undercounted this as "36" — the file inside `tests/Feature/Inventory/Concerns/` was omitted from that figure**) — 40 new application/test files total — and the nine `docs/erp/phase-1b/` documents (three touched again this round: this file, `test-plan.md`, `migration-plan.md`; the other six, including `ledger-schema-proposal.md`, needed no further change).
- **Confirmation**: nothing was committed, pushed, merged, or opened as a PR during this correction round — `git log` still shows `HEAD` at the same commit as before Phase 1B work began. No existing ERP document flow, controller, or observer was touched or integrated with `InventoryPostingService` — this round only touched `InventoryPostingService.php` itself, the new fault-injector test infrastructure, and the test/doc files named above.

## Implementation Report

### 1. Implementation status

Complete against the approved final design. Every mandatory-scope item (A–G in the implementation instruction) is implemented and verified: the `brick/math` dependency, all five migrations, all four ledger models plus the immutability bypass, the `WarehouseService`/`WarehouseBinService`/`InventorySetting` wiring, `InventoryPostingService` and its DTOs/exceptions, `InventoryReconciliationService` and three artisan commands, and 103 new tests (91 sequential, 12 real multi-process). Nothing is committed, pushed, merged, or opened as a PR — the entire working tree change described here is uncommitted, per explicit instruction.

### 2. Exact schema created

Five migrations, applied in order against `civicdemo_test`:

| # | File | Creates/alters |
|---|---|---|
| 1 | `2026_08_12_090009_add_bin_tracking_enabled_to_warehouses_table.php` | `warehouses.bin_tracking_enabled BOOLEAN NOT NULL DEFAULT false`, guarded (`RuntimeException` if the column already exists) |
| 2 | `2026_08_12_090010_create_stock_posting_groups_table.php` | `stock_posting_groups` (5 columns, 3 unique indexes, self-referential composite FK, immutability triggers, the self-reversal `BEFORE INSERT` trigger) |
| 3 | `2026_08_12_090011_create_stock_movements_table.php` | `stock_movements` (19 columns including the generated `source_posting_identity`, 4 unique/composite indexes, 8 FKs, **10 named CHECK constraints**, immutability triggers) |
| 4 | `2026_08_12_090012_create_stock_positions_table.php` | `stock_positions` (7 columns, 1 unique index, 4 FKs) |
| 5 | `2026_08_12_090013_create_stock_bin_positions_table.php` | `stock_bin_positions` (8 columns, 1 unique + 1 supporting index, 5 FKs) |

Exactly the approved design, with three MariaDB-10.4-specific deviations discovered and resolved during implementation (full detail in `migration-plan.md`'s and `ledger-schema-proposal.md`'s implementation-status notes): self-referential composite FKs added as a separate `ALTER TABLE` after table creation (errno 150 otherwise); `stock_movements.reason_id` typed `unsignedInteger` to match `purchase_stock_adjustment_reasons.id`'s real type; and `chk_stock_posting_groups_no_self_reversal` replaced by a three-mechanism equivalent (auto-increment ordering + a narrow `BEFORE INSERT` trigger + application-level construction), since MariaDB unconditionally rejects any CHECK referencing an `AUTO_INCREMENT` column (errno 1901) — approved before implementation continued.

### 3. Migration up/down/fresh results

- **Forward**: all five applied cleanly (`APP_ENV=testing php artisan migrate --force`), confirmed via `SHOW CREATE TABLE`/`information_schema.CHECK_CONSTRAINTS`/`SHOW TRIGGERS` inspection and functional inserts covering every CHECK, both idempotency mechanisms, and the immutability triggers.
- **Rollback**: `migrate:rollback --step=5` succeeded cleanly; confirmed zero orphaned tables, columns, or triggers via direct `Schema`/`SHOW TRIGGERS` inspection.
- **Re-apply**: succeeded cleanly after rollback.
- **Guarded fresh rebuild**: `test-db:rebuild --seed` (with the `mysql` CLI client on `PATH`, as the command's own guard requires) completed successfully end to end, including full demo-data seeding; post-rebuild inspection confirmed all four ledger tables, `bin_tracking_enabled`, all 10 CHECK constraints, and all 5 triggers (4 immutability + 1 self-reversal) present and correct.

### 4. Dependency changes

`composer.json`'s `require` section gained exactly one line: `"brick/math": "^0.17"`. `composer.lock` changed by exactly one line: its `content-hash`. Verified two ways: `git diff` shows only these two single-line changes across both files (no package version entries changed); and the new content-hash was independently recomputed offline using Composer's own `Locker::getContentHash()` class (via the installed `composer.phar`) and matched exactly. `brick/math` remains resolved at `0.17.2` in the lock file, unchanged. No network access was available in this environment for a real `composer update`; the narrow, offline-safe approach used (`composer require --no-update` to edit `composer.json`, then independently verifying the content-hash rather than trusting an unreachable `composer update --lock`) achieved the identical, zero-unrelated-change result.

### 5. Service/API delivered

`App\Services\InventoryPostingService`: `postReceipt()`, `postIssue()`, `postAdjustment(PostingRequest, bool $isIncrease)`, `postTransfer()`, `reverse()`, `reverseTransferGroup()` — six public methods, exactly the approved surface (structurally confirmed via reflection in a dedicated test). `App\Support\Inventory\{PostingRequest,TransferRequest,PostingGroupResult}` — immutable value objects, `BigDecimal`-typed quantities, constructor-level syntax validation. `App\Exceptions\Inventory\{InventoryNotActiveException,PostingConflictException,LedgerMovementImmutableException}` — new; `DuplicatePostingException` does not exist, per the approved corrected contract. `App\Services\InventoryReconciliationService` plus `inventory:reconcile`/`inventory:rebuild-position`/`inventory:inspect-postings` (confirmed registered via `php artisan list inventory`).

### 6. Idempotency behavior

Exact retry (canonical payload matches) returns the existing `StockMovement`/`PostingGroupResult` **normally, no exception** — verified for every `post*()` method, `reverse()`, and `reverseTransferGroup()`, both sequentially and under real multi-process contention (every racing process in the concurrency suite returns successfully, none observes an exception for the exact-retry case). Conflicting retry (any canonical field differs, including the specific "same source line, different `post*()` method" case this design's revision rounds closed) throws `PostingConflictException` naming the differing fields — verified sequentially and under real concurrency (exactly one winner, the rest cleanly report `PostingConflictException`, never a hang or uncaught error).

### 7. Transaction/lock behavior

The fixed global lock order (`inventory_settings` → `product_inventory_settings` → `warehouses` → `warehouse_bins` → `stock_positions` → `stock_bin_positions`) is implemented exactly as designed, with every business-rule check re-verified under its own lock rather than read before the transaction. Deterministic ascending-id lock ordering for transfers/transfer-group reversals is implemented and proven deadlock-free under genuine opposite-direction contention repeated across 5 iterations. The absent-position insert-then-locked-select strategy is implemented and proven under real concurrent first-position races (6 concurrent processes summing correctly to a brand-new position row). `RECOMMENDED_RETRY_ATTEMPTS = 5`, matching the existing `DocumentNumberService`/`WarehouseBinService` precedent.

### 8. Immutability proof

All four layers implemented and verified (10 tests): Eloquent-level rejection of both `->update([...])` and the specific `->attribute = $x; ->save();` gap (found and fixed during implementation — see §9 below); direct-SQL rejection via the database triggers (`QueryException`, distinct SIGNAL messages for update vs. delete); the `LedgerMaintenanceMode` bypass working correctly (real update/delete succeed under it) and reverting afterward (including when the callback itself throws, and including a proof the bypass itself refuses to run against a simulated-unsafe connection).

### 9. Bin-tracking behavior

`WarehouseService::enableBinTracking()`/`disableBinTracking()` and `WarehouseBinService`'s last-active-bin guard implemented exactly as designed: enabling requires at least one active bin; disabling requires zero `stock_bin_positions` rows for that warehouse, unconditionally; deactivating a warehouse's last active bin while tracking is enabled is rejected. 8 sequential tests plus 2 real-concurrency tests (enabling-with-no-bins never succeeds under contention; posting and disabling serialize correctly through the shared warehouse-row lock, with the internal-consistency invariant re-verified afterward).

### 10. Ledger-history/company-deletion protection

`InventorySetting::hasLedgerHistory()` now queries `StockMovement` existence directly (was hardcoded `false`). `CompanyInventoryCleanupService::prepareForDeletion()` confirmed to reject a company with real ledger history even in the one lifecycle state (`disabled`) that previously reached automatic cleanup unconditionally — 5 tests, including cross-company scoping and confirmation the still-valid Phase 1A no-history path is unaffected.

### 11. Reconciliation/repair behavior

The three-pass locked sequence (read-only detect → per-identity lock/recompute/write/reverify → report) implemented exactly as designed for both `stock_positions` and `stock_bin_positions`, plus cross-tier drift detection. Never writes to `stock_movements` (structurally — no code path in `InventoryReconciliationService` can reach that table for writing). 7 sequential tests plus 2 real-concurrency tests (posting-vs-repair against the same identity correctly reflects both effects regardless of lock-acquisition order; unrelated identities never block each other).

### 12. Focused tests

91 sequential tests across seven files — see `test-plan.md`'s implementation-status table for the exact per-file breakdown. All pass.

### 13. Real concurrency tests

12 tests in `tests/Feature/Inventory/StockLedgerConcurrencyTest.php`, backed by 7 new `tests/Support/*_process.php` child scripts, using the exact, already-proven `Symfony\Component\Process` pattern from `DocumentNumberServiceConcurrencyTest`/`WarehouseBinDefaultConcurrencyTest`. All pass. Covers: identical-receipt convergence, conflicting-receipt resolution, first-position races, limited-stock issues under both negative-stock policies, opposite-direction transfer locking (5 iterations), standalone and transfer-group concurrent reversal, bin-tracking-vs-posting serialization, and posting-vs-repair serialization.

### 14. Full suite run twice

**Pass 1**: `465 passed (1227 assertions)`, 0 failures, 0 errors, run via `php artisan test` (the complete repository suite). **Pass 2**: run identically immediately after — **`465 passed (1227 assertions)`, 0 failures, 0 errors** — the two runs are identical. A separate `--filter=Inventory` run independently confirmed exactly 195 inventory tests (92 pre-existing Phase 1A + 103 new Phase 1B), matching the expected sum precisely.

### 15. `git diff --check`

Clean (only pre-existing, unrelated LF/CRLF line-ending advisories on `composer.json`/`composer.lock`, not a diff content issue — exit code 0).

### 16. Exact changed-file list

**Corrected as of the review-gate correction round** — the version of this section written at initial implementation undercounted the new-file total as "36" (it omitted the one file inside `tests/Feature/Inventory/Concerns/` from the headline number even though the directory itself was listed) and predates the 3 files added during the correction round. Recomputed mechanically from `git status --short`, with every directory entry expanded to the real file(s) it represents — no directory-level line stands in for a file below:

```
Modified (6):
 M app/Models/InventorySetting.php
 M app/Models/Warehouse.php
 M app/Services/WarehouseBinService.php
 M app/Services/WarehouseService.php
 M composer.json
 M composer.lock

New application/test files (40 total: 37 from initial implementation + 3 from the review-gate correction round):
?? app/Console/Commands/InspectStockPostings.php
?? app/Console/Commands/RebuildStockPosition.php
?? app/Console/Commands/ReconcileInventory.php
?? app/Exceptions/Inventory/InventoryNotActiveException.php
?? app/Exceptions/Inventory/LedgerMovementImmutableException.php
?? app/Exceptions/Inventory/PostingConflictException.php
?? app/Models/StockBinPosition.php
?? app/Models/StockMovement.php
?? app/Models/StockPosition.php
?? app/Models/StockPostingGroup.php
?? app/Services/InventoryPostingService.php
?? app/Services/InventoryReconciliationService.php
?? app/Support/Inventory/PostingGroupResult.php
?? app/Support/Inventory/PostingRequest.php
?? app/Support/Inventory/TransferRequest.php
?? database/migrations/2026_08_12_090009_add_bin_tracking_enabled_to_warehouses_table.php
?? database/migrations/2026_08_12_090010_create_stock_posting_groups_table.php
?? database/migrations/2026_08_12_090011_create_stock_movements_table.php
?? database/migrations/2026_08_12_090012_create_stock_positions_table.php
?? database/migrations/2026_08_12_090013_create_stock_bin_positions_table.php
?? tests/Feature/Inventory/BinTrackingLifecycleTest.php
?? tests/Feature/Inventory/Concerns/SetsUpPostableCompany.php
?? tests/Feature/Inventory/InventoryPostingServiceTest.php
?? tests/Feature/Inventory/InventoryReconciliationServiceTest.php
?? tests/Feature/Inventory/LedgerHistoryCompanyDeletionTest.php
?? tests/Feature/Inventory/LedgerImmutabilityTest.php
?? tests/Feature/Inventory/LedgerSchemaTest.php
?? tests/Feature/Inventory/PostableCompanyFixtureSmokeTest.php
?? tests/Feature/Inventory/PostingAtomicityFaultInjectionTest.php   <- new, review-gate correction round
?? tests/Feature/Inventory/StockLedgerConcurrencyTest.php
?? tests/Support/LedgerMaintenanceMode.php
?? tests/Support/PostingFaultInjectedException.php                 <- new, review-gate correction round
?? tests/Support/PostingFaultInjector.php                          <- new, review-gate correction round
?? tests/Support/post_issue_process.php
?? tests/Support/post_receipt_process.php
?? tests/Support/post_transfer_process.php
?? tests/Support/reconcile_repair_process.php
?? tests/Support/reverse_movement_process.php
?? tests/Support/reverse_transfer_group_process.php
?? tests/Support/toggle_bin_tracking_process.php
```

Plus `docs/erp/phase-1b/` itself (9 documents, all tracked as untracked since Stage 1, all updated in place with implementation-status notes — 3 of the 9 touched again in the correction round: this file, `test-plan.md`, `migration-plan.md`; none renamed or deleted).

**Total: 6 modified + 40 new application/test files + 9 documentation files = 55 changed paths.**

### 17. Remaining limitations

- The two unresolved risks named in §13/Revision round 2 item 12 remain open by design (operational failed-posting visibility; the closed single-value `group_type` enum) — unchanged by implementation, not newly discovered.
- `test-plan.md`'s own implementation-status note names three narrower coverage gaps honestly rather than silently: independent per-column composite-FK rejection tests for all six of `stock_movements`' FKs (only `product_id`/`warehouse_id`/`reverses_movement_id` tested individually); the `SET FOREIGN_KEY_CHECKS=0` defense-in-depth proof; and a systematic step-by-step sweep of every posting-sequence step. (A gap named at initial implementation is now closed by the review-gate correction round: the literal synthetic fault-injection point between the movement insert and the position update is now directly tested by `PostingAtomicityFaultInjectionTest.php` — see the "Review-gate correction round" section above, which also fixes and tests the separate bin-level negative-stock enforcement gap review found.) None of the remaining gaps were found to affect correctness in practice.
- No production integration exists or was added — exactly as scoped (confirmed in §20 below).
- Phase 1C's own scope (batches, serials, reservations, valuation, GST, opening-balance cutover, legacy-stock conversion) remains entirely untouched, as instructed.

### 18. Read-only `civicdemo` fingerprint, before and after

Identical before and after this entire implementation session:

```
tables=519
companies=1
max_batch=41
manage_inventory_settings permission exists=YES
warehouses.bin_tracking_enabled exists=NO
stock_movements table exists=NO
```

Every interaction with `civicdemo` throughout implementation was a read (`SHOW TABLES`, `SELECT`/`count()`/`max()`/`exists()`, `Schema::hasColumn()`/`hasTable()`). No migration was run against it, no row was written, no schema change was made — every migration, test, and manual verification step in this implementation targeted `civicdemo_test` exclusively.

### 19. Confirmation: no test targeted `civicdemo`

Every new test file uses `Tests\TestCase` (resolving `civicdemo_test` under `phpunit.xml`'s `APP_ENV=testing`); every new `tests/Support/*_process.php` child script checks `getenv('APP_ENV') === 'testing'` as its literal first line before booting the framework, exiting non-zero otherwise, and prints `DatabaseSafetyGuard::resolvedEnvironmentSummary()` to stderr before any write — the same pattern already proven throughout this codebase's existing concurrency tests. `LedgerSchemaTest::test_database_safety_guard_rejects_the_raw_non_testing_connection` is a permanent regression test of the guard itself.

### 20. Confirmation: no existing ERP document flow was integrated

`grep -rn "InventoryPostingService" app/Http/Controllers app/Observers` returns nothing. No controller, observer, or scheduled job references `InventoryPostingService`, `InventoryReconciliationService`, or any Phase 1B model — confirmed by direct search, not merely asserted. The service remains callable only from tests and explicit internal tooling (the three artisan commands, none of which post to the ledger), exactly as scoped.

### 21. Confirmation: no commit, push, merge, or PR

No `git commit`, `git push`, `git merge`, or PR-creation command was run at any point during implementation. `git status --short` (§16) shows only working-tree changes — every one of them uncommitted.

---

**Stopping here, at the mandated implementation review gate, with everything uncommitted.** Awaiting review before any further action (commit, Phase 1C, or otherwise).

---

**Revision round 3 (superseded by the Implementation Report above for everything implementation-related; preserved below as the design-approval record)**: two further real defects survived round 2's own review — a genuine internal contradiction in the exact-retry contract (one section said "returns the result," the exception catalogue said "throws to carry the result"), and a bin-tracking-authority design that documented its own unlocked race as an "accepted residual" rather than closing it. Both are corrected below, plus four minor documentation inconsistencies. **Still documentation only** — this correction round wrote no migration, model, service, or test either. Round 2's own seven corrections (immediately below) remain valid and unchanged except where round 3 explicitly supersedes them (the exact-retry exception mechanics, and the bin-tracked-determination approach named in round 2's item 4/§5a).

## Revision round 3 — the twelve required items

### 1. Corrected exact-retry API semantics

**The contradiction**: round 2's own documents said two incompatible things about the same event. `posting-service-proposal.md`'s posting-sequence description said an exact retry "returns the existing row," while its exception catalogue had `DuplicatePostingException` *thrown* to carry that same row back to the caller — forcing every caller to wrap a successful, idempotent retry in a `try`/`catch` just to get its own result. **`DuplicatePostingException` is removed from the public service contract entirely.** The one surviving rule: an exact retry (canonical payload matches) **returns the existing `StockMovement`/`PostingGroupResult` normally**, indistinguishable in shape from a first-time success; a conflicting retry (canonical payload differs) throws `PostingConflictException`, the only externally-visible outcome a source-identity collision can produce. The underlying unique-constraint collision that makes this determination possible is an internal control-flow event handled entirely inside Step C of the posting sequence — never surfaced to the caller for the exact-retry case. Full detail: `posting-service-proposal.md`'s "New exception classes" and "Exact retry vs. conflicting retry" sections (both rewritten). Every sequential and concurrent retry test in `test-plan.md` §7/§7a/§8/§14/§14c is rewritten to assert a normal successful return (same `id`) for every exact-retry process, with `PostingConflictException` reserved strictly for genuine conflicting losers — including a new negative-assertion test (§7) that no exact-retry test anywhere in the suite obtains its result via a `catch` block, guarding against this exact regression recurring silently.

### 2. Final warehouse bin-tracking authority

**The problem**: "warehouse is bin-tracked" was derived from `WarehouseBin::where('warehouse_id', ...)->where('status', 'active')->exists()`, explicitly left unlocked, and documented as an "accepted residual" race — acceptable framing for a genuinely unavoidable trade-off, not for a race that can be closed outright, which this one could be. Four concrete failure modes named in review (deactivation racing posting, last-bin deactivation silently flipping the warehouse's status, first-bin insertion changing requirements mid-transaction, REPEATABLE READ not serializing administrative changes) are all closed by the same fix, not four separate patches.

**The fix**: a new, explicit, stored, lockable column — `warehouses.bin_tracking_enabled BOOLEAN NOT NULL DEFAULT false` — replaces the derived existence query outright. The posting service reads it directly off the `warehouses` row already locked at Step B item 3 of its own fixed lock order; no new lock, no new staleness window, because it is now the same single-row fact every other warehouse-level check in that step already relies on. This reconciles cleanly with the earlier architectural decision that bin requirement is "an explicit warehouse-level binary setting" — that decision always described a setting; this correction is the first draft where it actually is one, in schema, not merely in prose. Full detail: `posting-service-proposal.md`'s rewritten "Bin requirement" section; `ledger-schema-proposal.md`'s new "0. `warehouses` (altered)" table entry.

### 3. Lifecycle rules for enabling/disabling tracking

Two new transactional methods on the existing `App\Services\WarehouseService` (not a new service): `enableBinTracking(int $companyId, int $warehouseId): Warehouse` and `disableBinTracking(int $companyId, int $warehouseId): Warehouse`. Both lock the `warehouses` row first, at the same position in the global lock order posting itself uses. **Enabling** requires at least one `active` bin (checked under the same lock) — rejected otherwise, so the flag can never be set `true` for a warehouse with zero eligible bins. **Disabling** requires zero `stock_bin_positions` rows for that warehouse — the precise, checkable definition of "no ledger/bin-position history exists" adopted for this rule: a `stock_bin_positions` row is created only on a warehouse's first-ever bin-attributed posting, so its absence is exactly "never posted," and its presence is unconditionally disqualifying, with no override designed in this phase (there is no mechanism yet for auditing or migrating history out from under a disabled flag). **Bin-side guard**: `WarehouseBinService` rejects deactivating or deleting a warehouse's **last** active bin while `bin_tracking_enabled = true`, under the same warehouse-then-bin lock ordering. Full detail and the exact rule statement: `posting-service-proposal.md`'s "Lifecycle: enabling and disabling `bin_tracking_enabled`". Tests: `test-plan.md` §5b (new — sequential lifecycle rules plus all six real-concurrency scenarios named in this revision's instruction: posting vs. toggling, posting vs. deactivating the relevant bin, enabling with no active bin, disabling after history, last-bin deactivation while enabled, and existing-warehouse behavior post-migration).

### 4. Updated lock order

Unchanged in its six-level structure (`inventory_settings` → `product_inventory_settings` → `warehouses` → `warehouse_bins` → `stock_positions` → `stock_bin_positions`) but now **fully authoritative at every level** — the one previously-accepted exception (bin-tracked determination, an unlocked derived query) is gone. `bin_tracking_enabled` is read from the `warehouses` row at the exact point that row is already locked (item 3); nothing in Step B is read unlocked anymore. Administrative services (`WarehouseService::enableBinTracking()`/`disableBinTracking()`, `WarehouseBinService`'s bin-status changes) lock in the identical relative order — warehouse before bin — so configuration changes and posting are always mutually serialized through ordinary InnoDB row-lock contention, never a separate coordination mechanism. Full detail: `posting-service-proposal.md`'s rewritten Step B validation bullets.

### 5. Updated migration order and filenames

**Five migrations now, not four** — a new first migration is required because the ledger tables' own design (and the posting service's Step B) depend on `bin_tracking_enabled` already existing:

| # | Filename | Change |
|---|---|---|
| 1 | `2026_08_12_090009_add_bin_tracking_enabled_to_warehouses_table.php` | **New.** Alters `warehouses`: adds `bin_tracking_enabled BOOLEAN NOT NULL DEFAULT false` |
| 2 | `2026_08_12_090010_create_stock_posting_groups_table.php` | Renumbered from `090009`, design unchanged |
| 3 | `2026_08_12_090011_create_stock_movements_table.php` | Renumbered from `090010`, design unchanged |
| 4 | `2026_08_12_090012_create_stock_positions_table.php` | Renumbered from `090011`, design unchanged |
| 5 | `2026_08_12_090013_create_stock_bin_positions_table.php` | Renumbered from `090012`; gains a new supporting `INDEX(company_id, warehouse_id)` for `disableBinTracking()`'s history check |

Migration 1 is the only one of the five that alters a pre-existing table (guarded by a `Schema::hasColumn()` precondition, matching Phase 1A's own guarded-`ALTER TABLE` convention); migrations 2–5 remain purely additive `Schema::create()` operations, unredesigned. Full detail: `migration-plan.md` (rewritten migration table, rollback order, and MariaDB compatibility notes).

### 6. Updated schema changes

Net new column vs. round 2: `warehouses.bin_tracking_enabled`. Net new index vs. round 2: `stock_bin_positions.INDEX(company_id, warehouse_id)`. No column proposed in round 2 is removed or retyped by round 3 — `posting_leg`, the CHECK matrix, `reverses_posting_group_id`, and every other round-2 schema decision stand unchanged **as of round 3's own design correction; the CHECK matrix's `stock_posting_groups` entry was subsequently found infeasible during implementation and replaced — see Implementation Report §2 and round 2 item 8's implementation note above**. Full detail: `ledger-schema-proposal.md`'s new table-0 entry and `stock_bin_positions`' updated index list.

### 7. Updated test matrix

New: `test-plan.md` §5b (bin-tracking authority — lifecycle and concurrency, replacing the "accepted residual" language with real tests). Rewritten: §1 (five migrations, not four, plus the new guard test), §7/§7a/§8/§14/§14c (every exact-retry assertion now checks a normal successful return, never a caught exception), §19 (updated concurrency-section summary to include §5b). No section from round 2 is removed.

### 8. Remaining risks

Unchanged from round 2's own final list (§13 below) — **failed/conflicting-posting operational visibility** (still open, depends on future integration) and **`stock_posting_groups.group_type`'s single legal value** (correctly described as closed, not open, since round 2). Round 3 introduces no new open risk: both corrections in this round (exact-retry contract, bin-tracking authority) are resolved outright, not deferred.

### 9. Exact changed-file list

Same nine files as every previous round — zero new files, zero deleted files. Files touched by round 3: `posting-service-proposal.md` (the largest edit — exception catalogue, Step B, Step C, Step G, the retry rule, the entire "Bin requirement" section, both reversal-method idempotency descriptions, the six-vs-five-method count fix), `ledger-schema-proposal.md` (new `warehouses` table-0 entry, new `stock_bin_positions` index), `migration-plan.md` (five-migration table, rollback order), `current-foundation-audit.md` (new round-3 corrected-assumptions bullets), `test-plan.md` (§5b new, §1/§7/§7a/§8/§14/§14c/§19 rewritten), `operations-plan.md` (one exception-list wording fix), `review-gate-report.md` (this section plus §13 cross-references), `README.md` (pointer update). `immutability-design.md` is untouched by round 3 — nothing in this round's two corrections changes anything about trigger design or the maintenance-mode bypass.

### 10. Confirmation: only the nine Phase 1B documents changed

Confirmed below (§16, re-verified fresh for round 3).

### 11. Read-only, unchanged `civicdemo` fingerprint

Confirmed below (§17, re-verified fresh for round 3) — identical to every prior check in this engagement.

### 12. Confirmation: no code, migrations, Composer edits, commit, push, merge, or PR

Confirmed below (§18, re-verified fresh for round 3). **Stopping again for final review, exactly as instructed.**

---

## Revision round 2 — the sixteen required items

### 1. Exact-retry/conflict semantics (mechanism superseded by round 3 item 1 above — the outcome described below is still correct, the *exception* framing is not)

Two outcomes for a second call sharing a source identity, decided by comparing a fixed canonical payload against the row(s) the first call produced: **exact retry** (every canonical field matches) **now returns the existing row directly, normally — round 3 removed the `DuplicatePostingException` this paragraph originally described**, after that framing was found to contradict this same document's other descriptions of an exact retry as a plain return; **conflicting retry** (any canonical field differs) writes nothing and throws `PostingConflictException`, carrying the existing row plus the names of the fields that differed — this half was correct in round 2 and is unchanged. Canonical payload = company, `posting_leg`, `movement_type`, product, warehouse, bin, unit, the *signed* quantity, reason, business date (`occurred_at`), and the source-identity tuple itself; for a transfer, both legs' full endpoint pair is compared together at the **group** level, not per leg (a per-leg-only comparison would miss a changed destination). Decided and documented: `posted_at` never participates (stated outright, per instruction); `posted_by` (actor) and `note` also never participate — a retry is the same economic fact regardless of which process/actor performed it, and free-text notes were never meant to be economically distinguishing. The service handles the unique-constraint race by catching the `QueryException` (which, in MySQL/MariaDB, does not poison the surrounding transaction), re-selecting the winning row under lock, and only then comparing — so the comparison is always against the actually-committed winner, never a pre-commit read. Full detail, including the field-by-field table: `posting-service-proposal.md` §"Exact retry vs. conflicting retry". Tests: `test-plan.md` §7 (sequential, both outcomes, including the specific "receipt-then-issue-on-the-same-line" case named in the instruction) and §7a (the same two outcomes under genuine multi-process contention).

### 2. Corrected source/leg identity

New column `stock_movements.posting_leg ENUM('single','outbound','inbound','reversal')`, service-computed, never caller-supplied. `single` covers `receipt`/`issue`/`adjustment` uniformly — the fix itself: a source line's uniqueness is no longer keyed on `movement_type`, so retrying the same line with a *different* `post*()` method (e.g. `postIssue()` after `postReceipt()`) now collides instead of silently creating a second, unrelated effect. `outbound`/`inbound` distinguish a transfer's two legs; `reversal` covers both a standalone reversal and either compensating leg of a transfer-group reversal. `source_posting_identity` (the generated `STORED` uniqueness column) is now keyed on `posting_leg`, not `movement_type`. No UUID column introduced: synthetic/manual callers (every caller in Phase 1B, since no document is integrated) supply a stable, caller-tracked integer `source_document_id`/`source_line_id` — never a random or timestamp-derived value, which would defeat idempotency by construction. A future phase needing a genuinely non-integer external identifier must add its own additively-typed column (e.g. `CHAR(36)`) at that time, not force a token into `BIGINT UNSIGNED` now. Full detail: `ledger-schema-proposal.md` §"Corrected source identity". Tests: `test-plan.md` §7 (the specific closed-hole test), §8 (database-level proof the generated column keys on `posting_leg`).

### 3. Atomic transfer reversal

`reverse(StockMovement $original, string $reason)` now refuses outright — before any transaction opens — anything with a non-null `posting_group_id`, naming `reverseTransferGroup()` as the required alternative. New method `reverseTransferGroup(StockPostingGroup $original, string $reason): PostingGroupResult` is the **only** path that can reverse a transfer: it locks both original legs' position rows in the same fixed ascending order used for the original transfer, creates a new `stock_posting_groups` row (`reverses_posting_group_id` pointing at the original) and two new compensating `stock_movements` rows (each individually linked via its own `reverses_movement_id`) in one transaction — both legs commit together or neither does. New schema relationship: `stock_posting_groups.reverses_posting_group_id`, self-referential, composite-FK, `UNIQUE(company_id, reverses_posting_group_id)` — an explicit, queryable column, not an inferred relationship. Exact retry of a group reversal returns the existing reversal group; concurrent attempts against the same original group are proven (real multi-process) to produce exactly one reversal group. Full detail: `posting-service-proposal.md` §"Reversal — split into `reverse()` ... and `reverseTransferGroup()`". Tests: `test-plan.md` §14 (updated), §14a–§14c (new: group atomicity, structural proof no method can reverse a single leg, concurrent group reversal).

### 4. Locked transactional validation

Only pure syntax/value-object validation (required fields present, quantity is a positive non-zero magnitude, `reasonId` present iff `postAdjustment()`) happens before `DB::transaction()` opens. Everything that depends on another row's *current* state is re-checked under lock, inside the transaction, in a newly fixed global lock order: `inventory_settings` → `product_inventory_settings` → `warehouses` → `warehouse_bins` → `stock_positions` → `stock_bin_positions`. Lifecycle state, canonical unit, warehouse active state, and bin active-state-plus-ownership are all re-verified against the row actually locked, not a value read earlier and trusted. Absent-position concurrency (the case `firstOrCreate()` cannot lock, since there's no row yet) is resolved as: attempt a plain `INSERT`; on a duplicate-key collision, fall through to a real, blocking `SELECT ... FOR UPDATE` against the now-guaranteed-to-exist row — never a lost update, never a duplicate row, never a manual-retry loop. Full detail: `posting-service-proposal.md` §"The posting sequence" (Steps A/B) and §"Absent-position concurrency". Tests: `test-plan.md` §5a (new: staleness closed, lock order deadlock-free under real contention) and §9a (new: real concurrent first-position creation).

### 5. First-position concurrency strategy

See item 4 directly above — the insert-then-fall-through-to-locked-select pattern is the strategy, applied identically to `stock_positions` and `stock_bin_positions`. Tested under genuine multi-process concurrency in `test-plan.md` §9a, including a timing-based proof that the losing process genuinely blocks on `SELECT ... FOR UPDATE` rather than busy-retrying.

### 6. Corrected Brick Math constraint

**This document's original `^0.11` recommendation was wrong** — under Composer's pre-1.0 caret semantics, `^0.11` means `>=0.11.0 <0.12.0` and does not cover the already-resolved `0.17.2`. Verified directly (not assumed) against `composer.lock`: `brick/math` is pinned at `0.17.2`, itself requiring `"php": "^8.2"`, matching root `composer.json`'s own `"php": "^8.2"` exactly; every existing transitive requirer already in the lock file accepts `^0.17`. **Corrected recommendation: `"brick/math": "^0.17"`** (`>=0.17.0 <0.18.0`), which covers the resolved version exactly and introduces no resolution conflict. `composer.json`/`composer.lock` remain untouched — this is a recommendation for implementation time, under approval, not applied here. Also removed, per instruction: the phrase "unit-cost-shaped fields" from `posting-service-proposal.md`'s value-object description — there is no cost/valuation field anywhere in this phase's request or result objects, matching the ledger schema's own exclusion. Full detail: `migration-plan.md` §"Corrected root requirement: `^0.17`, not `^0.11`".

### 7. Corrected migration/generated-column wording

`migration-plan.md` previously stated generated `STORED` columns were "not used" in Phase 1B's four tables, in the same document that separately described `stock_movements.source_posting_identity` — a generated `STORED` column. Corrected to state plainly that it is used, once, reusing the pattern already proven by Phase 1A's `warehouse_bins` generated columns. `stock_posting_groups.group_type ENUM('transfer')` was described as "left open for a future value" — corrected to state it is a **closed**, single-value enum today; extending it later requires a real `ALTER TABLE ... MODIFY COLUMN` migration like any other enum change, and this design does not claim otherwise. Both corrections applied in `ledger-schema-proposal.md` and `migration-plan.md`, and reflected in this report's own §13 below (the risk that previously described the enum as "left open" now describes it accurately).

### 8. Database CHECK matrix

Ten new named `CHECK` constraints on `stock_movements` (quantity non-zero; receipt-positive/issue-negative sign rules; reversal-requires-target both directions; `movement_type`/`posting_leg` agreement; transfer-requires-leg/transfer-requires-group; single-leg-forbids-group/single-leg-requires-single-type; adjustment-requires-reason both directions) plus one on `stock_posting_groups` (no self-reversal) — all same-row, deterministic, subquery-free, matching the exact requirement MariaDB 10.4 already enforces live for Phase 1A's `product_inventory_settings`. Rules that genuinely cannot be expressed as a same-row `CHECK` (transfer-leg-pairing, canonical-unit match, warehouse/bin active state, lifecycle state, negative-stock policy resolution, cross-table position-sum agreement, exact-retry payload comparison) are named explicitly, each with its actual enforcement mechanism (the posting service, under lock) and the test section that proves it — not silently left unstated. Full matrix and the "cannot be a CHECK" table: `ledger-schema-proposal.md` §"Database CHECK constraint matrix". Tests: `test-plan.md` §2a (new).

> **Implementation note (post-round-3 correction — see Implementation Report §2 above and this document's own §2)**: this paragraph is the round-2 design *ask*, preserved as written. During implementation, the one `stock_posting_groups` CHECK proposed here (`chk_stock_posting_groups_no_self_reversal`) proved impossible to create on MariaDB 10.4 at all — MariaDB unconditionally rejects any CHECK expression that references an `AUTO_INCREMENT` column (errno 1901), and `id` is such a column. **The actually-implemented, actually-current schema has ten `CHECK` constraints total — all ten on `stock_movements`, exactly as described above — and zero on `stock_posting_groups`.** The self-reversal rule itself is still fully enforced, by three other mechanisms instead of a CHECK: the self-referential FK (a service-generated, auto-increment-assigned `reverses_posting_group_id` can only ever name an already-existing, and therefore different, row), a narrowly-scoped `trg_stock_posting_groups_no_self_reversal` `BEFORE INSERT` trigger (rejects a raw explicit-id self-reference), and the application service's own construction (`InventoryPostingService` never supplies an explicit `id` when creating a `StockPostingGroup`). This was surfaced and approved before implementation continued; full detail and the corrected "cannot be a CHECK" table: `ledger-schema-proposal.md`; tests proving all three mechanisms: `test-plan.md` §2a and `tests/Feature/Inventory/LedgerSchemaTest.php`'s three self-reversal tests.

### 9. Safe projection-repair locking

`inventory:reconcile --fix` is now three distinct passes: (1) read-only drift detection, exactly as before, producing a list of identities — never a value to write; (2) per identity, its own transaction: lock the exact `stock_positions`/`stock_bin_positions` row via the same `lockForUpdate()` the posting service itself uses (this is the entire serialization mechanism against concurrent postings — no new locking primitive), recompute `SUM(stock_movements.quantity)` fresh under that lock (never reusing pass 1's now-possibly-stale number), write it, then reverify by recomputing a second time before commit, rolling back instead of committing if the two disagree; (3) per-identity outcome reporting. `inventory:rebuild-position` uses the identical lock→recompute→write→reverify sequence, narrowed to one named identity. Ledger history is untouched by construction — repair has no code path that can reach `stock_movements`. Full detail: `operations-plan.md` §1 (rewritten) and §2 (updated). Tests: `test-plan.md` §16 (rewritten) and §16a (new: real concurrent posting-vs-repair serialization proof, and proof unrelated identities don't block each other).

### 10. Revised schema columns and service interface

Net column changes vs. the original Stage 1 submission: `stock_movements` gains `posting_leg` and ten `CHECK` constraints; `stock_posting_groups` gains `reverses_posting_group_id` (+ `UNIQUE`, + one `CHECK` as proposed here — **implemented as zero `CHECK` constraints plus the FK/trigger/application-construction replacement described in item 8's implementation note above**); `source_posting_identity`'s generated expression now keys on `posting_leg`. Net service-interface changes: `postAdjustment()`'s `bool $isIncrease` parameter now shown correctly in the interface's own code block (a documentation-only inconsistency in the original draft, fixed); `reverse()` narrowed to non-grouped movements only; new `reverseTransferGroup()`; new `PostingConflictException`. The posting sequence is restructured from 9 numbered steps into Steps A–H specifically to make "before the transaction" vs. "inside the transaction, under lock" a structural distinction in the document itself, not just prose. Full detail in the two proposal documents directly.

### 11. Revised test matrix

Test count grows from 20 sections to 20 sections plus 8 lettered additions (§2a, §5a, §7a, §9a, §14a, §14b, §14c, §16a) — deliberately not renumbered, so no other document's existing section reference goes stale. §7 and §8 are substantially rewritten in place (exact-retry/conflict replaces the old, thinner "idempotent retries" framing); §14 gains the group-linked-reversal rejection case; §16 is rewritten for the locked repair sequence; §19's real-concurrency summary is updated to list every new concurrent section. Full detail: `test-plan.md`.

### 12. Remaining risks that can wait for integration

Only two of the original four unresolved risks survive this round, because two are now resolved outright by this round's own corrections (idempotent-retry ambiguity is now fully specified — item 1 above; partial transfer-leg reversal is now structurally prevented — item 3 above):

- **Failed/conflicting-posting operational visibility** (`operations-plan.md` §4) — still genuinely open; depends on whichever future phase integrates a real document caller, exactly as before.
- **`stock_posting_groups.group_type`'s single legal value** — no longer described as "left open" (see item 7 above); the residual, honest risk is only that a second value, if one is ever needed, requires a real migration — not a design gap, just an acknowledged future cost, unchanged in substance from before, corrected only in how it's described.

### 13. Exact changed-file list

Zero new files, zero deleted files, nine files modified (every file this Stage 1 package contains — see the confirmation below for the exact list, matching §15).

### 14. Confirmation: only documentation changed

Confirmed below, re-verified fresh for this revision (§16, updated).

### 15. Read-only `civicdemo` fingerprint

Confirmed below, re-verified fresh for this revision (§17, updated) — identical to every prior check in this engagement.

### 16. Confirmation: no commit, push, merge, PR, or implementation

Confirmed below (§18, updated). Nothing beyond the nine documentation files in `docs/erp/phase-1b/` was touched by this revision round. **Stopping again for review, exactly as instructed — no Phase 1B migration, model, service, command, or test has been written.**

---

## Stage 1 initial submission (preserved below, with sections updated in place where this revision changed them)

## 1. Prerequisite results

All 10 verified, all pass:

1. **Directory**: `D:\xampp\htdocs\civicdemo` — confirmed (`pwd`).
2. **Branch**: `feature/erp-phase-1b-stock-ledger` — confirmed (`git branch --show-current`).
3. **Working tree / staging area clean** at start — confirmed (`git status` → "nothing to commit, working tree clean") before any file in this audit was written.
4. **Local `main` contains PR #5's merge commit `579536e3828cf6685e96caa9a1c9561bfbe8309a`** — confirmed both by `git log origin/main`/`git log main` showing it as the current HEAD of `main`, and by `git merge-base --is-ancestor 579536e... main` returning true.
5. **Phase 1A hotfix migration exists**: `database/migrations/2026_08_12_090008_provision_inventory_settings_permission.php` — confirmed present (11,394 bytes).
6. **No changes to `.claude/settings.local.json`, `.env`, `.env.testing`, Composer files, or unrelated files** — confirmed via `git diff --stat` against each (all empty) and `git status --short` (both untracked `.env*` files, as expected/gitignored).
7. **`.env.testing` resolves strictly to `civicdemo_test`** — confirmed both by reading the file directly (`DB_DATABASE=civicdemo_test`) and by `APP_ENV=testing php artisan config:show database.connections.mysql.database` returning `civicdemo_test`, contrasted with the same command with no override returning `civicdemo`.
8. **`DatabaseSafetyGuard` rejects destructive operations against `civicdemo`** — confirmed by directly invoking `DatabaseSafetyGuard::ensureSafeToDestroy()` under the current (non-testing) environment and observing it throw `UnsafeTestDatabaseException` with six independent, correct rejection reasons (raw `APP_ENV` not `testing`; resolved app environment not `testing`; database name is the real dev database; database name doesn't end in `_test`; database name matches `.env`'s own `DB_DATABASE`; resolved database doesn't match `.env.testing`'s).
9. **Read-only `civicdemo` verification** — confirmed: all four Phase 1A tables (`warehouses`, `warehouse_bins`, `inventory_settings`, `product_inventory_settings`) exist; the permission-provisioning migration (`2026_08_12_090008...`) is recorded as applied at batch 41; the `manage_inventory_settings` permission row exists (id 549) and is granted at `PermissionType::ALL` to company 1's `admin` role **and** to admin user `admin@example.com` individually. This confirms the hotfix's documented deployment steps were carried out for real between sessions.
10. **No modification to `civicdemo`** — every query against it during this audit was a `SELECT`/`Schema::hasTable()` read; nothing in this Stage 1 audit or its resulting documentation performed or will perform a write against it. All prerequisite verification and every claim in this report were produced by targeting `civicdemo_test` (or, for the handful of read-only `civicdemo` checks above, explicit `SELECT`s only).

## 2. Verified current foundation

Full detail in `current-foundation-audit.md`. Summary: Phase 1A's four tables (`warehouses`, `warehouse_bins`, `inventory_settings`, `product_inventory_settings`) and their models/services (`WarehouseService`, `WarehouseBinService`, `InventorySettingsLifecycleService`, `CompanyInventoryCleanupService`) were re-verified column-by-column and method-by-method against live source, not assumed from prior documentation. Every parent table Phase 1B's new composite FKs will target (`products`, `warehouses`, `unit_types`, `purchase_stock_adjustment_reasons`) already carries the required `UNIQUE(company_id, id)` index. `InventorySetting::hasLedgerHistory()` is a hardcoded `false` stub — a concrete Phase 1B wiring obligation, not yet acted on. `InventorySettingsLifecycleService::checkActivationGates()`'s sixth gate is hardcoded to always fail, so no company can reach `lifecycle_state = 'active'` through the real activation flow yet — Phase 1B's own tests must set this state directly via fixtures. `App\Services\DocumentNumberService`'s row-locked, no-internal-retry-loop, `RECOMMENDED_RETRY_ATTEMPTS = 5` pattern (already reused by `WarehouseService`/`WarehouseBinService` after a real, fixed deadlock) is the confirmed precedent `InventoryPostingService` follows.

Existing stock-quantity handling in the legacy application (outside Phase 1) is fragmented across at least five uncoordinated write paths and four disagreeing "current stock" formulas, with two confirmed live bugs (`InvoiceController::update()`'s stray-variable guard, `PurchaseOrderObserver::updated()`'s non-idempotent re-increment). No structural naming/schema conflict exists between this and Phase 1B's new tables; the coexistence risk is behavioral (two independently-writable stock concepts after this phase ships) and is explicitly accepted as this phase's intended state, not something this phase resolves.

## 3. Corrected design assumptions

Against the three earlier Phase 1 design documents (`proposed-architecture.md`, `proposed-schema.md`, `posting-service-design.md`), all Revision 3, all self-described as "design only, not yet implemented" for everything Phase 1B-scoped:

- **Movement-type enum simplified** from an 8-value proposal (`purchase_receipt`, `sales_issue`, `adjustment_increase`, `adjustment_decrease`, `transfer_in`, `transfer_out`, `opening_balance`, `reversal`) to exactly the five types this phase's own instruction names (`receipt`, `issue`, `adjustment`, `transfer`, `reversal`). Direction is fully carried by the sign of `quantity`; transfer legs are fully distinguished by `posting_group_id` + `warehouse_id` + sign. `opening_balance` is excluded entirely — it belongs to Phase 1C.
- **`postOpeningBalance()` removed from the Phase 1B service surface.** This phase's instruction lists only receipt/issue/adjustment/transfer/reversal; opening-balance posting is inseparable from Phase 1C's cutover workflow.
- **Quantity precision corrected** from the earlier documents' `DECIMAL(18,4)` to this instruction's explicit `DECIMAL(15,4)`.
- **No `unit_cost`/`value_delta` columns on `stock_movements`** in this phase — valuation is explicitly out of scope; these can be added additively when a future phase actually implements valuation, rather than sitting unused now.
- **`reversal_target_key` generated column dropped** — a plain `UNIQUE(company_id, reverses_movement_id)` on the real (non-generated) column already gives the same "at most one reversal per movement, unlimited non-reversal rows" guarantee via MariaDB's multi-NULL tolerance, without the indirection.
- **Source-identity fields made mandatory, never nullable** (`source_document_type`/`source_document_id`/`source_line_type`/`source_line_id`) — the earlier design allowed these to be null, which would let the `source_posting_identity` generated column collide across every unrelated manual/no-document posting (exactly the kind of caller this phase's tests and internal tooling actually are). A caller with no real document now supplies a stable synthetic identifier instead.
- **No literal trigger SQL existed anywhere before this report** — the prior documents described the intended trigger *behavior* in prose only. `immutability-design.md` is the first place the actual DDL (`SIGNAL SQLSTATE '45000'`, the `@stock_movements_maintenance_mode` session-variable bypass) is written out.
- **Migration ordering was explicitly undecided** in `proposed-schema.md` ("not proposed for creation in this slice"). `migration-plan.md` in this package is the first place a concrete, FK-dependency-ordered filename sequence is fixed.
- No claim in any of the three documents was found to be **factually wrong** against current code — Phase 1A was implemented faithfully to its own design, independently re-verified rather than trusted from the documents' own "implemented and verified" banner.

**Revision round 2 note**: unlike the corrections above (which are against the *earlier*, pre-Stage-1 design documents), revision round 2's seven corrections are against **this Stage 1 package's own first-draft proposals** — see `current-foundation-audit.md`'s own new "Corrected assumptions from this document's own first draft" section for the equivalent list, and "Revision round 2 — the sixteen required items" above for full detail.

## 4. Exact table and constraint proposal (updated for revision round 2 — see items 2, 7, 8; extended in round 3 — see round 3 items 2, 5, 6)

**Round 3 addition**: a fifth schema change, this time to an *existing* Phase 1A table — `warehouses.bin_tracking_enabled` (`BOOLEAN NOT NULL DEFAULT false`), replacing the unlocked derived-existence query that previously answered "is this warehouse bin-tracked." `stock_bin_positions` also gains a new supporting `INDEX(company_id, warehouse_id)`. Neither changes anything about the four ledger tables' own column/constraint design described below, which is otherwise unchanged from round 2.

Full detail in `ledger-schema-proposal.md`. Four tables: `stock_posting_groups` (transfer grouping header, immutable, **now with a self-referential `reverses_posting_group_id`**), `stock_movements` (the ledger — 19 columns including the new `posting_leg`, 5 unique/composite constraints beyond its primary key, 7 composite/RESTRICT foreign keys, **10 new named `CHECK` constraints**, no `updated_at`/`deleted_at` by design), `stock_positions` (warehouse-level mutable projection, `UNIQUE(company_id, product_id, warehouse_id)`), `stock_bin_positions` (bin-level mutable projection, `bin_id` deliberately `NOT NULL`, `UNIQUE(company_id, product_id, warehouse_id, bin_id)`, split from `stock_positions` specifically to avoid a nullable-bin-in-unique-key ambiguity). Idempotency backed by two independent database-enforced mechanisms (`posting_key` + the generated `source_posting_identity` column, **now keyed on `posting_leg` rather than `movement_type`**). No batch, serial, or reservation table proposed or created.

## 5. Service interface (updated for revision round 2 — see items 1, 3 — and round 3 — see round 3 items 1–3)

Full detail in `posting-service-proposal.md`. `App\Services\InventoryPostingService`: four `post*()` methods (`postReceipt()`, `postIssue()`, `postAdjustment(PostingRequest $request, bool $isIncrease)`, `postTransfer()`) plus two reversal methods (`reverse()`, **now refuses any group-linked movement**, and `reverseTransferGroup()`, the only path that can reverse a transfer) — six public methods total, matching this phase's instruction's five *movement types* (the method count and the movement-type count are not the same number, corrected in round 3 item 4). `PostingRequest`/`TransferRequest`/`PostingGroupResult` are plain immutable value objects; every quantity field is `Brick\Math\BigDecimal` (no cost/valuation field exists anywhere in these objects, corrected wording — see item 6). **Two** exception classes (`InventoryNotActiveException`, `PostingConflictException`) plus reuse of Phase 1A's existing `InventoryValidationException` for ordinary business-rule rejections — `DuplicatePostingException` was proposed in round 2 and removed in round 3 (round 3 item 1) once it was found to contradict this same document's "returns the existing row" framing of an exact retry. Not integrated with any controller or observer — callable only by tests and explicit internal tooling in this phase.

## 6. Transaction and locking design (substantially revised for revision round 2 — see item 4; tightened further in round 3 — see round 3 item 4)

Posting sequence restructured into Steps A–H (full detail in `posting-service-proposal.md`) specifically to make the correction structural, not just prose: **Step A** is the only work performed before any transaction opens, and is limited to pure syntax/value-object validation with no database access at all. **Step B** opens the transaction and acquires a fixed six-level global lock order (`inventory_settings` → `product_inventory_settings` → `warehouses` → `warehouse_bins` → `stock_positions` → `stock_bin_positions`), re-validating every piece of authoritative business state — lifecycle, canonical unit, warehouse/bin active state and ownership, and (**round 3**) `bin_tracking_enabled` itself, now read from the same locked `warehouses` row rather than a separate unlocked existence query — under the lock actually held, not a value read earlier. **As of round 3, every check in Step B is genuinely locked; round 2 had left one exception (bin-tracked determination) explicitly unlocked and called it an accepted residual — that residual is gone, not just re-described.** Deterministic multi-row ordering (`(warehouse_id, product_id)` ascending, fixed regardless of logical source/destination — the direct precedent being the exact deadlock class already found and fixed in `WarehouseBinService::setDefaultFlag()` during Phase 1A) applies consistently across every level of the hierarchy, not just position rows, and now extends to the administrative services (`WarehouseService::enableBinTracking()`/`disableBinTracking()`, `WarehouseBinService`'s bin-status guard) that must serialize against it. **Step C** resolves idempotency via the exact-retry/conflicting-retry rule (round 2 item 1, corrected in round 3 item 1 to return normally rather than throw for the exact-retry case). **Steps D–E** insert and update, including the new absent-position insert-then-locked-select strategy (round 2 item 5). **Step F** is the negative-stock check against the already-locked row. **Step G** is the `DB::transaction($closure, RECOMMENDED_RETRY_ATTEMPTS)` boundary, `RECOMMENDED_RETRY_ATTEMPTS = 5` unchanged (the same constant value already proven and reused three times in this codebase). **Step H** is after-commit side effects only (none defined yet, since nothing is integrated).

## 7. Immutability enforcement

Full detail in `immutability-design.md`. Four independent layers: Eloquent `update()`/`delete()` overrides throwing `LedgerMovementImmutableException`; no mutating method exists anywhere on the posting service's public surface; `BEFORE UPDATE`/`BEFORE DELETE` database triggers (literal SQL provided) that unconditionally `SIGNAL SQLSTATE '45000'` unless a per-connection session variable is set; RESTRICT foreign keys on every edge in and out of the ledger tables. A single sanctioned bypass (`Tests\Support\LedgerMaintenanceMode::withBypass()`) is gated by `DatabaseSafetyGuard::ensureSafeToDestroy()` first, lives under `tests/Support/` (not `app/`), and resets itself in a `finally` block. Test teardown for `DatabaseTransactions`-wrapped tests and `migrate:fresh`/guarded-rebuild both need **no bypass at all** (`ROLLBACK` and `DROP TABLE` don't fire row-level triggers); only real multi-process concurrency-test cleanup needs it; deliberate operational reconciliation tooling never needs it and is designed to never be capable of invoking it.

## 8. Projection consistency design

`stock_positions`/`stock_bin_positions` rows are created lazily (`firstOrCreate` under lock) on first posting, never pre-seeded. They're incremented in place, under the same lock and same transaction as the movement insert that causes the change — never a separate write. Duplicate rows are prevented by their own unique constraints. The ledger remains authoritative: reconciliation (`operations-plan.md` §1) compares projections against `SUM(stock_movements)` and reports drift by default (read-only); repair (`--fix`, or the narrower `inventory:rebuild-position`) writes only to the projection tables, through the same locked path the posting service itself uses, and is structurally incapable of writing to `stock_movements` — that table carries no path for these commands to reach it.

## 9. Decimal recommendation

**`brick/math`**, promoted from its current transitive-only status (confirmed resolved at `0.17.2` in `composer.lock` today) to an explicit root `composer.json` dependency, **at the corrected constraint `^0.17`** (this document's own original `^0.11` recommendation was wrong — see Revision round 2 item 6 above). Full comparison against raw BCMath and fixed-scale integer/string handling in `migration-plan.md`. Not applied — `composer.json`/`composer.lock` remain untouched pending approval.

## 10. Migration order (corrected in round 3 — five migrations, not four; see round 3 item 5)

**Superseded by round 3 item 5 above.** Originally four migrations, `2026_08_12_090009` through `090012`; now five, `090009` through `090013`, with a new first migration (`090009`, altering `warehouses`) preceding the four ledger-table migrations (renumbered `090010`–`090013`, design unchanged). Purely additive except for migration 1's single, guarded column addition; no rows inserted by any of them; immutability triggers created in the same migration as their table. Full detail, including MariaDB 10.4 compatibility notes and explicit forward/rollback behavior, in `migration-plan.md`.

## 11. Test matrix (expanded for revision round 2 — see item 11; extended in round 3 — see round 3 item 7)

Original 20 sections in `test-plan.md`, **plus 8 lettered subsections added in round 2 (§2a, §5a, §7a, §9a, §14a, §14b, §14c, §16a), 1 more added in round 3 (§5b), and sections substantially rewritten in place across both rounds (§1, §7, §7a, §8, §14, §14c, §16)** — deliberately not renumbered, so no cross-reference elsewhere in this package goes stale. Covers every category named in this phase's instruction, now including: database `CHECK`-constraint rejection (§2a), locked-validation staleness closed under real contention (§5a), warehouse bin-tracking authority lifecycle and concurrency (§5b, round 3), exact-retry vs. conflicting-retry both sequentially and under real concurrency with the corrected no-exception-on-success contract (§7/§7a, round 3), the specific "same line, different movement type" hole closed (§7), absent-position concurrency (§9a), atomic transfer-group reversal and its structural proof against partial-leg reversal (§14a/§14b), concurrent group reversal (§14c), and locked projection repair including concurrent posting-vs-repair serialization (§16/§16a). Explicitly excludes batch/serial/reservation/Phase-1C-conversion test sections by name, per the source documents' own scope boundaries — unchanged by either revision round.

## 12. Operational tooling (revised for revision round 2 — see item 9)

`operations-plan.md` proposes exactly three tools: `inventory:reconcile` (read-only detection, then **per-identity locked repair** — recompute under the same lock the posting service uses, reverify before commit — corrected from the original design's single-pass, unlocked-read-driving-a-later-write approach), `inventory:rebuild-position` (narrow, all-flags-required single-row rebuild, using the identical locked repair sequence), and a read-only posting-inspection report. All three remain explicitly incapable of reaching the ledger's immutability bypass. **No ledger-editing command is proposed.** Handling for failed/conflicting postings is left as an explicitly-named open risk (§13/item 12 above) rather than designed prematurely, since no real caller exists yet to define the actual requirement.

## 13. Unresolved risks (updated for revision round 2 — see that section's item 12 for the current, authoritative list)

Two of the original four risks below are **resolved by revision round 2** and struck through with their resolution noted; the other two remain open, one of them reworded for accuracy:

- ~~**Idempotent-retry semantics when a retried request's source identity matches but another field (quantity, warehouse) differs**~~ — **resolved**: this is now the fully-specified exact-retry/conflicting-retry rule (revision round 2 item 1), with a dedicated `PostingConflictException` and a defined canonical-payload comparison. No longer an open question.
- ~~**Reversing one leg of a transfer independently of the other**~~ — **resolved**: `reverse()` now structurally refuses any group-linked movement, and `reverseTransferGroup()` is the only path capable of reversing a transfer, always both legs, atomically (revision round 2 item 3). No longer possible, let alone merely undocumented.
- **Failed/conflicting-posting operational visibility** (`operations-plan.md` §4) — still genuinely open; depends on whichever future phase integrates a real document caller. Unchanged by this revision.
- **`stock_posting_groups.group_type` currently has exactly one legal value (`transfer`)** — corrected wording (revision round 2 item 7): this is a **closed** enum today, not one "left open" for free extension; a future second value requires a real migration. The underlying fact (only one value exists, no second value is designed) is unchanged — only the earlier, misleading description of it as costlessly extensible is corrected.

## 14. Explicit decisions required from you (renumbered and extended for revision round 2; updated for round 3)

1. **Approve (or amend) the `DECIMAL(15,4)` precision, the 5-value `movement_type` enum, the `posting_leg` enum, and the exclusion of `unit_cost`/`value_delta` from `stock_movements`** — the schema decisions in this proposal least changeable after implementation begins.
2. **Approve promoting `brick/math` to an explicit `composer.json` dependency at the corrected constraint `^0.17`** (§9, Revision round 2 item 6) — required before any posting-service code can be written, since every quantity value is typed against it.
3. **Approve the four-layer immutability design, including the literal trigger SQL and the `LedgerMaintenanceMode` bypass mechanism** (§7) — unchanged by either revision round, still awaiting approval.
4. **Approve the exact migration filenames/order** (§10), now **five** migrations including the new `090009` (`warehouses.bin_tracking_enabled`, round 3 item 5) and the `posting_leg` column, `reverses_posting_group_id`, and the ten-plus-one `CHECK` constraint matrix (Revision round 2 items 7–8) — or direct a change before any file is created.
5. **Approve the exact-retry/conflicting-retry design, including its round 3 correction that an exact retry returns normally rather than throwing** (round 3 item 1), and the specific decision that actor (`posted_by`) and `note` never participate in the canonical-payload comparison — this is a real behavioral choice (a retry by a different user/process is treated as the same operation) that a different reviewer could reasonably want decided the other way.
6. **Approve the split `reverse()`/`reverseTransferGroup()` API and the new `reverses_posting_group_id` schema relationship** (Revision round 2 item 3) — this changes the public service interface from the original single-`reverse()` proposal.
7. **Approve the locked-validation lock order and the absent-position insert-then-locked-select strategy** (Revision round 2 items 4–5) — the specific fixed six-level lock hierarchy in `posting-service-proposal.md` is new infrastructure with no direct precedent elsewhere in this codebase (Phase 1A's own deadlock fix only ever needed to order two rows of the same type, not a six-level cross-table hierarchy).
8. **Approve the `warehouses.bin_tracking_enabled` column and its lifecycle rules** — `enableBinTracking()`'s at-least-one-active-bin requirement, `disableBinTracking()`'s zero-`stock_bin_positions`-rows-required rule with no override, and the last-active-bin deactivation guard (round 3 items 2–3) — this is new infrastructure replacing the previous, weaker derived-existence approach, and is the largest single design change in round 3.
9. **Confirm the two remaining named unresolved risks** (§13/Revision round 2 item 12 — operational failure visibility, and the closed single-value `group_type` enum) are acceptable to leave open for this phase, or direct that one be resolved now instead.
10. **Explicit go-ahead to begin Phase 1B implementation** — migrations, models, the service, exceptions, and the test suite described above, now including both revision rounds' corrections — once the above are settled.

## 15. Exact changed-file list (round 3: same nine files, none newly added, none deleted)

Every file below was revised in place for revision round 3 (annotated with which round-3 item touched it); the set of files remains unchanged since the initial Stage 1 submission — no tenth file was ever created, none of the original nine were deleted, across any round:

```
docs/erp/phase-1b/README.md                    (round-3 pointer update)
docs/erp/phase-1b/current-foundation-audit.md   (round 3 items 1,2,3,5 — new "corrected assumptions" bullets)
docs/erp/phase-1b/immutability-design.md        (untouched by round 3 — no design change)
docs/erp/phase-1b/ledger-schema-proposal.md     (round 3 items 2,5,6 — new warehouses table-0 entry, stock_bin_positions index)
docs/erp/phase-1b/migration-plan.md             (round 3 item 5 — five-migration table, rollback order)
docs/erp/phase-1b/operations-plan.md            (round 3 item 1 — one exception-list wording fix)
docs/erp/phase-1b/posting-service-proposal.md   (round 3 items 1,2,3,4 — the largest single revision: exception catalogue, Step B/C/G, Bin requirement rewritten, method-count fix)
docs/erp/phase-1b/test-plan.md                  (round 3 items 1,3,5,7 — §5b new; §1,§7,§7a,§8,§14,§14c,§19 rewritten)
docs/erp/phase-1b/review-gate-report.md         (this file — the full "Revision round 3" section plus in-place corrections to round 2's §1, §5, §6, §10, §11, §14)
```

Still **zero new files, zero deleted files** — `git status --short`, re-run at the time of writing this revision, confirms this directly (below).

## 16. Confirmation: only documentation changed (re-verified for revision round 3)

`git status --short` output, captured fresh for this revision:

```
?? docs/erp/phase-1b/
```

`git diff --stat` against every tracked file in the repository returns empty — no tracked file anywhere was modified by this revision round. The single untracked entry is the same `docs/erp/phase-1b/` directory as every previous round; no migration, model, controller, service, command, test, route, view, or configuration file was created or altered. No `composer.json`/`composer.lock` change — the new `warehouses.bin_tracking_enabled` column and `stock_bin_positions` index exist only as proposals inside `ledger-schema-proposal.md`/`migration-plan.md`'s Markdown text, not as any actual migration file.

## 17. Confirmation: `civicdemo` read-only and unchanged (re-verified for revision round 3)

Fresh read-only fingerprint, captured via `php artisan tinker` against the default (non-`testing`) connection at the time of writing this revision:

```
tables=519
companies=1
max_batch=41
perm_exists=YES
```

**Identical to every previous fingerprint taken in this engagement**, across every round including this one. Every interaction with `civicdemo` during this revision round — including this final check — was a read (`SHOW TABLES`, `SELECT`/`count()`/`max()`/`exists()`). No migration was run against it, no row was written, no schema change was made, and this revision round involved no new code that could have written to it in the first place (it revised only Markdown files).

## 18. Confirmation: no commit, push, merge, or PR

No `git commit`, `git push`, `git merge`, or PR-creation command was run at any point during this Stage 1 audit or any of its revision rounds. The working tree contains only the nine revised, still-uncommitted documentation files listed in §15.

---

**Stopping again, per the stop condition.** Waiting for your explicit approval (§14, extended for revision round 2) before any Phase 1B migration, model, service, command, or test is written.
