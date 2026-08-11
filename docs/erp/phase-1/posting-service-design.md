# Phase 1 — Inventory Posting Service Design (Task 3, Revision 3)

Design only — **this entire class is Phase 1B scope**, not Phase 1A;
included here for completeness of the overall design, not as something
about to be implemented in the next slice (`proposed-architecture.md`
§15's Phase 1A boundary contains no posting-service code at all). Still
modeled on `App\Services\DocumentNumberService`'s proven retry contract.
Revision 2 corrected: `posting_key` is no longer caller-supplied,
negative-stock checking's exact locked-row target, transfer/posting-group
handling, unit-mismatch rejection, bin-requirement validation, and
`inventory_settings.lifecycle_state` gating. **Revision 3 adds**: the
decimal library decision (below) — everything else in this document is
unchanged from Revision 2.

## Class shape (revised)

```
App\Services\InventoryPostingService

public const RECOMMENDED_RETRY_ATTEMPTS = 5;

public function postReceipt(PostingRequest $request): StockMovement
public function postIssue(PostingRequest $request): StockMovement
public function postAdjustment(PostingRequest $request): StockMovement
public function postTransfer(TransferRequest $request): PostingGroupResult
public function postOpeningBalance(StockOpeningBalance $balance): StockMovement
public function reverse(StockMovement $original, string $reason): StockMovement

private function validate(PostingRequest $request): void
private function computePostingKey(PostingRequest $request, ?string $leg = null): string
private function lockPositionRows(array $targets): array // ordered by (warehouse_id, product_id) ascending - see "lock ordering"
private function applyPositionDelta(StockPosition $position, StockMovement $movement): void
private function applyBinPositionDelta(?StockBinPosition $binPosition, StockMovement $movement): void
private function checkNegativeStockPolicy(StockPosition $lockedPosition, Money $projectedQuantity, Product $product): void
private function validateBatchOrSerial(PostingRequest $request): void
private function validateBinRequirement(PostingRequest $request): void
private function validateUnit(PostingRequest $request, Product $product): void
private function validateLifecycleState(int $companyId): void
```

`PostingRequest` **no longer accepts `postingKey` as a constructor
argument** (corrected — see §12 of `proposed-architecture.md`). It
carries every other field from Revision 1
(`companyId`/`productId`/`warehouseId`/`binId`/`quantity`/`unitId`/
`movementType`/`sourceDocumentType`/`sourceDocumentId`/`sourceLineType`/
`sourceLineId`/`occurredAt`/`batchId`/`serialId`/`reasonId`/`note`); the
service computes `posting_key` internally from these fields via
`computePostingKey()`, using the exact templates in
`proposed-schema.md`. A caller cannot construct two different key
strings for the same logical event, because the caller never writes the
key at all.

`TransferRequest` is a new, separate data object: two `PostingRequest`-shaped
legs (source/destination), a `transferId`, and a `lineId` — passed
together to `postTransfer()` so both legs are known before any lock is
taken (needed for the deterministic lock-ordering step).

**Decimal handling — decided**: every numeric field on these data
objects (`quantity`, `unitCost`) is typed as `Brick\Math\BigDecimal`,
never a native PHP `float`. `brick/math` is added as an explicit root
dependency in `composer.json` when Phase 1B is implemented (it is
already present transitively today via `laravel/framework` itself, per
`proposed-architecture.md` §3, but Phase 1B must not rely on that
continuing by accident). `PostingRequest` and `TransferRequest` reject
construction with a plain `float` argument for either field (a
constructor-level type check, not just a convention), forcing every
caller to go through `BigDecimal` from the start, not just inside the
service. Every `Money`-labeled type in this document's method
signatures (e.g. `checkNegativeStockPolicy()`'s `$projectedQuantity`)
refers to this same `BigDecimal`-backed type, not a separate concept.

## Posting sequence, per call (revised)

1. **Lifecycle gate** (`validateLifecycleState()`, new): every public
   method's first action, before any other validation, confirms
   `inventory_settings.lifecycle_state === 'active'` for the request's
   `companyId` — any other state (`disabled`/`preparing`/`suspended`)
   rejects the posting outright with a specific, typed
   `InventoryNotActiveException`. This makes "no posting happens for a
   company that hasn't completed activation" a property of the service
   itself, not something every future caller has to remember to check.
2. **Validation** (`validate()`): unchanged in spirit from Revision 1
   (every FK checked against the request's own `companyId` explicitly,
   never trusted from the FK alone — now doubly redundant with
   `proposed-schema.md`'s composite database FKs, per defense-in-depth),
   **plus three new checks**:
   - `validateUnit()`: `request.unitId` must equal
     `product_inventory_settings.inventory_unit_id` for the product —
     any mismatch rejects outright (`proposed-architecture.md` §10),
     never converts.
   - `validateBinRequirement()`: if the target warehouse has any
     `active` bin, `request.binId` must be present; if it has none,
     `request.binId` must be absent — the warehouse-level binary rule
     from `proposed-architecture.md` §7.
   - Serial-specific: `abs(request.quantity)` must equal exactly `1`
     when `serialId` is set.
   This step still runs entirely before any transaction opens.
3. **Deterministic lock ordering** (`lockPositionRows()`, generalized):
   every method that needs more than one position lock (only
   `postTransfer()`, needing two) sorts its target `(warehouse_id,
   product_id)` pairs ascending and locks them in that fixed order,
   regardless of logical source/destination — the general rule stated
   once, used everywhere it's needed, rather than a case-specific hack.
   Single-target methods (`postReceipt`, `postIssue`, `postAdjustment`)
   trivially satisfy this by only ever locking one row.
4. **Idempotency / posting-key enforcement**: unchanged mechanism
   (`UNIQUE(company_id, posting_key)`, caught `QueryException` →
   `DuplicatePostingException`, returned as "already posted, fetch and
   return" rather than surfaced as an error) — now additionally backed
   by `proposed-schema.md`'s independent `source_posting_identity`
   generated-column uniqueness, which the service also catches and
   translates the same way (both collisions mean the same thing to a
   caller: this exact event already happened).
5. **Movement creation.**
6. **Balance projection update, now two-tier**: `applyPositionDelta()`
   (warehouse-level, always) **and**, when `binId` is set,
   `applyBinPositionDelta()` (bin-level) — both inside the same
   transaction as the movement insert, both under the lock acquired in
   step 3.
7. **Batch/serial checks** (`validateBatchOrSerial()`): batch status
   must be `active` (unless this is itself the rare status-transition
   write, handled outside the movement path entirely — a direct write
   to `product_batches.status`, not a posting). Serial: status
   transition must match one of the explicit edges in
   `proposed-architecture.md` §9's table; a disallowed transition
   (e.g., `issued → disposed` directly) is rejected here, before commit.
8. **Negative-stock policy** (`checkNegativeStockPolicy()`) — **checked
   against the row already locked in step 3/6**, never a separate,
   later, unlocked re-read (this was already the intent in Revision 1;
   restated here because the review specifically asked for this to be
   explicit and load-bearing). Resolves `product_inventory_settings.negative_stock_policy`
   (falling through to `inventory_settings.negative_stock_policy` when
   `inherit_company`); `block` rejects before commit if the projected
   post-movement quantity would go negative; `allow` proceeds and
   records the negative balance as-is.
9. **Transaction retry boundary**: `DB::transaction($closure,
   self::RECOMMENDED_RETRY_ATTEMPTS)`, identical contract to Revision 1
   — `DuplicatePostingException` is never retried (caught inside the
   closure and converted to a return value before the closure's natural
   exit, so Laravel's transaction wrapper sees a normal return, not an
   exception to retry against).
10. **After-commit side effects** — unchanged, dispatched only after
    the transaction closure returns.

## Transfers — new, dedicated flow

```php
$result = app(InventoryPostingService::class)->postTransfer(new TransferRequest(
    transferId: $transfer->id,
    lineId: $line->id,
    from: new PostingRequest(companyId: ..., productId: ..., warehouseId: $sourceWarehouseId, binId: $sourceBinId, quantity: Decimal::of('-10.0000'), ...),
    to:   new PostingRequest(companyId: ..., productId: ..., warehouseId: $destWarehouseId,   binId: $destBinId,   quantity: Decimal::of('10.0000'),  ...),
));
```

Internally: both legs' `(warehouse_id, product_id)` pairs are sorted and
locked in that fixed order (step 3 above, applied to two rows at once);
a `stock_posting_groups` row is created first (so both movements can
reference it); `posting_key` for each leg is computed as
`"transfer:{transferId}:{lineId}:out"` /
`"...in"`; both movements insert, both position (and bin-position, if
applicable) updates apply, all inside one transaction. A retry with the
identical `transferId`/`lineId` hits the existing posting keys, and the
service returns the **existing** `stock_posting_groups` row and its two
movements rather than erroring — the same "resolves to the existing
result" pattern as every other duplicate-posting case.

## Reversal — updated

`reverse(StockMovement $original, string $reason)` now **copies**
`companyId`/`productId`/`warehouseId`/`binId`/`batchId`/`serialId` from
`$original` directly — these are no longer parameters `reverse()`
accepts independently, which makes "a reversal belongs to the same
company/product/location context as its original" a structural
guarantee rather than a checked invariant that could be violated by a
mistaken caller. Rejects outright (before opening a transaction) if
`$original->movement_type === 'reversal'` — reversing a reversal has no
designed correction chain in this phase (`proposed-architecture.md` §12,
a reported, deliberate gap, not silently missing).

## Immutability enforcement's effect on this service specifically

Because `StockMovement`'s model layer rejects `update()`/`delete()`
unconditionally once persisted (`proposed-architecture.md` §4), this
service's own code is naturally incapable of accidentally editing a
posted row — there is no method on this class that could even attempt
it, and if a future contributor added one by mistake, the model layer,
the database trigger, and (for the specific "double the same source
line" case) the `source_posting_identity` unique index would all
independently stop it.

## What controllers/observers do instead of touching balances (updated example)

```php
app(InventoryPostingService::class)->postReceipt(new PostingRequest(
    companyId: $order->company_id,
    productId: $item->product_id,
    warehouseId: $resolvedWarehouseId,
    binId: $resolvedBinId, // required if $resolvedWarehouseId is bin-tracked, else must be omitted
    quantity: Decimal::of((string) $item->quantity), // decimal-safe, never a bare float
    unitId: $item->unit_id, // must equal the product's inventory_unit_id
    movementType: 'purchase_receipt',
    sourceDocumentType: 'purchase_order',
    sourceDocumentId: $order->id,
    sourceLineType: 'purchase_item',
    sourceLineId: $item->id,
    occurredAt: $order->delivery_date ?? now(),
    // no postingKey parameter - the service computes it
));
```

Calling this twice for the same `$item->id` still throws
`DuplicatePostingException` on the second call — the direct fix for
W1's confirmed double-post bug, now enforced by two independent unique
constraints instead of one.

## Testing surface (detail in `test-strategy.md`)

Every point from Revision 1 retained, plus: a lifecycle-gate test
(posting rejected in every non-`active` state), a unit-mismatch test, a
bin-requirement test (both directions — required-but-missing,
forbidden-but-supplied), a transfer atomicity test under forced
mid-transfer failure, a transfer lock-ordering deadlock-avoidance test,
and a decimal-precision test proving no floating-point drift across a
long sequence of postings (e.g., 10,000 small increments summing to an
exact expected decimal value, not an approximately-equal one).
