# Phase A.1 — Estimate Numbering Safety

Branch: `feature/erp-phase-a1-estimate-numbering`. Branched from `main`
after Phase A merged via PR #2 (`401ae29`).

**Status: Phase A.1 complete.** Estimate is now migrated onto
`DocumentNumberService` on both the web and REST API creation paths, with
an explicit `number_mode=automatic|manual` contract replacing unsafe
`is_numeric()` inference, a deterministic anchored-parsing observer, and
tenant identity on the REST API path derived only from the authenticated
user, never from client input. No schema migration was needed — the
company-scoped uniqueness constraint already existed; Phase A's own audit
had incorrectly recorded it as global, corrected in place this phase.
**A genuine, pre-existing authentication defect was found and fixed** —
`Modules\RestAPI\Http\Middleware\AuthMiddleware` crashed on every real
request because `App\Models\User` didn't declare
`Illuminate\Contracts\Auth\Authenticatable` despite already satisfying it
structurally; a one-line, explicitly authorized correction fixed it, and
the REST API numbering tests now run through the real, unmodified
middleware stack with no bypass. See `known-issues.md`. Full detail in
`final-report.md`. **No commit has been created at any point in this
phase.**

This file is the index for Phase A.1's documentation set. Start with
`final-report.md` for the phase-wide summary.

## Documentation map

| Document | Covers | Status |
|---|---|---|
| [`estimate-numbering-audit.md`](estimate-numbering-audit.md) | From-scratch call-site-by-call-site audit of every Estimate-numbering code path (not trusting Phase A's prior audit, per instruction) — includes the headline correction of Phase A's constraint-scoping error, a walkthrough of all 7 call sites found, and a "ruled out, with evidence" section for everything confirmed out of scope. | Current |
| [`estimate-numbering-inventory.json`](estimate-numbering-inventory.json) | Machine-readable version of the audit, including the `critical_correction` field documenting the constraint error and its fix. | Current |
| [`estimate-numbering-data-profile.md`](estimate-numbering-data-profile.md) | Read-only profiling of `civicdemo`'s actual `estimates` data before any code changed — confirms zero rows, so no historical-duplicate remediation was ever needed. Re-confirmed accurate against this phase's end-of-phase fingerprint (`test-report.md` §5). | Current |
| [`migration-plan.md`](migration-plan.md) | Why no schema migration was needed, the verification tests that prove it, and a file-by-file summary of every application-code change this phase made. | Current |
| [`test-report.md`](test-report.md) | Every new/changed test file with what each proves, the combined estimate-focused run (52/52), the complete repository suite run twice (258 passed/1 skipped both times, identical), the `civicdemo` fingerprint comparison, and `git diff --check`. | Current |
| [`known-issues.md`](known-issues.md) | A genuine, pre-existing authentication defect discovered while building the REST API test, and — since Phase A.1 deliberately brought the REST API path into scope — explicitly authorized and fixed: `Modules\RestAPI\Http\Middleware\AuthMiddleware` crashed on every real invocation because `App\Models\User` used the `Authenticatable` trait without declaring the interface. Documents the captured pre-fix failure, the root-cause evidence, the one-line fix, the audit proving nothing relied on the old (broken) behavior, and the real-middleware tests that now prove it. | Resolved |
| [`final-report.md`](final-report.md) | Phase-wide close-out report (this Task 8 deliverable), matching the required 18-point format. | Current |

## Phase A documentation corrected this phase

Per the review-gate decision, Phase A's own numbering documents contained
a factual error about the Estimate constraint (recorded as global,
actually always company-scoped). Corrected in place with SUPERSEDED notes
— history preserved, nothing deleted:

- `docs/erp/phase-a/numbering-inventory.json` — `db_unique_index` and
  `company_scoped_uniqueness` fields for Estimate rewritten with an
  explanatory SUPERSEDED note.
- `docs/erp/phase-a/numbering-audit.md` — blockquote SUPERSEDED note
  inserted before the Estimate section; inline note after the
  "Company-filtered: no" line.
- `docs/erp/phase-a/numbering-design.md` — paragraph added noting this
  phase's correction and Estimate's migration.
- `docs/erp/phase-a/final-report.md` — §12 remaining-risks bullet
  rewritten with a strikethrough + SUPERSEDED correction; REST API bullet
  updated to note Estimate's API gap was closed this phase.

See `final-report.md` for the full phase-wide narrative.
