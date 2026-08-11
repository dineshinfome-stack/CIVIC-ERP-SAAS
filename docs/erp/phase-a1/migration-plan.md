# Phase A.1 — Migration plan

## Headline: no new migration

Unlike Phase A's five other document types, Estimate needed **zero**
schema migration. `estimates_estimate_number_company_id_unique` — a
composite unique index on `(estimate_number, company_id)` — already
exists, added by `2022_09_01_000000_add_company_id_in_all_table.php`,
long before either Phase A or Phase A.1. It is already company-scoped:
two companies can share an `estimate_number`; the same company cannot.

Phase A's own `numbering-inventory.json`/`numbering-audit.md` incorrectly
recorded this constraint as "global, not company-scoped" — a genuine audit
error, not a real defect in the schema. That error is corrected in place in
both documents (SUPERSEDED notes, history preserved) — see
`estimate-numbering-audit.md`'s "Headline correction" section for the full
account of how it was found and verified.

**Verification, not migration**: `tests/Feature/TenantScopedUniqueConstraintsTest.php`'s
three new tests prove the constraint's actual scoping directly — two
companies sharing a number succeeds, the same company duplicating one
fails, and a direct `information_schema.KEY_COLUMN_USAGE`/`SHOW INDEX`
check proves this is still the *only* index on the column (i.e., no
migration silently needed to be written). See `test-report.md` §1.

## What Phase A.1 actually changed

No `database/migrations/*.php` file was added or modified this phase.
Every change is application code:

| File | Change |
|---|---|
| `app/Services/DocumentNumberService.php` | Added `TYPE_ESTIMATE`, its `LEGACY_SOURCES` entry (`estimates.original_estimate_number`, no soft-delete concern — the table has none), and its `format()` case (`NumberFormat::estimate()`). Reuses the existing row-locked, company-scoped allocator and retry contract as-is — no changes to the service's core mechanics. |
| `app/Http/Requests/StoreEstimate.php` | New explicit `number_mode=automatic\|manual` contract, replacing the removed `is_numeric()`-based inference (unsafe: the field is user-editable, so a genuine manual numeric value could never be distinguished from "not yet allocated"). |
| `app/Http/Controllers/EstimateController.php` | `store()` wraps allocation and the estimate insert in one `DB::transaction($closure, DocumentNumberService::RECOMMENDED_RETRY_ATTEMPTS)`, branching on `number_mode`; converts a duplicate-key `QueryException` on a manual number into a controlled validation-style response. |
| `resources/views/estimates/ajax/create.blade.php` + `resources/lang/eng/modules.php` | Minimal UI: a hidden `number_mode` field (defaults `automatic`), a toggle switch, and a hint — the number field becomes editable only when the user opts into manual mode. |
| `Modules/RestAPI/Http/Controllers/EstimateController.php` | Brought the REST API creation path to parity with the web path (it previously had no numbering logic at all — an omitted `estimate_number` produced a numberless estimate). `store()` reimplements the vendor package's transaction with `DB::transaction($closure, $attempts)` for real retry parity; the new `storing()` hook allocates automatically when `estimate_number` is omitted, preserves an explicit one verbatim, and derives company identity only from `api_user()->company_id` — a submitted `company_id` is never honored (`CreateRequest` has no rule for it, so it cannot even be mass-assigned). |
| `app/Observers/EstimateObserver.php` | `creating()` replaced with a deterministic, anchored derivation of `original_estimate_number`: plain string `str_starts_with()`/`substr()` (never a regex, so prefix/separator values needing regex-escaping are handled for free), strips only a genuine *leading* match, guards against producing an empty suffix, never touches a value the caller already set explicitly (the automatic-allocation case). |

## Rollback

Not applicable in the schema sense (nothing to roll back). Reverting this
phase's application-code changes (a plain `git revert`/checkout of the
files above) returns Estimate to Phase A's end-state behavior with no
database action required.

## Data-profile confirmation

`estimate-numbering-data-profile.md` (taken at the start of this phase,
re-confirmed unchanged by this phase's final `civicdemo` fingerprint —
see `test-report.md` §5): the `estimates` table is empty in `civicdemo`
(0 rows), so there was no historical-duplicate risk to guard against even
if a migration had been needed.
