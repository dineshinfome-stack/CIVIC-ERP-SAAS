# Phase A.1 — Authentication defect discovered and resolved

**Status: Resolved, as a prerequisite correction within Phase A.1.**

Originally recorded here as "known issue, out of scope" after being
discovered while building `tests/Feature/EstimateApiNumberingTest.php`
(Task 6a). On review, since Phase A.1 deliberately brought the REST API
estimate-creation path into scope, that path could not be declared
complete while its own tests bypassed the real authentication middleware
instead of proving it. The user explicitly authorized a narrowly scoped
correction; this document now records the full investigation trail —
original discovery, root-cause evidence, the fix, the audit performed
before applying it, and the tests that prove it — nothing below has been
deleted, only extended.

## 1. What was found

`Modules\RestAPI\Http\Middleware\AuthMiddleware::resolveApiUser()`
translates the Sanctum-authenticated `UserAuth` model into the
corresponding `Modules\RestAPI\Entities\User` record, then calls
`Auth::setUser($apiUser)` so the rest of the request (`api_user()`, used
throughout `Modules/RestAPI`) sees the translated user:

```php
if ($apiUser && method_exists($user, 'currentAccessToken')) {
    $apiUser->withAccessToken($user->currentAccessToken());
    Auth::setUser($apiUser);   // <-- TypeError
}
```

`Auth::setUser()` forwards to the current guard's `setUser(Authenticatable
$user)`, which is strictly typed against
`Illuminate\Contracts\Auth\Authenticatable`. `$apiUser` is
`Modules\RestAPI\Entities\User`, which extends `App\Models\User`. That
class *used* the `Illuminate\Auth\Authenticatable` trait (line ~212 of
`app/Models/User.php`) but its class declaration never added `implements
\Illuminate\Contracts\Auth\Authenticatable` — unlike `App\Models\UserAuth`,
which correctly declares that interface. Using the trait alone satisfies
none of PHP's type system; the interface must be declared explicitly.

## 2. Root-cause evidence — captured failure, before the fix

A dedicated test (`tests/Feature/RestApiAuthenticationTest.php`) was
written to authenticate through the **real, unmodified, routed**
`['auth:sanctum', 'api.auth']` middleware group — `Sanctum::actingAs()`
only seeds the incoming token's identity (Laravel's own documented
mechanism for simulating a Sanctum-authenticated request), nothing more.
Run against the code as it stood before this correction, it reproduced
the crash on every request through a real token:

```
FAILED  Tests\Feature\RestApiAuthenticationTest > a valid active user auth token reaches the estimate endpoint
  Expected response status code [200] but received 500.

TypeError: Illuminate\Auth\RequestGuard::setUser(): Argument #1 ($user) must be of type
Illuminate\Contracts\Auth\Authenticatable, Modules\RestAPI\Entities\User given, called in
.../vendor/laravel/framework/src/Illuminate/Auth/AuthManager.php on line 348

Stack trace:
#0 .../Illuminate/Auth/AuthManager.php(348): Illuminate\Auth\RequestGuard->setUser(Object(Modules\RestAPI\Entities\User))
#1 .../Illuminate/Support/Facades/Facade.php(364): Illuminate\Auth\AuthManager->__call('setUser', Array)
#2 Modules/RestAPI/Http/Middleware/AuthMiddleware.php(46): Illuminate\Support\Facades\Facade::__callStatic('setUser', Array)
#3 Modules/RestAPI/Http/Middleware/AuthMiddleware.php(18): Modules\RestAPI\Http\Middleware\AuthMiddleware->resolveApiUser(Object(Modules\RestAPI\Entities\UserAuth))
#4 .../Illuminate/Pipeline/Pipeline.php(219): Modules\RestAPI\Http\Middleware\AuthMiddleware->handle(...)
#5 app/Http/Middleware/Authenticate.php(79): Illuminate\Pipeline\Pipeline->{closure}(...)
#6 .../Illuminate/Pipeline/Pipeline.php(219): App\Http\Middleware\Authenticate->handle(Object(Illuminate\Http\Request), Object(Closure), 'sanctum')
```

This stack trace confirms, from real execution rather than inspection
alone, all three required facts:

1. **Sanctum authenticates a `UserAuth`** — frame #6, `App\Http\Middleware\Authenticate->handle(..., 'sanctum')`, the real route middleware, genuinely ran and passed a `sanctum`-guard-resolved identity down the pipeline.
2. **`AuthMiddleware` translates it to `Modules\RestAPI\Entities\User`** — frame #3, `resolveApiUser(Object(Modules\RestAPI\Entities\UserAuth))`, called with exactly that translation input.
3. **`Auth::setUser()` rejects the translated object** — frame #0/#1/#2, the `TypeError` fires inside `RequestGuard::setUser()` because `Modules\RestAPI\Entities\User` (passed as frame #0's argument) does not satisfy `Authenticatable`.

## 3. Confirming the trait already satisfies the contract

Before applying any fix, `Illuminate\Contracts\Auth\Authenticatable`'s
7 required methods were compared directly against
`Illuminate\Auth\Authenticatable` (the trait `App\Models\User` already
uses):

| Contract method | Provided by the trait? |
|---|---|
| `getAuthIdentifierName()` | Yes |
| `getAuthIdentifier()` | Yes |
| `getAuthPasswordName()` | Yes |
| `getAuthPassword()` | Yes |
| `getRememberToken()` | Yes |
| `setRememberToken($value)` | Yes |
| `getRememberTokenName()` | Yes |

All 7 are already implemented (the trait also provides an 8th method,
`getAuthIdentifierForBroadcasting()`, not required by the interface).
`App\Models\User` structurally satisfies the contract in full — the only
thing missing was the `implements` declaration itself. This is also
exactly the pattern `App\Models\UserAuth` already follows correctly
(`use Authenticatable, ...; ... implements AuthenticatableContract, ...`) —
the two imports `AuthenticatableContract`, `AuthorizableContract`, and
`CanResetPasswordContract` were already present, unused, at the top of
`app/Models/User.php`, consistent with this being an omission rather than
a deliberate design choice.

## 4. The fix

```php
// app/Models/User.php
-class User extends BaseModel
+class User extends BaseModel implements AuthenticatableContract
```

One line. `AuthenticatableContract` is the import already present at
`app/Models/User.php:17` (`use Illuminate\Contracts\Auth\Authenticatable as
AuthenticatableContract;`) — no new import, no change to guards, token
handling, providers, or `AuthMiddleware` itself. Nothing about the
translation logic changed; the object it was already correctly
constructing simply now satisfies the type the framework requires it to be.

## 5. Audit: does anything rely on `App\Models\User` *not* implementing the contract?

Searched the full codebase (`app/`, `Modules/`, `tests/`) for
`instanceof Authenticatable`, `Contracts\Auth\Authenticatable`, and every
`Auth::setUser(`/`Auth::login(`/`->login(` call site:

- `App\Http\Controllers\LoginController::checkCode()`'s `Auth::login($user)` — `$user` there is `UserAuth::findOrFail(...)`, never `App\Models\User`. Unaffected.
- `App\Http\Controllers\{RegisterController,SuperAdmin\FrontendController}`'s `Auth::login(...)` calls — all pass `UserAuth`-family instances (traced by variable origin). Unaffected.
- `Modules\RestAPI\Http\Middleware\OptionalSanctumAuth::handle()` also calls `Auth::setUser($user)`, but `$user` there is `Auth::guard('sanctum')->user()` — already whatever Sanctum's own guard resolved (a `UserAuth`-family `Authenticatable`), never the translated `Modules\RestAPI\Entities\User`. This call was never broken and is unaffected by the fix.
- `Modules/RestAPI/start.php`'s `api_user()` checks `is_a($user, '\App\Models\User')` — a class-name string check, not an interface check; unaffected by `User` now also implementing an interface.
- No code anywhere branches on `$someUser instanceof \Illuminate\Contracts\Auth\Authenticatable` to distinguish `App\Models\User` from another type — the only two matches for that interface check are `app/Models/User.php`'s own new declaration and `app/Models/UserAuth.php`'s pre-existing one.
- A duplicate, unregistered copy of both `AuthMiddleware` and `OptionalSanctumAuth` exists under `Modules/UniversalBundle/Modules/RestAPI/Http/Middleware/` — confirmed, by the stack trace in §2 (frame #3 names `Modules\RestAPI\Http\Middleware\AuthMiddleware`, not the `UniversalBundle` copy) and by grepping route/service-provider registrations, that this bundle copy is not wired into any active route. Not touched.

**Evidence found: nothing in this codebase relies on `App\Models\User` failing to implement `Authenticatable`.** The fix has no other call site to break.

## 6. Test-file changes

- `tests/Feature/EstimateApiNumberingTest.php` no longer uses
  `withoutMiddleware()`, `ReflectionProperty`, or any guard mutation — it
  authenticates via `Sanctum::actingAs()` alone and goes through the real,
  unmodified `['auth:sanctum', 'api.auth']` group for every request. One
  design note carried over from the removed workaround: `Sanctum::actingAs()`
  is called inside each test method rather than in `setUp()`, because one
  test creates a second, unrelated company, and `CompanyObserver`'s own
  internal currency-seeding queries are `HasCompany`-scoped — doing that
  while already "authenticated" would incorrectly filter those internal
  queries to the wrong tenant. This is ordinary test sequencing, not a
  bypass of anything under test.
- `tests/Feature/RestApiAuthenticationTest.php` (new): the dedicated
  authentication-layer proof — valid/inactive/unauthenticated tokens,
  middleware translation to the correct company user, tenant isolation
  (one tenant cannot create or inspect another's estimate), no
  authentication state leaking between two different tenants'
  consecutive requests, the response contract, and that existing
  non-estimate REST API authentication (`GET /api/v1/auth/me`) still
  works. See that file's class docblock for the full list and mechanism.
  Two non-bypass, real-world-accurate design choices were required and
  are documented directly in that file: no `session(['user' => ...])`
  pinning (a real REST client sends no session at all — `user()`/`company()`
  correctly fall through to `auth()->id()`, now populated per-request by
  the fixed middleware), and a `session()->flush()` between two different
  tenants' requests within one test method (Laravel's test session
  otherwise persists `company()`'s own caching side effect across
  `postJson()` calls in ways two genuinely independent real requests
  never would).

## 7. `phpunit.xml`'s `memory_limit` change

Kept. Genuinely necessary, not related to this correction: running the
full estimate-focused test group (11+ classes) or the complete suite in
one PHPUnit process exceeds PHP's default 128M once enough feature-test
classes are loaded together — confirmed by reproducing the fatal
out-of-memory error with the line removed. `docs/erp/phase-a/test-environment.md`
§10 already recommended `memory_limit=1024M` for manual full-suite runs;
this only makes that requirement reproducible for anyone running
`php artisan test`/`vendor/bin/phpunit` without remembering to pass it
manually.

## 8. Verification

- `tests/Feature/RestApiAuthenticationTest.php`: 11/11 passing, real middleware stack throughout.
- `tests/Feature/EstimateApiNumberingTest.php`: 7/7 passing, no bypass.
- Combined estimate + auth run (`--filter="Estimate|RestApiAuthentication"`): 63/63 passing.
- Complete repository suite, run twice: **269 passed, 1 skipped (pre-existing, environment-specific), 0 failed, 699 assertions, both runs identical.**
- `git diff --check`: clean.
- `civicdemo` integrity fingerprint: byte-identical before and after (`last_update_time` unchanged at `2026-08-11 05:00:41`).

See `test-report.md` for the full command list and combined results table.
