<?php

namespace Tests\Support;

use App\Support\Testing\DatabaseSafetyGuard;

/**
 * Phase 1B review-gate correction #2 (docs/erp/phase-1b/review-gate-report.md
 * "Atomicity proof"). Lets a test force InventoryPostingService to fail at a
 * specific, named point inside an already-open DB::transaction() - after the
 * movement row is inserted but before positions are touched, between the two
 * legs of a transfer/reversal group, etc. - so the test can prove the entire
 * transaction rolls back with zero partial state, not just that validation
 * rejects before anything is written.
 *
 * Cannot be activated in production, by two independent barriers:
 *
 * 1. arm() calls DatabaseSafetyGuard::ensureSafeToDestroy() first, every
 *    time - it throws immediately unless the active connection is a
 *    recognizably disposable `_test`-suffixed database (never `civicdemo`)
 *    under APP_ENV=testing. A production process cannot arm this class.
 * 2. Every call site in InventoryPostingService guards the call with
 *    `app()->environment('testing')` before referencing this class at all,
 *    so the reference is never evaluated - and never needs to be, because
 *    this class lives under tests/Support/, mapped only by composer's
 *    `autoload-dev` (see composer.json). A production install built with
 *    `composer install --no-dev` has no autoload entry for the `Tests\`
 *    namespace at all; the class does not exist to be loaded.
 *
 * Single-shot: firing disarms immediately, so one arm() call can never
 * affect more than the one transaction attempt it targets, even though
 * InventoryPostingService's own DB::transaction() calls pass a retry count.
 * (In practice this is moot for the fault itself: PostingFaultInjectedException
 * is not a QueryException, so Laravel's transaction retry logic - which only
 * retries on a recognized deadlock QueryException - never catches or retries
 * it; the exception propagates out of DB::transaction() on the first pass.)
 */
class PostingFaultInjector
{
    private static ?string $armedPoint = null;

    public static function armAt(string $point): void
    {
        DatabaseSafetyGuard::ensureSafeToDestroy();

        self::$armedPoint = $point;
    }

    public static function disarm(): void
    {
        self::$armedPoint = null;
    }

    public static function maybeFail(string $point): void
    {
        if (self::$armedPoint === null || self::$armedPoint !== $point) {
            return;
        }

        self::$armedPoint = null;

        throw new PostingFaultInjectedException("Injected test fault at posting checkpoint '{$point}'.");
    }
}
