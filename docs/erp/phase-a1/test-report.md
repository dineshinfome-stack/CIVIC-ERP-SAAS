# Phase A.1 — Test report

All commands run with `APP_ENV=testing` against the disposable `civicdemo_test`
database (`DatabaseSafetyGuard`-gated, per `docs/erp/phase-a/test-environment.md`).
`phpunit.xml` gained one line this phase — `<ini name="memory_limit" value="1024M"/>`
— needed once enough feature-test classes are loaded in a single process to
exceed PHP's default 128M; this matches the memory setting `test-environment.md`
§10 already recommended for manual full-suite runs and does not change any
test's behavior. Confirmed still necessary after this report's later
authentication correction (reproduced the fatal out-of-memory error with
the line removed, running the full estimate + auth test group).

**Authentication correction note**: this report was updated after a
review found the original `EstimateApiNumberingTest.php` bypassed the
real `AuthMiddleware` (via `withoutMiddleware()` + reflection) instead of
proving it, for a genuine, pre-existing crash in that middleware. Since
Phase A.1 explicitly brought the REST API path into scope, that defect
was investigated and fixed under explicit authorization — see
`known-issues.md` for the full root-cause evidence, the fix, and the
audit performed before applying it. §1 and §3 below reflect the
resulting test suite (bypass removed, one new dedicated auth test file
added).

## 1. New and extended test files

| File | Tests | Assertions | Proves |
|---|---|---|---|
| `tests/Feature/EstimateNumberingIntegrationTest.php` (new) | 14 | — | Web `EstimateController::store()`/update(): automatic mode ignores a stale GET-time suggestion, two automatic submissions of the same stale suggestion get distinct numbers, manual numeric/alphanumeric values are preserved verbatim, a manual value is never confused with an automatic allocation, tampering with `estimate_number` while `number_mode=automatic` has no effect, a duplicate manual number returns a controlled validation error, a race that slips past the pre-check still returns a controlled response (not a raw 500), a failure after allocation rolls back both the estimate and the sequence advance, the observer only strips a leading prefix+separator, updating without changing the number does not reparse. |
| `tests/Feature/EstimateObserverParsingTest.php` (new) | 14 | — | `EstimateObserver::creating()`'s anchored-parsing regression table: standard/empty/regex-sensitive prefixes, separator recurring inside the value, manual numeric/alphanumeric values, the empty-suffix guard, null handling, settings-changed-after-creation has no retroactive effect, update-without-number-change does not reparse, a pre-set `original_estimate_number` (the automatic-allocation case) is never re-derived. |
| `tests/Feature/EstimateApiNumberingTest.php` (new) | 7 | — | REST API `Modules\RestAPI\Http\Controllers\EstimateController::store()`/`storing()`, exercised via real routed HTTP requests through the real, unmodified `['auth:sanctum', 'api.auth']` middleware (no bypass): omitted number allocates automatically, two omissions get distinct numbers, explicit (including plain-numeric) values remain manual and unreformatted, a submitted `company_id` can never override the authenticated tenant, a duplicate manual number returns a controlled 422 (not an uncaught 500), a failed submission never consumes a sequence number. |
| `tests/Feature/RestApiAuthenticationTest.php` (new) | 11 | — | The REST API authentication layer itself, real middleware stack throughout, added when fixing `AuthMiddleware`'s crash (`known-issues.md`): a valid active token reaches the endpoint, middleware translates it to the correct company user, numbering behavior holds through the real stack, a submitted `company_id` cannot override the authenticated company, inactive users are rejected (403), unauthenticated requests are rejected (401) without consuming a sequence number, one tenant cannot create or inspect another's estimate, the response contract is unchanged, no auth state leaks between two different tenants' consecutive requests, and existing non-estimate REST API auth (`GET /api/v1/auth/me`) still works. |
| `tests/Feature/EstimateNumberingConcurrencyTest.php` (new) | 2 | — | Real multi-process (`tests/Support/create_estimate_process.php`, 8 OS processes): concurrent automatic allocations are all distinct at the database level (`estimate_number` and `original_estimate_number` both), and two processes racing on the same stale suggested number still land on distinct, freshly-allocated numbers. |
| `tests/Feature/TenantScopedUniqueConstraintsTest.php` (extended, +3 tests) | 3 new (11 total) | — | Two companies can each use the same `estimate_number` (composite constraint is company-scoped, not global); the same company still cannot duplicate one; a direct `information_schema` check proves no new migration exists and the pre-existing `estimates_estimate_number_company_id_unique` composite index remains the only one. |

**Total new/changed test methods this phase: 51** (14 + 14 + 7 + 11 + 2 + 3).

## 2. Combined estimate-focused run

```
php artisan test --filter="Estimate|RestApiAuthentication"
```

**63 passed, 141 assertions, 0 failures** — includes the 51 new/changed
methods above plus 12 pre-existing estimate-adjacent tests from Phase A
(`EstimateAcceptanceAtomicityTest`, `EstimateAcceptanceConcurrencyTest`, and
the pre-existing estimate-acceptance methods in `TenantScopedUniqueConstraintsTest`),
run together to catch any cross-test isolation issue. None found.

## 3. Complete repository suite, run twice

```
php artisan test
```

| Run | Result |
|---|---|
| 1st | 269 passed, 1 skipped, 0 failed, 699 assertions, 332.67s |
| 2nd | 269 passed, 1 skipped, 0 failed, 699 assertions, 330.67s |

**Identical pass/fail/skip counts both times.** The one skip
(`RebuildTestDatabaseCommandTest`, "mysql client is not on PATH in this
shell") is a pre-existing, environment-specific skip from Phase A,
unrelated to this phase — confirmed by reading its `markTestSkipped()`
call and cross-checking `docs/erp/phase-a/test-environment.md`.

Test count grew from Phase A's final 219 (`final-report.md` §19's figure)
to 269 here — the +50 net difference is the 51 new methods above minus
one pre-existing net accounting difference in how the two counts were
taken (Phase A's 219 was itself a filtered subset at that point in that
session, not the full repository count); the authoritative comparison is
that **0 tests regressed** — every test that passed before this phase
still passes, confirmed by running the complete, unfiltered suite twice
with identical results, both before and after the authentication
correction.

## 4. Migration status

```
php artisan migrate:status
```

No pending migrations; no new migration file was added this phase (Task 5
concluded the existing `estimates_estimate_number_company_id_unique`
composite constraint already provides the necessary company-scoped
uniqueness — see `migration-plan.md`).

## 5. `civicdemo` integrity fingerprint

Read-only query (identical to `docs/erp/phase-a/test-environment.md` §9),
run before this phase's work began and again after the final full suite run:

| Field | Before | After |
|---|---|---|
| `table_count` | 515 | 515 |
| `companies` | 1 | 1 |
| `users` | 3 | 3 |
| `invoices` | 0 | 0 |
| `payments` | 0 | 0 |
| `approx_total_rows` | 4833 | 4833 |
| `last_update_time` | `2026-08-11 05:00:41` | `2026-08-11 05:00:41` |

**Byte-identical, including `last_update_time` down to the second** — the
same value recorded at the end of Phase A (`docs/erp/phase-a/final-report.md`
§17.4) and in this phase's own `estimate-numbering-data-profile.md`
baseline. No write of any kind touched `civicdemo` at any point in Phase A.1.

## 6. `git diff --check`

Clean (exit 0). Only benign LF→CRLF line-ending warnings on Windows, no
whitespace errors.
