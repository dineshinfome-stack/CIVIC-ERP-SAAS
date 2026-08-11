<?php

namespace App\Support\Testing;

/**
 * Thrown by DatabaseSafetyGuard::ensureSafeToDestroy() - see that class's
 * docblock. Carries every failing check, not just the first, so a
 * developer sees the whole picture in one run rather than fixing checks
 * one at a time.
 */
class UnsafeTestDatabaseException extends \RuntimeException
{
    /** @param string[] $reasons */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct(
            "Refusing to run a destructive database operation - this does not look like a safe, disposable test database:\n - " . implode("\n - ", $reasons)
        );
    }
}
