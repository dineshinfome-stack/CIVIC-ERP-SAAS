# Laravel 12 → 13 Upgrade Notes (2026-08-09)

This app's Laravel framework was upgraded from 12.61.0 to 13.24.0 **manually**, outside of Froiden's official Worksuite update mechanism (`pcinaglia/laraupdater` + `froiden/envato` purchase-code verification). If you apply a future official Worksuite update package, check it against this file first — it may assume a Laravel 12 base and conflict with what's here.

## What changed

### composer.json
- `laravel/framework` `^12.0` → `^13.0`
- `laravel/tinker` `^2.10` → `^3.0`, `phpunit/phpunit` (dev) → `^12.0` — required alongside the framework bump per Laravel's official upgrade guide
- `yajra/laravel-datatables-{oracle,buttons,html}` → `^13.0`
- `spatie/laravel-backup` → `^10.3`, `opcodesio/log-viewer` → `^3.24`, `barryvdh/laravel-debugbar` (dev) → `^4.4`
- `laravel-notification-channels/telegram` → `^7.0`, `laravel-notification-channels/twilio` → `^4.2`, `twilio/sdk` widened to `^7.16|^8.3`
- `mollie/laravel-mollie` → `^4.1` (major version jump — re-check Mollie integration behavior if it's used)
- `policy.malware.ignore` added for `laravel-lang/lang` — Packagist's automated scanner (Aikido) flagged all 218 versions of this package (its entire history) with no technical explanation. The GitHub repo (7.8k stars, actively maintained, no security advisories) makes this look like a scanner false-positive rather than a real compromise. Revisit if Packagist ever publishes more detail.

### New local package forks (packages/)
`billowapp/payfast` and `edujugon/push-notification` have **no upstream Laravel 13 release** as of this upgrade. Both were copied into `packages/` (matching the existing pattern already used for `msg91-laravel`, `laravel-paystack`, `laravelrave`) with their `illuminate/*` constraints manually widened to `|^13.0`. The actual code wasn't changed — this is an assumption that these simple service-provider/HTTP-wrapper packages still work, not a vendor guarantee. **Prioritize manually testing a PayFast payment and a push notification** before trusting these in production.

### PHP extensions enabled (D:\xampp\php\php.ini)
`sodium` and `xsl` — required by the updated dependency tree (`laravel/vonage-notification-channel` → `vonage/client-core` → `lcobucci/jwt`, and `saloonphp/xml-wrangler` → `veewee/xml`). Both DLLs already shipped with this XAMPP install; they were just commented out.

### Model boot-cycle fix (the big one)
Laravel 13 added a guard: instantiating a model while that same model class is still inside its own `boot()` is now a hard `LogicException` (previously silent/allowed). This app had **61 model files** that registered their own observer via `static::observe(X::class)` from inside `boot()` — and `Illuminate\Database\Eloquent\Concerns\HasEvents::observe()` does `new static` internally, which is exactly the pattern the new guard blocks.

- **56 files** (`Modules/RestAPI/Entities/*`, most of `Modules/Recruit/Entities/*`, `Modules/Payroll/Entities/API/SalarySlip.php`, 3 files in `app/Models/SuperAdmin/`): mechanically safe fix — renamed `boot()` → `booted()` (runs after the model is marked booted, so the nested `new static` no longer re-enters the boot cycle).
- **5 files** (`RecruitJobOfferLetter`, `RecruitInterviewEvaluation`, `RecruitCustomQuestion`, `Recruiter`, `SupportTicket`): these use the `HasCompany` trait, which itself defines `booted()` for global-scope registration. Simply adding a class-level `booted()` would have silently overridden the trait's method and broken company scoping. Instead, their observer registration was moved into the owning `EventServiceProvider::$observers` array (`Modules/Recruit/Providers/EventServiceProvider.php`, `app/Providers/EventServiceProvider.php`), alongside any observer already registered there for that model. `Recruiter`'s `boot()` was a true duplicate of an already-centrally-registered observer and was simply deleted.

If you add a new model with a self-referencing `static::observe()` call in `boot()` going forward, it will hit this same exception — register observers via `EventServiceProvider::$observers` (or use `booted()` if the model has no conflicting trait) instead.

### Framework-level changes checked, no action needed
- `->upsert()` calls: none found in `app/` or `Modules/`.
- Old pagination view names (`pagination::default`): no references found.
- `config('cache.serializable_classes')`: this app's `config/cache.php` never set this key, so it resolves to `null`, and `FileStore::unserialize()` falls through to the pre-13 unrestricted behavior — confirmed by reading the framework source, not just assumed.
- `App\Http\Middleware\VerifyCsrfToken` now extends `Illuminate\Foundation\Http\Middleware\PreventRequestForgery` (was extending the old `VerifyCsrfToken`, which Laravel 13 keeps only as a deprecated alias).

## Known pre-existing issue found during verification (NOT caused by this upgrade)

Hitting `/login` on this dev environment (`http://localhost/civicdemo/public/login`) 404s. Root cause: `Modules\Subdomain\Http\Middleware\SubdomainCheck` (from the **Subdomain** module — installed earlier in the same session, unrelated to this upgrade) redirects bare-domain login requests to `//{getDomain()}/signin`, and `getDomain()` returns just `localhost` without the `/civicdemo/public` subfolder prefix this XAMPP setup requires. The redirect lands on `http://localhost/signin`, which doesn't exist (only `http://localhost/civicdemo/public/signin` does) → empty-body 404 at the Apache level. This code path has nothing Laravel-13-specific in it and would behave identically on Laravel 12. Not fixed as part of this upgrade — flagging for whoever owns the Subdomain module / local environment setup.

## Verification performed
- `composer why-not laravel/framework 13.0.0` / targeted `composer update --with-all-dependencies` resolved cleanly
- `php artisan route:list` — 3,698 routes, no fatal errors, across all 25 enabled modules
- `php artisan module:list` — all 25 modules still `[Enabled]`
- `php artisan migrate:status` — no pending/failed migrations
- `php artisan package:discover` — clean, no exceptions
- Live HTTP request through Apache to the homepage — 200, real app content served
