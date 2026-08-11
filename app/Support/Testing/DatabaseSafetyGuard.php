<?php

namespace App\Support\Testing;

/**
 * Phase A Task 6 (docs/erp/phase-a/test-environment.md): the single,
 * shared safety gate every destructive test-database operation in this
 * repository must pass through before it is allowed to run - PHPUnit's own
 * base TestCase, every `tests/Support/*.php` child-process concurrency
 * script, and the guarded `test-db:rebuild` artisan command all call
 * `ensureSafeToDestroy()` (or `check()` directly, for the command's own
 * richer reporting) before touching migrations, truncation, schema
 * loading, or `RefreshDatabase`.
 *
 * Deliberately does NOT open a database connection itself - every check
 * here is a pure inspection of environment variables and Laravel's
 * resolved config, so it is fast, side-effect-free, and safe to call
 * before anything that could actually touch data. This also makes it
 * fully unit-testable (see tests/Unit/DatabaseSafetyGuardTest.php)
 * without a real database connection.
 *
 * Never relies on `.env.testing`/`phpunit.xml` alone (per this task's
 * explicit instruction) - it re-reads the raw `.env.testing` and `.env`
 * files directly at check time, independent of whatever Laravel's
 * `config()` currently holds, specifically to catch the case where
 * `php artisan config:cache` baked in stale values that no longer match
 * either file on disk.
 */
class DatabaseSafetyGuard
{
    /**
     * Connection names this repository actually configures for a
     * destructive test run. Intentionally a small, explicit allow-list -
     * not "whatever config('database.default') happens to resolve to."
     */
    public const APPROVED_CONNECTIONS = ['mysql'];

    /** Hosts a disposable test database is allowed to live on - local only, never a remote/shared server. */
    public const APPROVED_HOSTS = ['127.0.0.1', 'localhost'];

    /** The real, non-disposable development database - never a valid target for a destructive test operation, however it's spelled. */
    public const FORBIDDEN_DATABASE_NAMES = ['civicdemo'];

    public const REQUIRED_SUFFIX = '_test';

    /**
     * Throws UnsafeTestDatabaseException (with every failing reason listed,
     * not just the first) if any check fails. Call this - not check()
     * directly - immediately before any destructive operation.
     */
    public static function ensureSafeToDestroy(?string $connectionName = null): void
    {
        $failures = self::check($connectionName);

        if ($failures !== []) {
            throw new UnsafeTestDatabaseException($failures);
        }
    }

    /**
     * Phase 1A database-incident follow-up (docs/erp/phase-1/
     * phase-1a-database-incident.md §4): every concurrency child process
     * must print/verify its resolved environment and database before
     * writing, not just pass a silent guard check - a printed line in
     * the process's own output is a visible, per-run audit trail, not
     * something that has to be reconstructed after the fact from
     * database timestamps and web server logs the way that incident
     * had to be. Call this immediately after ensureSafeToDestroy()
     * passes, and print/log its result before any write.
     *
     * @return array{connection: string|null, database: string|null, host: string|null, app_env: string}
     */
    public static function resolvedEnvironmentSummary(?string $connectionName = null): array
    {
        $connectionName ??= self::configValue('database.default');

        return [
            'app_env' => self::rawAppEnv(),
            'connection' => $connectionName,
            'database' => $connectionName !== null ? self::configValue("database.connections.{$connectionName}.database") : null,
            'host' => $connectionName !== null ? self::configValue("database.connections.{$connectionName}.host") : null,
        ];
    }

    /**
     * @param string|null $devEnvPath Override for the real .env file - test-only, defaults to base_path('.env').
     * @param string|null $testingEnvPath Override for .env.testing - test-only, defaults to base_path('.env.testing').
     * @return string[] Human-readable failure reasons - empty means safe.
     */
    public static function check(
        ?string $connectionName = null,
        ?string $devEnvPath = null,
        ?string $testingEnvPath = null
    ): array {
        $devEnvPath ??= base_path('.env');
        $testingEnvPath ??= base_path('.env.testing');
        $failures = [];

        $rawAppEnv = self::rawAppEnv();
        $resolvedAppEnv = self::resolvedAppEnv();

        if ($rawAppEnv !== 'testing') {
            $failures[] = "The raw APP_ENV environment variable must be 'testing' (was " . var_export($rawAppEnv, true) . ').';
        }

        if ($resolvedAppEnv !== null && $resolvedAppEnv !== 'testing') {
            $failures[] = "Laravel's resolved application environment must be 'testing' (was " . var_export($resolvedAppEnv, true) . '). A mismatch against the raw APP_ENV variable above usually means stale cached configuration (run `php artisan config:clear`).';
        }

        $connectionName ??= self::configValue('database.default');

        if ($connectionName === null || !in_array($connectionName, self::APPROVED_CONNECTIONS, true)) {
            $failures[] = 'The resolved database connection must be one of [' . implode(', ', self::APPROVED_CONNECTIONS) . '] (was ' . var_export($connectionName, true) . ').';

            // Nothing further can be safely inspected without a known connection.
            return $failures;
        }

        $database = self::configValue("database.connections.{$connectionName}.database");
        $host = self::configValue("database.connections.{$connectionName}.host");

        if ($database === null || trim((string) $database) === '') {
            $failures[] = 'The resolved database name is blank.';
        } else {
            $database = trim((string) $database);

            if (in_array(strtolower($database), array_map('strtolower', self::FORBIDDEN_DATABASE_NAMES), true)) {
                $failures[] = "The resolved database name '{$database}' is the real development database, not a disposable test database.";
            }

            if (!str_ends_with($database, self::REQUIRED_SUFFIX)) {
                $failures[] = "The resolved database name '{$database}' does not end with '" . self::REQUIRED_SUFFIX . "'.";
            }

            $devDatabase = self::rawEnvValue($devEnvPath, 'DB_DATABASE');

            if ($devDatabase !== null && $devDatabase !== '' && strtolower($devDatabase) === strtolower($database)) {
                $failures[] = "The resolved database name '{$database}' matches this repository's own .env DB_DATABASE - it looks like the real development/production database, not a disposable one.";
            }

            $staleConfigReason = self::detectStaleCachedConfig($database, $testingEnvPath);

            if ($staleConfigReason !== null) {
                $failures[] = $staleConfigReason;
            }
        }

        if ($host === null || trim((string) $host) === '' || !in_array($host, self::APPROVED_HOSTS, true)) {
            $failures[] = "The resolved database host must be one of [" . implode(', ', self::APPROVED_HOSTS) . '] (was ' . var_export($host, true) . ').';
        }

        return $failures;
    }

    private static function rawAppEnv(): string
    {
        $value = getenv('APP_ENV');

        if ($value === false) {
            $value = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? '';
        }

        return (string) $value;
    }

    /** Null when the framework isn't booted yet (e.g. called very early) - treated as "unknown," not a failure on its own. */
    private static function resolvedAppEnv(): ?string
    {
        if (!function_exists('app')) {
            return null;
        }

        try {
            $app = app();
        } catch (\Throwable $e) {
            return null;
        }

        if (!$app->bound('env')) {
            return null;
        }

        return $app->environment();
    }

    private static function configValue(string $key): mixed
    {
        if (!function_exists('config')) {
            return null;
        }

        try {
            return config($key);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Reads DB_DATABASE directly out of a raw .env-style file, bypassing
     * Laravel's config entirely - used both to catch a test database that
     * matches the real dev database (reading the real .env) and to detect
     * stale cached config (reading .env.testing and comparing against
     * config()'s resolved value).
     */
    private static function rawEnvValue(string $path, string $key): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        if (!preg_match('/^' . preg_quote($key, '/') . '=(.*)$/m', $contents, $matches)) {
            return null;
        }

        return trim($matches[1], " \t\n\r\0\x0B\"'");
    }

    /**
     * If `.env.testing` on disk disagrees with what config() currently
     * resolves to, the running process has stale configuration - most
     * commonly a `config:cache` taken before `.env.testing` was last
     * edited. A test run must never trust a stale, possibly-wrong database
     * name.
     */
    private static function detectStaleCachedConfig(string $resolvedDatabase, string $testingEnvPath): ?string
    {
        $envTestingDatabase = self::rawEnvValue($testingEnvPath, 'DB_DATABASE');

        if ($envTestingDatabase === null || $envTestingDatabase === '') {
            return null;
        }

        if (strtolower($envTestingDatabase) !== strtolower($resolvedDatabase)) {
            return "Resolved database '{$resolvedDatabase}' does not match .env.testing's DB_DATABASE '{$envTestingDatabase}' - configuration appears stale (run `php artisan config:clear`) or a cached config file is overriding .env.testing.";
        }

        return null;
    }
}
