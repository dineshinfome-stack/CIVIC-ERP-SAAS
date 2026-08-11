# Phase A.1 — Final Report

## 1. Status

**Complete.** Every migration/tenant-isolation/concurrency/regression
check required by the original prompt passes. No commit, push, merge, or
Phase 1 work was started, per explicit instruction.

## 2. Branch and starting state

`feature/erp-phase-a1-estimate-numbering`, branched from `main` after
Phase A merged via PR #2 (`401ae29`). Preconditions (guarded test
database, `DatabaseSafetyGuard`, clean working tree at start, etc.) were
confirmed before any work began.

## 3. Executive summary

Estimate was the one document type Phase A deliberately deferred. This
phase closed that gap:

- **Web creation** (`app/Http/Controllers/EstimateController.php`): now
  allocates via `DocumentNumberService` inside a
  `RECOMMENDED_RETRY_ATTEMPTS`-bounded transaction, exactly like the six
  document types Phase A migrated.
- **REST API creation** (`Modules/RestAPI/Http/Controllers/EstimateController.php`):
  previously had *no* numbering logic at all — an omitted `estimate_number`
  produced a numberless estimate. Brought into scope by explicit
  review-gate decision; now allocates automatically when omitted,
  preserves an explicit value verbatim, and derives company identity only
  from the authenticated API user, never from client input.
- **Numbering-mode inference**: the old `is_numeric()`-based guess (unsafe
  — the field is user-editable, so a genuine manual numeric value was
  indistinguishable from "not yet allocated") was replaced with an
  explicit `number_mode=automatic|manual` contract, validated server-side.
- **Observer parsing**: `EstimateObserver::creating()`'s naive
  `str_replace()`-based prefix stripping was replaced with anchored,
  non-regex `str_starts_with()`/`substr()` parsing, with an empty-suffix
  guard and no re-derivation of an already-set value.
- **A genuine audit error in Phase A's own documentation was found and
  corrected**: the Estimate unique constraint was recorded as global; it
  was always company-scoped. No schema migration was needed as a result —
  the constraint already provided the necessary guarantee.
- **A genuine, pre-existing authentication defect was found and fixed**:
  `Modules\RestAPI\Http\Middleware\AuthMiddleware` crashed on every real
  invocation because `App\Models\User` didn't declare
  `Illuminate\Contracts\Auth\Authenticatable` despite already satisfying
  it structurally. Initially recorded as an out-of-scope finding with a
  test-only workaround (`withoutMiddleware()` + reflection); on review,
  since Phase A.1 deliberately brought the REST API path into scope, that
  path could not be called complete while its own tests bypassed real
  authentication. Explicitly authorized, investigated, and fixed with a
  one-line, minimal correction — see `known-issues.md` for the full
  root-cause evidence, the fix, and the audit performed before applying
  it.

## 4. Review-gate corrections applied

The review gate's seven decision blocks (constraint correction, REST API
scope inclusion, explicit `number_mode` contract, observer behavior,
transaction boundary, sequence initialization, required tests) were all
implemented as directed. No destructive historical normalization was
required or performed — `original_estimate_number` for an unparseable
value is preserved verbatim, per instruction, never zeroed.

## 5. Files changed

**Application code:**

| File | Change |
|---|---|
| `app/Services/DocumentNumberService.php` | `TYPE_ESTIMATE` constant, `LEGACY_SOURCES` entry, `format()` case |
| `app/Http/Requests/StoreEstimate.php` | `number_mode` contract in `prepareForValidation()`/`rules()` |
| `app/Http/Controllers/EstimateController.php` | `store()` — transactional allocation, manual-conflict handling |
| `Modules/RestAPI/Http/Controllers/EstimateController.php` | `store()` reimplementation + new `storing()` hook |
| `app/Observers/EstimateObserver.php` | Anchored `deriveOriginalEstimateNumber()` |
| `resources/views/estimates/ajax/create.blade.php` | `number_mode` toggle UI |
| `resources/lang/eng/modules.php` | Two new language keys |
| `app/Models/User.php` | Added `implements AuthenticatableContract` (one line, already-imported contract) — the authentication correction, see §11 |

**Test infrastructure:**

| File | Change |
|---|---|
| `tests/Feature/EstimateNumberingIntegrationTest.php` | New, 14 tests |
| `tests/Feature/EstimateObserverParsingTest.php` | New, 14 tests |
| `tests/Feature/EstimateApiNumberingTest.php` | New, 7 tests — real middleware stack, no bypass |
| `tests/Feature/RestApiAuthenticationTest.php` | New, 11 tests — the authentication-layer proof (§11) |
| `tests/Feature/EstimateNumberingConcurrencyTest.php` | New, 2 tests (real multi-process) |
| `tests/Feature/TenantScopedUniqueConstraintsTest.php` | Extended, +3 tests |
| `tests/Support/create_estimate_process.php` | New, concurrency-test child process |
| `phpunit.xml` | +1 line, `memory_limit=1024M` (needed once enough feature-test classes load in one process; matches Phase A's documented manual-run recommendation; confirmed still necessary after the authentication correction added another test class) |

**Documentation:**

New: `docs/erp/phase-a1/{README,estimate-numbering-audit,estimate-numbering-data-profile,migration-plan,test-report,known-issues,final-report}.md` + `estimate-numbering-inventory.json`.

Corrected in place (history preserved, SUPERSEDED notes, nothing
deleted): `docs/erp/phase-a/{numbering-inventory.json,numbering-audit.md,numbering-design.md,final-report.md}` — see `README.md`'s "Phase A documentation corrected this phase" section for the exact edits.

No `database/migrations/*.php` file was added or changed — see
`migration-plan.md` for why.

## 6. Migration

None needed. `estimates_estimate_number_company_id_unique` already existed
and was already company-scoped; verified directly by `TenantScopedUniqueConstraintsTest`'s
new tests, not assumed. See `migration-plan.md`.

## 7. Tenant isolation

- Web path: unaffected structurally (already company-scoped via
  `CompanyScope`/`$this->company`); the new transaction wrapping and
  `number_mode` contract do not change tenant attribution.
- REST API path: company identity is derived exclusively from
  `api_user()->company_id` (the authenticated user's own record) —
  `CreateRequest` has no `company_id` rule, so one cannot even be
  mass-assigned via `fill()`. Proven directly by
  `EstimateApiNumberingTest::test_a_submitted_company_id_can_never_override_the_authenticated_tenant`.
- `TenantScopedUniqueConstraintsTest`'s new tests prove two companies can
  independently use the same `estimate_number`, and the same company
  cannot duplicate one.

## 8. Concurrency

`EstimateNumberingConcurrencyTest` proves, under real OS-level process
contention (8 parallel processes): all concurrently-allocated
`estimate_number`/`original_estimate_number` values are distinct, both
in each process's own report and at the database level; a stale
client-side suggestion two racing users both saw has no effect once real
contention occurs (the automatic path never reads it). Deadlock-retry and
nested-transaction contract proofs are generic and document-type-agnostic
(`DocumentNumberServiceConcurrencyTest`/`DocumentNumberServiceNestedTransactionTest`,
from Phase A) — not duplicated per document type; `TYPE_ESTIMATE` reuses
the identical `allocate()` code path those tests already cover.

## 9. Regression

Full repository suite (`php artisan test`, no filter) run twice, after
the authentication correction: **269 passed, 1 skipped, 0 failed, 699
assertions, both runs identical.** The one skip is pre-existing and
environment-specific (mysql client not on this shell's `PATH`), unrelated
to this phase. Full detail, including the combined 63-test estimate +
auth focused run, in `test-report.md`.

## 10. `civicdemo` integrity

Fingerprint (`table_count`, `companies`, `users`, `invoices`, `payments`,
`approx_total_rows`, `last_update_time`) is byte-identical before and
after this phase's entire test run, and matches the value recorded at the
end of Phase A (`2026-08-11 05:00:41`). No write of any kind touched
`civicdemo` at any point. Full values in `test-report.md` §5.

## 11. Authentication defect: discovered, investigated, and fixed

`Modules\RestAPI\Http\Middleware\AuthMiddleware` crashed with a `TypeError`
on every real invocation: it translates a Sanctum-authenticated `UserAuth`
into a `Modules\RestAPI\Entities\User`, then calls `Auth::setUser()` on
it — but `App\Models\User` (which that class extends) used the
`Illuminate\Auth\Authenticatable` trait without declaring
`Illuminate\Contracts\Auth\Authenticatable`, the interface
`Auth::setUser()`'s underlying guards strictly type-check against.

A dedicated test (`RestApiAuthenticationTest`, authenticating through the
real, unmodified `['auth:sanctum', 'api.auth']` middleware group, no
bypass) reproduced the crash and captured its full stack trace, confirming
from real execution: Sanctum authenticates a `UserAuth`, `AuthMiddleware`
translates it correctly, and `Auth::setUser()` rejects the translated
object. Before applying any fix, `Illuminate\Contracts\Auth\Authenticatable`'s
7 required methods were confirmed already provided by the trait
`App\Models\User` already used. A codebase-wide audit found no code
relying on `App\Models\User` *not* implementing the contract (full
evidence in `known-issues.md` §5).

**Fix applied**: `class User extends BaseModel implements
AuthenticatableContract` — one line, reusing the contract import already
present and unused at the top of the file, matching the pattern
`App\Models\UserAuth` already followed correctly. No change to guards,
token handling, providers, or `AuthMiddleware` itself.

`EstimateApiNumberingTest.php`'s bypass (`withoutMiddleware()` +
`ReflectionProperty`) was removed; it now authenticates via
`Sanctum::actingAs()` alone through the real middleware. Full
root-cause evidence, the fix, the audit, and verification results are in
`known-issues.md`.

## 12. `git diff --check`

Clean. Only benign LF→CRLF warnings on Windows.

## 13. Working-tree scope

`git status --short` shows exactly the files listed in §5 — nothing
unexpected, no stray temp files, no secrets, no dumps.

## 14. Commit status

**No commit has been created at any point in this phase.** All changes
described here exist only as uncommitted working-tree modifications and
new files, ready for review.

## 15. Recommended next step

A `Phase 1` task, scoped and reviewed separately — not started here, per
instruction.

## 16. Verification commands, for reproduction

```
git branch --show-current
git status --short
git diff --check
php artisan migrate:status
php artisan test --filter="Estimate|RestApiAuthentication"
php artisan test
php artisan test
PATH="/d/xampp/mysql/bin:$PATH" mysql -u root civicdemo -e "SELECT ... "  # test-report.md §5
```

## 17. Explicitly out of scope, unchanged this phase

Everything Phase A already covered (Invoice, Order, Credit Note, Purchase
Order, Purchase Bill, Vendor Credit numbering; atomic posting;
idempotency; the guarded test database); the Indian GST module; warehouse/
inventory features. None of these were touched.

## 18. Sign-off

Every migration, tenant-isolation, concurrency, and regression check
required by the original Phase A.1 prompt passes, confirmed by commands
actually run and their exact output — not assumed. Ready for review.
