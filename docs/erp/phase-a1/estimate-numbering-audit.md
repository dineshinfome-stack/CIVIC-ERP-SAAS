# Phase A.1 Task 0 — Estimate Numbering: Full Call-Site Audit

Branch: `feature/erp-phase-a1-estimate-numbering`, cut from `main` after Phase A's merge (PR #2, commit `401ae29`). Fresh sweep — per instruction, does **not** rely on Phase A's own `numbering-inventory.json`/`numbering-audit.md` estimate entry, which is corrected/superseded below.

Full machine-readable version: `estimate-numbering-inventory.json`. This document is the narrative walkthrough.

## Headline correction — read this first

Phase A's original audit recorded `estimates.estimate_number`'s constraint as **"global, not company-scoped."** Re-verified against the live schema (both `civicdemo` and `civicdemo_test`) and migration history, **this is factually incorrect for the current codebase**:

- Migration `2022_09_01_000000_add_company_id_in_all_table.php` — which **predates Phase A entirely** — already ran `$table->dropUnique(['estimate_number']); $table->unique(['estimate_number', 'company_id']);`. The live index is `estimates_estimate_number_company_id_unique`, a **composite** unique constraint on `(estimate_number, company_id)`, confirmed via `SHOW INDEX` against both databases.
- `App\Models\Estimate` uses the `HasCompany` trait, which registers `App\Scopes\CompanyScope` as a global scope on every query. `CompanyScope::apply()` adds `WHERE company_id = ?` automatically whenever a user is authenticated — so `Estimate::lastEstimateNumber()`'s `Estimate::orderBy('id','desc')->first()` is *implicitly* company-scoped in the only context that matters (an authenticated web request), even though the method has no explicit `where('company_id', ...)` clause of its own.
- `StoreEstimate`'s own validation rule is **already** explicitly company-scoped: `Rule::unique('estimates')->where('company_id', company()->id)`.

So the schema constraint, the validation rule, and (implicitly) the generator's read are all **already company-scoped** — this predates Phase A and was never actually the defect Phase A's own documentation described. This looks like a genuine factual error in Phase A's original Task 0/Step 2 audit for this one table, never corrected because estimates were explicitly deferred out of scope for the rest of that phase.

**What is still genuinely, verifiably broken**: `Estimate::lastEstimateNumber()` is an **unlocked, non-atomic "read the last row, add one" read**, computed once when the create form renders (GET) and then trusted verbatim when the form is submitted (POST) — the exact same defect class Phase A already eliminated for Invoice, Order, Credit Note, Purchase Order, Purchase Bill, and Vendor Credit (several of which, per `numbering-design.md`, *also* already had a company-scoped constraint before their own concurrency fix — Estimate is not a special case, it is simply the last one still on the old pattern). Two concurrent create-form submissions for the same company can compute the same suggested number; the DB constraint then makes the *second* request fail outright with an uncaught duplicate-key error, rather than silently corrupting data — a real reliability defect, just not a cross-tenant data-integrity one.

This changes the shape of **Task 5**: there is no global-to-company-scoped constraint replacement to perform. See the review-gate summary for the recommended, narrowed scope.

## Call-site walkthrough

### 1. `EstimateController::create()` — GET /estimates/create (`estimates.create`)

`app/Http/Controllers/EstimateController.php:73`: `$this->lastEstimate = Estimate::lastEstimateNumber() + 1;` — computed purely to render as a suggested value in the create form. No write. This is the "GET-time suggestion" half of the classic pattern; the actual defect only matters because of what `store()` does with whatever comes back.

### 2. `EstimateController::store()` — POST /estimates (`estimates.store`) — **the primary live defect**

`app/Http/Controllers/EstimateController.php:138-209`. Line 185: `$estimate->estimate_number = $request->estimate_number;` — the client-submitted value is trusted verbatim. `EstimateObserver::creating()` (fires during `$estimate->save()`) then branches:

```php
if (is_numeric($estimate->estimate_number)) {
    $estimate->estimate_number = $estimate->formatEstimateNumber();
}
```

If the browser resubmitted the GET-time suggestion unchanged (the ordinary case), it's a bare integer string → `is_numeric()` true → reformatted via `NumberFormat::estimate()` into the display form (e.g. `EST#012`). If the user typed something else — a custom string, an already-prefixed value — `is_numeric()` is false, and it's stored exactly as submitted (the manual-override path).

No `DB::transaction()` wraps any of this — header creation and item creation (`EstimateItem`/`EstimateItemImage`, via `EstimateObserver::created()`) are separate, unwrapped writes, matching the pre-Phase-A pattern already fixed for every other document type's own `store()`.

**Uniqueness is checked twice, non-atomically, before the number is even known to be safe**: `StoreEstimate`'s `Rule::unique(...)->where('company_id', company()->id)` runs during FormRequest validation, *before* the controller method body executes; the DB constraint is the only thing that actually enforces it atomically, and nothing in `store()` catches the resulting `QueryException` — a losing concurrent request surfaces as a raw, uncaught error.

### 3. `EstimateController::update()` — PUT/PATCH /estimates/{id} (`estimates.update`)

`app/Http/Controllers/EstimateController.php:353-486`. Line 408: `$estimate->estimate_number = $request->estimate_number;` — reassigned on **every** update, not just when the user changes it. Since the edit form renders the *current* number (not a fresh suggestion), an ordinary "edit and save" resubmits the same string unchanged in practice.

Important: `EstimateObserver::creating()` is a create-only hook — it never fires on update. `saving()` fires instead, and does not touch `estimate_number`/`original_estimate_number` at all. This means:
- The observer cannot wrongly re-derive/zero out `original_estimate_number` on an ordinary update (good — nothing to break here).
- But if a user *does* manually edit the displayed number on update, `original_estimate_number` silently keeps its create-time value, desynchronized from the new `estimate_number`. This is pre-existing, narrow, and not something this phase's objective asks to change (editable-on-update is existing, apparently-intentional behavior for a plain text field) — documented as a known limitation, not corrected.

### 4. "Create Duplicate" action — not a separate code path

`resources/views/estimates/index.blade.php:634-638`: `<a href="{{ route('estimates.create') . '?estimate=' . $invoice->id }}">`. This navigates to the *same* `create()` GET handler, which (per `EstimateController.php:64-68`) pre-fills the form from an existing estimate's data when `request('estimate')` is present. The actual submission still goes through the same `store()` call site above, with its own freshly-computed suggestion. No separate duplication logic exists.

### 5. REST API — `POST /api/estimates`

`Modules/RestAPI/Http/Controllers/EstimateController.php` (generic, package-provided `store()`, inherited from `ApiBaseController`) using `Modules\RestAPI\Entities\Estimate extends \App\Models\Estimate`. `CreateRequest::rules()` (`Modules/RestAPI/Http/Requests/Estimate/CreateRequest.php`) has **no `estimate_number` rule at all** — the field is genuinely optional, with no automatic fallback. Omitting it produces a real, numberless estimate (`estimate_number = null`, `original_estimate_number` derived from an empty string).

This is **not an unsafe automatic generator** — there is no generator running at all in this path — so there is nothing here that Task 3 ("migrate every real automatic creation path") needs to touch. It matches the exact, already-documented asymmetry Phase A found and deliberately left alone for Invoice's own REST API path. Flagged as a possible future enhancement (auto-allocate when omitted), explicitly **not implemented** without separate approval, since it would change existing, callable API behavior (a request that currently succeeds with no number would begin receiving one) — squarely inside this phase's own "stop before changing public API contracts" gate.

**Observer-registration note** (not a numbering defect, recorded for completeness since it resembles a class of bug Phase A fixed elsewhere): `Modules\RestAPI\Entities\Estimate::booted()` calls `static::observe(EstimateObserver::class)`. Phase A's `migration-repair.md` fixed three *different* models for calling `static::observe()` inside `boot()` (which runs *before* `static::$booted[class]` is set, causing re-entrant construction to throw). This one calls it inside `booted()` — which Laravel sets `$booted[class] = true` *before* invoking, per `Model::bootIfNotBooted()`'s own sequence — so a nested `new static` here finds the class already marked booted and never re-enters. Confirmed safe by inspection of Laravel's own boot sequence; not the same bug. No action needed.

### 6. `EstimateRequestController::createEstiamte()` — confirmed dead code

`app/Http/Controllers/EstimateRequestController.php:265-288`. The entire method body is a PHP block comment — the method is not even defined at runtime. `routes/` contains no reference to it (checked both the correct and the typo'd spelling). The real "convert an estimate request into an estimate" flow is `EstimateController::create()`'s `request()->has('estimate-request')` branch (pre-fills the form; submission goes through the same `store()` already covered). Left untouched, per instruction to document rather than modify confirmed-dead code.

### 7. `database/seeders/EstimateSeeder.php` — console/demo only

Hardcodes `estimate_number = '001'` per company (not derived from `lastEstimateNumber()` at all). `EstimateObserver::creating()` still runs and reformats it (`is_numeric('001')` is true). Production side-effects are gated off via `isRunningInConsoleOrSeeding()`. No production numbering-safety relevance; under the *current*, already-company-scoped constraint, seeding the same literal `'001'` for multiple companies has never been a collision risk (it would only have collided under the pre-2022 global constraint).

## Ruled out, with evidence

- **`EstimateController::accept()` / `PublicUrlController::estimateAccept()`** — create an `Invoice` (already on `DocumentNumberService::TYPE_INVOICE` since Phase A Task 1) and an `AcceptEstimate` row. Never create a new `Estimate`. Not an estimate-numbering call site.
- **`EstimateController::decline()` / `PublicUrlController::estimateDecline()`** — status-only updates, no new row.
- **`EstimateTemplateController`** — manages the separate `estimate_templates` table (reusable line-item templates for the create form); never writes to `estimates`.
- **No recurring/scheduled estimate generation** — confirmed via a repo-wide search of `app/Console/Commands/` for `Estimate::`; no equivalent of `AutoCreateRecurringInvoices` exists for estimates.
- **No import/CSV functionality** — confirmed via repo-wide search; the only "import"+"estimate" hits are an unrelated vendored `log-viewer` JS asset and Phase A's own `posting-audit.md` prose.
- **`Modules/UniversalBundle/Modules/RestAPI/Entities/Estimate.php`** — a *different* class (`Modules\UniversalBundle\Modules\RestAPI\Entities\Estimate`, nested inside a nested `Modules/` directory) belonging to what appears to be a bundled module-store package shipped by the `UniversalBundle` module. Confirmed dead at runtime: `nwidart/laravel-modules` only discovers modules with a `module.json` at the top level of `Modules/`; this nested path has none and is never scanned, routed, or autoloaded. Excluded.
- **`script/` directory** — a complete, separate, self-contained Laravel project (its own `composer.json` for `laravel/laravel`) that happens to live inside this repository's working tree. Matches the exact disposition Phase A's own `posting-audit.md` already established for this same directory ("not `script/`, a separate mirrored copy out of scope"). Excluded from this audit and from every Phase A.1 change.

## Soft-delete behavior

`estimates` has **no `deleted_at` column and no `SoftDeletes` trait** — confirmed via `SHOW COLUMNS` and the model source. `EstimateController::destroy()` performs a genuine hard delete (`Estimate::destroy($id)`). "Soft-deleted estimates do not release used numbers" is therefore not a testable scenario for this table specifically — reframed for Task 6 as "hard-deleted estimates do not release used numbers," which **is** meaningful and already holds structurally: `DocumentNumberService`'s sequence counter is monotonic and never decrements regardless of whether the underlying row is later deleted (soft or hard), a property already proven for all six existing document types and inherited automatically by Estimate once migrated.

## Manual-number behavior, precisely

- A **numeric** submitted value (the untouched GET-time suggestion, or any user-typed plain integer) is auto-formatted via `NumberFormat::estimate()` — this is the "automatic" path this phase must make concurrency-safe.
- A **non-numeric** submitted value (already-prefixed, custom text, alphanumeric) is stored **verbatim** — this is the existing, intentional manual-override path and must remain fully compatible after migration.
- `original_estimate_number` is derived from whichever of the above `estimate_number` ends up as, via `EstimateObserver::creating()`'s naive `str($estimate->estimate_number)->replace($prefix.$separator, '')` — see Task 4's findings for why this is unsafe for non-standard manual values (removes matching text anywhere in the string, not just a leading prefix; assumes `$estimate->estimate_number` is never null even though the column is nullable).
