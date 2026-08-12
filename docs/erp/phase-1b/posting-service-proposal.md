# Phase 1B — Posting Service Proposal

> **IMPLEMENTATION STATUS: IMPLEMENTED** at `app/Services/InventoryPostingService.php`, `app/Support/Inventory/{PostingRequest,TransferRequest,PostingGroupResult}.php`, `app/Exceptions/Inventory/{InventoryNotActiveException,PostingConflictException}.php`. Implemented exactly as designed below — every method, the fixed lock order, the exact-retry/conflicting-retry contract, and the absent-position insert-then-locked-select strategy all match this document precisely, verified both by direct functional exercise and by 34 sequential tests (`tests/Feature/Inventory/InventoryPostingServiceTest.php`) plus 12 real multi-process concurrency tests (`tests/Feature/Inventory/StockLedgerConcurrencyTest.php`). No design change was needed during implementation. Not integrated with any controller, observer, or scheduled job, exactly as scoped — still callable only from tests and internal tooling.

`App\Services\InventoryPostingService`. Modeled directly on `App\Services\DocumentNumberService`'s proven concurrency-safe pattern (row-locked, no internal retry loop — retry is the outer transaction owner's job, `RECOMMENDED_RETRY_ATTEMPTS = 5` reused verbatim, the same value already reused by `WarehouseService::setDefault()` and `WarehouseBinService::setDefaultFlag()` after a real deadlock was found and fixed in Phase 1A).

Not integrated with any existing controller or observer in this phase. Callable only from tests and explicit internal tooling, exactly as instructed.

## Public interface

```php
final class InventoryPostingService
{
    public const RECOMMENDED_RETRY_ATTEMPTS = 5;

    public function postReceipt(PostingRequest $request): StockMovement;
    public function postIssue(PostingRequest $request): StockMovement;
    public function postAdjustment(PostingRequest $request, bool $isIncrease): StockMovement;
    public function postTransfer(TransferRequest $request): PostingGroupResult;

    // Ordinary, non-grouped movement only. Throws InventoryValidationException
    // if $original->posting_group_id is not null — see "Atomic transfer reversal".
    public function reverse(StockMovement $original, string $reason): StockMovement;

    // The only supported way to reverse a transfer. Reverses both legs
    // atomically, in one transaction. See "Atomic transfer reversal".
    public function reverseTransferGroup(StockPostingGroup $original, string $reason): PostingGroupResult;
}
```

**Six public methods, corrected count** (was miscounted in the previous revision as "five posting-side plus two reversal entry points" — the *movement-type* enum has five values, but the service has only **four** `post*()` methods, since `transfer` and `reversal` are each covered by their own dedicated methods below rather than a `post*()` call): `postReceipt()`, `postIssue()`, `postAdjustment()`, `postTransfer()` (four posting-side methods) plus `reverse()` and `reverseTransferGroup()` (two reversal methods) — six public methods total. **`postOpeningBalance()` is deliberately not part of Phase 1B's service.** An earlier design document included it; this phase's own scope instruction lists only receipt/issue/adjustment/transfer/reversal, and opening-balance posting is inseparable from Phase 1C's cutover workflow (it only makes sense once there's a real opening-balance review process to drive it). Adding the method later is a small, additive change to this class, not a redesign.

**`reverse()` is split into two methods in this revision** (was one `reverse()` in the original proposal) because a single method that silently behaved differently depending on whether its argument happened to belong to a posting group was exactly the kind of ambiguity that let "reverse only one transfer leg" happen by accident. `reverse()` now refuses outright (before opening a transaction) to touch anything with a non-null `posting_group_id`; `reverseTransferGroup()` is the only method that can ever create a reversal of a transfer, and it always reverses both legs together. See "Atomic transfer reversal" below.

## Request / value-object shapes

Every quantity field is `Brick\Math\BigDecimal`, never native `float` or a raw numeric string — see `migration-plan.md`'s decimal-arithmetic recommendation. (There is no cost or valuation field anywhere in this phase's request/result objects, matching `ledger-schema-proposal.md`'s exclusion of `unit_cost`/`value_delta` from the schema itself — valuation is out of scope for Phase 1B, not merely deferred on the ledger table while still appearing here.) Every request/result object is a plain, immutable, constructor-populated value object (readonly properties, no setters) — no Eloquent model is ever passed as a mutable "fill this in" parameter. `posting_leg` is never a field on any request object — it is derived entirely by the service from which method was called (`postReceipt`/`postIssue`/`postAdjustment` → `single`; `postTransfer` → `outbound`+`inbound`; `reverse`/`reverseTransferGroup` → `reversal`), the same "service-computed, never caller-supplied" discipline already established for `posting_key`.

```php
final class PostingRequest
{
    public function __construct(
        public readonly int $companyId,
        public readonly int $productId,
        public readonly int $warehouseId,
        public readonly ?int $binId,
        public readonly int $unitId,
        public readonly BigDecimal $quantity,          // unsigned magnitude; sign applied by the calling post*() method
        public readonly string $sourceDocumentType,     // always required - see ledger-schema-proposal.md
        public readonly int $sourceDocumentId,
        public readonly string $sourceLineType,
        public readonly int $sourceLineId,
        public readonly \DateTimeImmutable $occurredAt,
        public readonly ?int $reasonId = null,           // required by postAdjustment(), forbidden by every other post*() method
        public readonly ?int $actorUserId = null,
        public readonly ?string $note = null,
    ) {}
}

final class TransferRequest
{
    public function __construct(
        public readonly int $companyId,
        public readonly int $productId,
        public readonly int $unitId,
        public readonly BigDecimal $quantity,            // unsigned magnitude, applies to both legs
        public readonly int $fromWarehouseId,
        public readonly ?int $fromBinId,
        public readonly int $toWarehouseId,
        public readonly ?int $toBinId,
        public readonly string $sourceDocumentType,
        public readonly int $sourceDocumentId,
        public readonly string $sourceLineType,
        public readonly int $sourceLineId,
        public readonly \DateTimeImmutable $occurredAt,
        public readonly ?int $actorUserId = null,
        public readonly ?string $note = null,
    ) {}
}

final class PostingGroupResult
{
    public function __construct(
        public readonly StockPostingGroup $group,
        public readonly StockMovement $outboundMovement,
        public readonly StockMovement $inboundMovement,
    ) {}
}
```

`PostingRequest::$quantity` is always an **unsigned magnitude** — the calling method (`postReceipt` vs. `postIssue` vs. `postAdjustment`'s sign, which is carried by the request itself since an adjustment can go either direction — see below) applies the correct sign when constructing the `stock_movements` row. This keeps the request object's meaning ("how much") separate from the movement's own signed ledger semantics ("how much, in which direction"), and means a negative `BigDecimal` is rejected by the request's own constructor as a defensive, fail-fast check, before any service logic runs.

`postAdjustment()`'s direction: since an adjustment can legitimately be an increase or a decrease, `PostingRequest` alone (an always-unsigned magnitude) is insufficient — `postAdjustment()` takes a second, explicit parameter: `postAdjustment(PostingRequest $request, bool $isIncrease): StockMovement`. This keeps direction an explicit, readable call-site decision rather than inferred from a signed-or-unsigned convention that could be misread.

## New exception classes (`App\Exceptions\Inventory\*`, matching the existing thin-`RuntimeException`-subclass convention)

**`DuplicatePostingException` is removed from the public service contract in this revision.** The previous revision had it both ways — some sections described an exact retry as "returning the existing movement," while the exception section had it *throwing* `DuplicatePostingException` to carry that same result back to the caller. That is a real contradiction, not just an inconsistent description, and it forced every caller to wrap an idempotent, successful retry in a `try`/`catch` to get its own result back. Corrected contract: **a unique-constraint collision that turns out to be an exact retry is handled entirely inside the service, as an internal control-flow event — it is caught, resolved, and never surfaces to the caller as an exception at all.** See "Exact retry vs. conflicting retry" below for the full, single, non-contradictory rule. `DuplicatePostingException` does not need to exist as a class at all; nothing in this design gives it a distinct, genuinely exceptional purpose once the successful case no longer throws.

- **`InventoryNotActiveException`** — thrown by every public method's first check, when `lifecycle_state !== 'active'` for the request's company.
- **`PostingConflictException`** — the only exception this design raises for a source-identity collision, and only for a **materially different** (conflicting) retry: same source identity, but a canonical-payload field that should have matched didn't. Carries the already-existing row/result **and** the list of canonical-payload field names that differed (not their values, to avoid the exception message itself becoming a place sensitive posting data leaks into logs beyond what the caller already had). This is a genuine, externally-visible failure — a second, different operation is trying to reuse an identity that doesn't belong to it — unlike an exact retry, which is not an error at all.
- **`InventoryValidationException`** — **reused as-is** from Phase 1A (`App\Exceptions\Inventory\InventoryValidationException`), not a new class, for every ordinary business-rule rejection this service raises: unit mismatch, bin-requirement violation, negative-stock-policy block, reversing an already-reversed movement, reversing a reversal itself, cross-company reference, attempting `reverse()` on a group-linked movement (use `reverseTransferGroup()` instead), and every bin-tracking lifecycle rejection described in "Bin requirement" below. Reusing the existing class keeps controller-side error handling (once a future phase does integrate this service) consistent with every other inventory validation error already in the app.

## The posting sequence (every `post*()` method) — revised: only syntax validation precedes the transaction

**This revision corrects a real gap in the original design.** The original sequence ran the lifecycle gate and every business-rule check (unit match, bin requirement, warehouse/bin active state) *before* opening a transaction — reading `inventory_settings`, `product_inventory_settings`, `warehouses`, and `warehouse_bins` unlocked. Nothing prevented an operator or a concurrent request from changing any of that mutable state (suspending the company, deactivating a bin, editing the canonical unit) in the gap between that read and the later locked write, so a request validated against state that was already stale by the time it actually posted. The fix: **only pure syntax/value-object validation may happen before the transaction opens.** Every check that depends on the *current* value of a row in another table is repeated, under lock, inside the transaction, immediately before it's relied on.

### Step A — before the transaction (syntax/value-object validation only, no database access)

Enforced entirely by `PostingRequest`/`TransferRequest`'s own constructors: every required field present and non-null; `quantity` is a positive, non-zero `BigDecimal` magnitude (sign is applied later, not supplied); `reasonId` present if and only if the call is `postAdjustment()`, absent otherwise. None of this can go stale between validation and use, because none of it depends on any other row's current state — it depends only on the shape of the request object itself.

### Step B — open `DB::transaction($closure, InventoryPostingService::RECOMMENDED_RETRY_ATTEMPTS)`; everything below runs inside it

**Fixed global lock order** (applies uniformly to every `post*()`/`reverse()`/`reverseTransferGroup()` call, so that no two code paths can ever acquire the same set of locks in a different order — the single biggest source of a *new* deadlock class this revision could otherwise have introduced by adding more locked rows):

1. `inventory_settings` row for the company (`lockForUpdate()`) — always first, always exactly one row, since every posting belongs to exactly one company.
2. `product_inventory_settings` row for `(company, product)` (`lockForUpdate()`).
3. `warehouses` row(s) — for `postTransfer()`/`reverseTransferGroup()`, both `(fromWarehouseId, toWarehouseId)` sorted ascending by `warehouse_id`, **regardless of logical source/destination**, exactly as the original design already specified for position rows; every other method locks its single warehouse row.
4. `warehouse_bins` row(s), if any bin is involved — same ascending-by-`(warehouse_id, bin_id)` ordering, locked only after every warehouse row above is already locked.
5. `stock_positions` row(s) — ascending by `(warehouse_id, product_id)`, ordering unchanged from the original design; see "Absent-position concurrency" below for how a not-yet-existing row is safely locked.
6. `stock_bin_positions` row(s), if bin-attributed — same ordering, locked only after every `stock_positions` row above.

Steps 1–2 are single-row locks per call (one company, one product) and never participate in the ascending-multi-row ordering rules that only matter for steps 3–6, which can involve two of something (a transfer's two warehouses/bins/positions).

**Authoritative validation, re-run under each lock as it's acquired** (this is the correction itself — every one of these was previously read unlocked, before the transaction):

- After locking `inventory_settings` (step 1): `lifecycle_state === 'active'`, else `InventoryNotActiveException`. This remains the very first check performed once inside the transaction — an inactive company still learns nothing else about the request's validity.
- After locking `product_inventory_settings` (step 2): the row exists; `unitId` on the request equals this row's `inventory_unit_id` exactly (no conversion); the resolved `negative_stock_policy` inputs are read from this locked row (used later, in the negative-stock check).
- After locking each `warehouses` row (step 3): `status = 'active'`, else `InventoryValidationException`. Company-ID consistency for every referenced id (product/warehouse/bin/unit/reason genuinely belongs to the request's own `companyId`) is re-verified here too, not trusted from the composite FK alone — matching the "defense in depth" standard `ProductInventorySettingController::update()` already holds itself to in Phase 1A. **`bin_tracking_enabled` is read directly off this same locked row** — see "Bin requirement" below for why this replaced the previous, unlocked derived-existence check entirely, closing that residual race rather than merely documenting it.
- If `binId` is supplied (step 4): lock that specific `warehouse_bins` row, verify `status = 'active'` **and** `warehouse_id` matches the target warehouse (ownership) — real, single-row, lockable facts. Whether `binId` is required or forbidden at all is now decided entirely by the locked `bin_tracking_enabled` flag read in step 3, not by any unlocked query against `warehouse_bins` — if `bin_tracking_enabled` is true and no `binId` was supplied, or it's false and a `binId` was supplied, `InventoryValidationException`.

### Step C — idempotency check and exact-retry/conflict resolution

See "Exact retry vs. conflicting retry" below for the full canonical-payload comparison rule. Summary: attempt the `stock_movements` insert (and, for a transfer/transfer-reversal, the `stock_posting_groups` insert first). A unique-constraint collision (`posting_key`, `source_posting_identity`, `reverses_movement_id`, or `reverses_posting_group_id`) is caught as a `QueryException` — in MySQL/MariaDB a duplicate-key violation does not poison the surrounding transaction the way it would in some other databases, so the transaction stays usable — and the service re-selects the winning row(s) by the same identity, under the locks already held from Step B, then compares the incoming request's canonical payload against it: identical → **the collision is an internal control-flow event only; the method returns the existing row/result directly, as if it had just been inserted by this call, no exception, no new write**; different → `PostingConflictException` is thrown (existing row plus the differing field names, no new write). `PostingConflictException` is the only externally-visible outcome of a collision; an exact retry is never distinguishable, from the caller's side, from a first-time success.

### Step D — movement row insert(s)

### Step E — position projection update, absent-position concurrency

Same transaction, same locks already held (Step B, items 5–6): `stock_positions.quantity_on_hand += movement.quantity` (the signed value; a decrease is a negative addition), `last_movement_id = movement.id`, `updated_at = now()`. Identical update applied to `stock_bin_positions` if `bin_id` is set.

**Absent-position concurrency (new in this revision).** `firstOrCreate()` cannot lock a row that doesn't yet exist — there is nothing to `lockForUpdate()` until a row is present. The exact strategy, applied identically to `stock_positions` and `stock_bin_positions`:

1. Attempt a plain `INSERT` of a fresh zero-quantity row for the target identity.
2. If the insert succeeds, this call created the row and implicitly "owns" it for the rest of this transaction (no separate lock needed immediately — the row was just inserted by this same transaction).
3. If the insert fails with a duplicate-key `QueryException` on the identity's own unique index (`UNIQUE(company_id, product_id, warehouse_id)` / `UNIQUE(company_id, product_id, warehouse_id, bin_id)`), the row already exists — created either long ago, or by a concurrent transaction racing this one right now.
4. Either way, the call proceeds to `SELECT ... FOR UPDATE` against that identity. If another transaction's insert from step 3 is still in flight (uncommitted), this `SELECT ... FOR UPDATE` **blocks** on InnoDB's own row/gap lock until that transaction commits or rolls back — which is exactly the desired mutual exclusion, not an error condition to handle. Once granted, the lock guarantees this transaction now has exclusive, up-to-date access to the row for its own update.

This turns "two processes racing to create the first position row for a brand-new `(product, warehouse)` pair" into: one process's `INSERT` wins, the other's fails harmlessly and falls through to a blocking, correctly-ordered `SELECT ... FOR UPDATE` — never a lost update, never a duplicate row (the unique index makes that structurally impossible), and never a race the application has to detect and retry manually.

### Step F — negative-stock policy check

Evaluated against the **already-locked** row's resulting value from Step E — never a second, separate, unlocked read. Resolution order: `product_inventory_settings.negative_stock_policy` (locked in Step B) if not `inherit_company`, else `inventory_settings.negative_stock_policy` (also locked in Step B). If the resulting `quantity_on_hand` would go below zero and the resolved policy is `block`, the entire transaction is rolled back (nothing from Steps C–E survives) and `InventoryValidationException` is thrown. `allow` permits it, unconditionally.

### Step G — transaction boundary and retry

The whole of Steps B–F runs inside the one `DB::transaction($closure, InventoryPostingService::RECOMMENDED_RETRY_ATTEMPTS)` call. A genuine deadlock (SQLSTATE 40001) is retried by Laravel's own transaction mechanism up to 5 times. `PostingConflictException`, `InventoryNotActiveException`, and `InventoryValidationException` are all regular exceptions (not deadlock-classified `QueryException`s), so every one of them propagates on the first attempt and is never retried — retrying any of these would either recompute the identical (and therefore identical-again) conflict, or re-check business rules that didn't change between attempts of the *same* logical call. An exact retry never reaches this concern at all, since it isn't an exception — it's a normal, successful return from the closure, and the transaction that resolved it commits (or, if it needed no new write at all, simply completes) exactly like any other successful call.

### Step H — after-commit side effects only

Dispatched after the transaction closure returns successfully — matching the same discipline already established by `OrderController::store()`'s `event(new NewOrderEvent(...))` call. Phase 1B defines no side effects yet (no notification, no event) since nothing is integrated — this step exists as a documented convention for whichever future phase adds one, so it's never tempted to put a side effect inside the locked transaction.

## Exact retry vs. conflicting retry

**The one, non-contradictory rule (corrected in this revision).** The previous revision described an exact retry two different, incompatible ways in two different sections — "returns the existing movement/group" in some places, "throws `DuplicatePostingException`" in the exception catalogue. Only one contract survives: calling any `post*()`/`reverse()`/`reverseTransferGroup()` method a second time with the same source identity (same `(company, source_document_type, source_document_id, source_line_type, source_line_id, posting_leg)` tuple, or the same `reverses_movement_id`/`reverses_posting_group_id`) is resolved by comparing a fixed **canonical payload** against the row(s) the first call actually produced:

- **Every canonical-payload field matches exactly** → **exact retry**. No new row is written. The method call **completes successfully and returns the existing `StockMovement`/`PostingGroupResult` directly** — the same type and shape it would have returned had this been the first, original call. No caller anywhere in this design needs a `try`/`catch` to treat an idempotent retry as success, because it already looks exactly like success. The underlying unique-constraint collision that made this determination possible is an internal implementation detail of Step C, never surfaced as an exception.
- **Any canonical-payload field differs** → **conflicting retry**. No new row is written, nothing from the failed attempt is left behind. `PostingConflictException` is thrown, carrying the original row/result and the list of field names that differed. This is the **only** externally-visible outcome a source-identity collision can produce.

### Canonical payload — the exact fields compared

| Field | Participates? | Notes |
|---|---|---|
| `company_id` | Yes | Part of the identity itself; always matches by construction of the lookup |
| `posting_leg` | Yes | Same reasoning |
| `movement_type` | Yes | Reporting-meaning field, but still must match — a `single`-leg row that was originally a `receipt` and is now being retried as an `issue` is exactly the "same line, different effect" case this revision closes (see `ledger-schema-proposal.md`) |
| `product_id` | Yes | |
| `warehouse_id` | Yes | For `postReceipt`/`postIssue`/`postAdjustment`. For `postTransfer`, see "Transfer conflict comparison happens at the group level" below |
| `bin_id` | Yes | `NULL` compares equal to `NULL` (both "no bin" is a match, not an automatic mismatch) |
| `unit_id` | Yes | |
| `quantity` | Yes | The **signed, stored** value (not just the request's unsigned magnitude) — compared via exact `BigDecimal` equality, never epsilon-tolerant |
| `reason_id` | Yes | Including the `NULL` case for non-adjustment postings |
| `occurred_at` | Yes | The business-effective date |
| `source_document_type` / `source_document_id` / `source_line_type` / `source_line_id` | Yes (trivially) | Always matches by construction, since this tuple is literally what located the collision — listed here for completeness, not because it can realistically differ |
| `posted_at` | **No** | Deliberately excluded — a real wall-clock insert time can never be identical between two separate HTTP requests/process attempts even for a genuine exact retry, so requiring it to match would make "exact retry" impossible to achieve in practice. This is the one decision the source instruction explicitly told this design to make outright, and it is made outright: `posted_at` never participates |
| `posted_by` (actor) | **No** | Decided in this revision: a retried operation (a re-submitted HTTP request handled by a different queue worker, a retried job picked up under a different authenticated context) represents the *same economic fact* regardless of which authenticated actor's process happened to perform the retry. Two attempts to record the identical stock effect by two different users/processes are still the identical stock effect. The **original** actor is what's preserved on the returned row; the retry's own actor is never written and never compared |
| `note` | **No** | Free text, by design never parsed by any logic (`ledger-schema-proposal.md`) — treated the same as actor: metadata about the posting, not part of what makes two postings the same economic operation |

**Practical effect of the actor/note exclusion**: if a retry is a genuine exact retry, the row returned to the second caller is the *original* row, with the *original* actor and note — the second caller's own `actorUserId`/`note` values, even if supplied differently, are silently never persisted. This is documented here explicitly so it is never a surprise discovered later.

### Transfer conflict comparison happens at the group level, not per leg

A single transfer leg's own row only stores *its own* `warehouse_id`/`bin_id` — the outbound leg doesn't store the inbound leg's destination, and vice versa. Comparing only the leg that happens to collide first would miss a retry that kept the source location the same but changed the destination. So for `postTransfer()`, the canonical-payload comparison is performed once, at the **group** level: both legs of the existing `stock_posting_groups` row (loaded via `posting_group_id`) are compared against the full incoming `TransferRequest` (`productId`, `unitId`, `quantity` magnitude, `fromWarehouseId`/`fromBinId`, `toWarehouseId`/`toBinId`, `occurredAt`, source identity) as a single unit. Any difference in either leg's location, either direction's quantity, or the group's own composition is a conflict, not just a per-leg mismatch.

### Handling the unique-constraint race, precisely

Two processes attempting what turns out to be the identical (or conflicting) retry at the same instant both attempt the insert; exactly one wins. The loser's `QueryException` is caught, and — critically — the loser then performs its own locked re-select of the winning row (the same `SELECT ... FOR UPDATE` pattern as "Absent-position concurrency" above) before comparing the canonical payload, so the comparison is always made against the *actually committed* winning row, never a value read before the winner's insert was durable. If the winner's transaction is still in flight when the loser's re-select runs, the loser's `SELECT ... FOR UPDATE` blocks until the winner commits (or rolls back, in which case the loser's own retry of its own insert — within its own transaction attempt — would now succeed instead, handled by the normal Step G retry path if the block resolved via a deadlock, or by simply re-attempting the insert once the row is confirmed absent).

## Bin requirement (warehouse-level binary rule) — authority corrected in this revision

**The problem with the previous design.** "Warehouse is bin-tracked" was derived from `WarehouseBin::where('warehouse_id', ...)->where('status', 'active')->exists()` — a query, not a stored fact, explicitly left unlocked. That has four real failure modes: (1) a concurrent admin action deactivating the warehouse's only active bin mid-posting changes the answer between the check and the write; (2) inserting the first active bin can flip "not bin-tracked" to "bin-tracked" mid-transaction for a concurrent posting that already validated the old answer; (3) REPEATABLE READ gives *this transaction* a consistent snapshot, but does nothing to serialize *administrative* changes against it — a second connection changing bin rows isn't blocked by anything; (4) an unbounded existence query across "every bin row in the warehouse" cannot be locked as a single fact the way a specific row can be. This reopens the exact staleness problem the rest of this revision's Step B redesign was supposed to close for every other piece of authoritative state.

**The correction: an explicit, stored, lockable warehouse-level flag.** `warehouses.bin_tracking_enabled` (`BOOLEAN NOT NULL DEFAULT false`, new column — see `ledger-schema-proposal.md`'s warehouses-table update and `migration-plan.md`'s new first migration) replaces the derived existence query entirely. It is read directly off the `warehouses` row **already locked in Step B, item 3** — the same lock every posting already takes for the ordinary `status = 'active'` check — so there is no separate lock to add and no separate staleness window to reason about. Reconciled against the earlier architectural decision that bin requirement is "an explicit warehouse-level binary setting": it always was meant to be a setting, not a derived fact; this correction makes it one in the schema, not just in prose.

**The rule, unchanged in effect, now authoritative by construction**: if `bin_tracking_enabled` (read from the locked row) is `true`, every posting against that warehouse must supply `binId` — rejected (`InventoryValidationException`) if omitted, and the supplied bin must be `active` and owned by that warehouse (Step B, item 4). If `false`, `binId` must be absent, rejected if supplied. This remains a property of the warehouse, not the product — no per-product override — and a `postTransfer()` request may legitimately have a bin-tracked source warehouse and a non-bin-tracked destination (or vice versa) in the same call, each leg validated independently against its own warehouse's own locked flag.

### Lifecycle: enabling and disabling `bin_tracking_enabled`

Two new transactional methods on the existing `App\Services\WarehouseService` (not a new service — this is warehouse-level administrative configuration, the same category of operation `WarehouseService::setDefault()` already handles):

```php
public function enableBinTracking(int $companyId, int $warehouseId): Warehouse;
public function disableBinTracking(int $companyId, int $warehouseId): Warehouse;
```

Both lock the `warehouses` row (`lockForUpdate()`, inside `DB::transaction()`) as their first action — **the same row, the same lock position (Step B item 3) that posting itself takes** — which is what makes an administrative toggle and a concurrent posting against the same warehouse serialize correctly against each other: whichever acquires the lock first proceeds; the other blocks until it commits, then reads the now-current flag. No new locking primitive is introduced anywhere in this design.

- **`enableBinTracking()`** requires at least one `active` `warehouse_bins` row for that warehouse, checked while the warehouse row's lock is already held — rejected (`InventoryValidationException`) if none exists. Setting the flag `true` with zero active bins would make every future posting against that warehouse unpostable (bin required, none available), so this is refused outright rather than silently creating an unusable configuration.
- **`disableBinTracking()`** requires that the warehouse has **no ledger history** — defined precisely as: zero rows exist in `stock_bin_positions` for that `warehouse_id`. A `stock_bin_positions` row is created (per `posting-service-proposal.md`'s own absent-position-concurrency design) only on the first bin-attributed posting ever made against a given `(product, warehouse, bin)` — so "zero rows for this warehouse" is exactly "this warehouse has never received a single bin-attributed posting," which is the precise, checkable meaning of "ledger/bin-position history" for this rule. If any such row exists, `disableBinTracking()` is rejected (`InventoryValidationException`) unconditionally — this design does not attempt to distinguish "history that's safe to walk away from" from "history that isn't"; any history at all is disqualifying, since Phase 1B has no mechanism for auditing or migrating bin-level history out from under a disabled flag. **Exact rule, stated once and applied consistently: disabling is allowed if and only if `stock_bin_positions` has zero rows for this warehouse; it is never allowed once even one exists, and there is no override.** In today's Phase 1B (posting service integrated nowhere, no company active), this check will always pass in practice — the rule exists for correctness once a future phase actually posts.
- **Bin-side guard, in `WarehouseBinService`**: deactivating (`status → inactive`) or deleting a bin that is currently the **last active bin** of a warehouse whose `bin_tracking_enabled` is `true` is rejected (`InventoryValidationException`) — a warehouse cannot be left claiming bin-tracking with zero eligible bins. This check locks the `warehouses` row first (Step B item 3's own lock position), then the specific `warehouse_bins` row being changed (item 4's position), then counts the warehouse's remaining active bins excluding the one being changed — both locks held in the same order posting itself uses, so this too serializes correctly against a concurrent posting or a concurrent `enableBinTracking()`/`disableBinTracking()` call.

**Administrative locking discipline, stated once, generally**: every administrative service touching `warehouses`/`warehouse_bins` state that posting also reads (`WarehouseService::setDefault()`/`enableBinTracking()`/`disableBinTracking()`, `WarehouseBinService::setDefaultFlag()`/status changes) locks in the same position within the global order established by Step B — warehouse row before bin row, nothing ever locked out of that relative order — so configuration changes and posting are always mutually serialized through ordinary InnoDB row-lock contention, never through a separate coordination mechanism.

### Safe upgrade behavior for existing warehouses

Every pre-existing `warehouses` row (including every row Phase 1A's own tests and any real `civicdemo` warehouse already have) gets `bin_tracking_enabled = false` from the column's own `DEFAULT` clause when the migration runs — **never inferred as `true` merely because active bins already exist**, per instruction. This is the conservative choice regardless of whether it matters operationally today (it does not: Phase 1B ships with the posting service integrated nowhere, so no company can post yet either way) — an existing warehouse that happens to have bins configured does not silently start requiring them on its very next posting; an administrator must take the explicit `enableBinTracking()` action first.

## Reversal — split into `reverse()` (standalone) and `reverseTransferGroup()` (transfer, atomic)

**Why the split.** The original design had one `reverse(StockMovement $original, string $reason)` method for every case, including a transfer leg — and explicitly left "reversing only one leg of a transfer" as an unenforced gap, callable by anyone. That is unacceptable: a transfer's two legs must always net to zero, and a service method that can silently break that invariant is a defect, not a documented limitation. This revision closes it structurally: **no method that can reverse a single, unpaired movement is ever allowed to touch a group-linked one.**

### `reverse(StockMovement $original, string $reason): StockMovement` — ordinary movements only

Rejected outright, **before any transaction opens** (a syntax-level check on the argument itself, not a business-rule lookup), if `$original->posting_group_id !== null` — `InventoryValidationException`, message names `reverseTransferGroup()` as the required alternative. This is the enforcement point that makes "no public/service path can reverse only one transfer leg" true: the one method capable of creating a single, unpaired reversal simply refuses to run against anything that belongs to a group.

All location/product/unit/company context is copied from `$original` — never accepted as separate caller input, so a reversal can never accidentally target a different product or warehouse than the movement it's reversing. Quantity is the exact negation of `$original->quantity`. Also rejected outright, before any transaction opens, if `$original->movement_type === 'reversal'` — **a reversal cannot itself be reversed** in Phase 1B; this remains a deliberate, explicit gap (matching the earlier design's own stated scope boundary), not an oversight. Inside the transaction (after locking `$original`'s row and the affected position row(s), per the fixed lock order in Step B): `movement_type = 'reversal'`, `posting_leg = 'reversal'`, `reverses_movement_id = $original->id`, `posting_group_id = null`, `posting_key` computed from a fixed reversal template (`"reversal:{original_movement_id}"`). The idempotency/conflict handling for a second `reverse()` call against the same `$original` follows the identical exact-retry/conflict rule as any other posting (`reverses_movement_id` collision → compare canonical payload, `reason` excluded from comparison same as `note` elsewhere → exact retry **returns the existing reversal `StockMovement` directly, no exception**; a real conflict throws `PostingConflictException`).

### `reverseTransferGroup(StockPostingGroup $original, string $reason): PostingGroupResult` — the only supported way to reverse a transfer

Rejected outright, before any transaction opens, if `$original->group_type !== 'transfer'` (defensive — every group is a transfer today, but the check names the assumption explicitly rather than relying on it silently) or if `$original->reverses_posting_group_id !== null` (a reversal group cannot itself be reversed, the group-level equivalent of "a reversal cannot itself be reversed").

Inside one transaction:

1. Load both legs of `$original` (via `posting_group_id`), lock both underlying `stock_positions`/`stock_bin_positions` rows in the same fixed `(warehouse_id, product_id)`-ascending order used for any other transfer-touching operation — **deterministic regardless of which leg is "outbound" vs "inbound"** in the original, so a concurrent `postTransfer()` or another `reverseTransferGroup()` call touching an overlapping warehouse/product pair can never lock in a conflicting order.
2. Create a new `stock_posting_groups` row: `group_type = 'transfer'` (a compensating pair of legs is structurally a transfer, moving stock back the other way — see the corrected, honestly-closed `group_type` enum in `ledger-schema-proposal.md`), `reverses_posting_group_id = $original->id`, its own fresh `group_key`.
3. Create two new `stock_movements` rows, one per original leg: `movement_type = 'reversal'`, `posting_leg = 'reversal'`, `quantity` = exact negation of the corresponding original leg's quantity, `reverses_movement_id` pointing at that specific original leg, `posting_group_id` = the **new** reversal group's id (never the original group's id — see the corrected column note in `ledger-schema-proposal.md`).
4. Update both affected `stock_positions`/`stock_bin_positions` rows (the same locked rows from step 1), applying each compensating leg's signed quantity.

**Atomicity**: all four steps are one `DB::transaction($closure, RECOMMENDED_RETRY_ATTEMPTS)` — either both compensating legs, the new group row, and both position updates all commit together, or none of them do. There is no code path that can commit one compensating leg without the other.

**Idempotency**: `UNIQUE(company_id, reverses_posting_group_id)` on `stock_posting_groups` is checked first (cheap, single row); `UNIQUE(company_id, reverses_movement_id)` on each individual leg is checked as the two movement inserts happen, as genuine defense in depth (the same "two independent mechanisms" philosophy already used for ordinary postings). An exact retry (same `$original`, same `$reason`-equivalent-excluded payload) **returns the existing reversal `PostingGroupResult` directly — the call succeeds normally, no exception**; a materially different retry (this method takes no fields that could actually differ between calls other than `$reason`, which is excluded from comparison exactly like `note` — so in practice every retry of `reverseTransferGroup()` for the same `$original` is an exact retry by construction) is not a realistic case this method can produce, but the same `PostingConflictException` mechanism is still wired for consistency and defense against a future signature change.

**Concurrent reversal attempts**: two processes calling `reverseTransferGroup()` on the same `$original` simultaneously — exactly one succeeds in creating the new group + two legs; the other's insert collides on `UNIQUE(company_id, reverses_posting_group_id)`, re-selects the winning group under lock, confirms it's an exact retry, and **returns the same winning `PostingGroupResult` directly, successfully** — never two competing reversal groups for the same original, and never an exception on the losing process either, since an exact-retry loss is not a failure.

## Company-scoping discipline

Every method takes an explicit `companyId` embedded in the request object — never resolved from the `company()` session helper, matching every Phase 1A service's own established convention (`WarehouseService`, `WarehouseBinService`, `InventorySettingsLifecycleService` all do this already). This is what lets the service be called identically from an HTTP-request-backed test and a console command with no session at all.
