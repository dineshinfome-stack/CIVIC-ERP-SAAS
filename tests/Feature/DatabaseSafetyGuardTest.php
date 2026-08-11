<?php

namespace Tests\Feature;

use App\Support\Testing\DatabaseSafetyGuard;
use App\Support\Testing\UnsafeTestDatabaseException;
use Tests\TestCase;

/**
 * Phase A Task 6 (docs/erp/phase-a/test-environment.md): proves
 * DatabaseSafetyGuard actually rejects every unsafe configuration named in
 * the task, and accepts the one real, approved configuration this
 * repository uses. Pure config/env inspection - no real database
 * connection is opened by the guard itself, so these run fast and need no
 * database trait.
 */
class DatabaseSafetyGuardTest extends TestCase
{
    private ?string $originalAppEnvValue = null;
    private bool $hadAppEnvSet = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hadAppEnvSet = getenv('APP_ENV') !== false;
        $this->originalAppEnvValue = getenv('APP_ENV') ?: null;
    }

    protected function tearDown(): void
    {
        if ($this->hadAppEnvSet) {
            putenv('APP_ENV=' . $this->originalAppEnvValue);
        } else {
            putenv('APP_ENV');
        }

        parent::tearDown();
    }

    private function withMysqlConfig(array $overrides, callable $callback): mixed
    {
        $original = config('database.connections.mysql');
        config(['database.connections.mysql' => array_merge($original, $overrides)]);

        try {
            return $callback();
        } finally {
            config(['database.connections.mysql' => $original]);
        }
    }

    public function test_it_accepts_the_approved_civicdemo_test_configuration(): void
    {
        $failures = $this->withMysqlConfig(
            ['database' => 'civicdemo_test', 'host' => 'localhost'],
            fn () => DatabaseSafetyGuard::check('mysql')
        );

        $this->assertSame([], $failures, 'The approved civicdemo_test/localhost configuration must pass every check: ' . implode(' | ', $failures));
    }

    public function test_ensure_safe_to_destroy_does_not_throw_for_the_approved_configuration(): void
    {
        $this->withMysqlConfig(['database' => 'civicdemo_test', 'host' => 'localhost'], function () {
            DatabaseSafetyGuard::ensureSafeToDestroy('mysql');
            $this->assertTrue(true, 'No exception means the approved configuration passed.');

            return null;
        });
    }

    public function test_it_rejects_the_real_civicdemo_database(): void
    {
        $failures = $this->withMysqlConfig(
            ['database' => 'civicdemo', 'host' => 'localhost'],
            fn () => DatabaseSafetyGuard::check('mysql')
        );

        $this->assertNotSame([], $failures);
        $this->assertTrue(
            (bool) array_filter($failures, fn ($f) => str_contains($f, 'real development database') || str_contains($f, 'does not end with')),
            'Expected a failure naming civicdemo as unsafe - got: ' . implode(' | ', $failures)
        );
    }

    public function test_it_rejects_a_blank_database_name(): void
    {
        $failures = $this->withMysqlConfig(
            ['database' => '', 'host' => 'localhost'],
            fn () => DatabaseSafetyGuard::check('mysql')
        );

        $this->assertNotSame([], $failures);
        $this->assertTrue(
            (bool) array_filter($failures, fn ($f) => str_contains($f, 'blank')),
            'Expected a failure naming the database as blank - got: ' . implode(' | ', $failures)
        );
    }

    public function test_it_rejects_a_non_testing_environment(): void
    {
        putenv('APP_ENV=production');

        $failures = $this->withMysqlConfig(
            ['database' => 'civicdemo_test', 'host' => 'localhost'],
            fn () => DatabaseSafetyGuard::check('mysql')
        );

        $this->assertNotSame([], $failures);
        $this->assertTrue(
            (bool) array_filter($failures, fn ($f) => str_contains($f, 'APP_ENV')),
            'Expected a failure naming APP_ENV - got: ' . implode(' | ', $failures)
        );
    }

    public function test_it_rejects_a_database_without_the_test_suffix(): void
    {
        $failures = $this->withMysqlConfig(
            ['database' => 'some_other_database', 'host' => 'localhost'],
            fn () => DatabaseSafetyGuard::check('mysql')
        );

        $this->assertNotSame([], $failures);
        $this->assertTrue(
            (bool) array_filter($failures, fn ($f) => str_contains($f, "does not end with '_test'")),
            'Expected a failure naming the missing _test suffix - got: ' . implode(' | ', $failures)
        );
    }

    public function test_it_rejects_an_unapproved_host(): void
    {
        $failures = $this->withMysqlConfig(
            ['database' => 'civicdemo_test', 'host' => 'db.some-remote-host.example.com'],
            fn () => DatabaseSafetyGuard::check('mysql')
        );

        $this->assertNotSame([], $failures);
        $this->assertTrue(
            (bool) array_filter($failures, fn ($f) => str_contains($f, 'database host must be one of')),
            'Expected a failure naming the unapproved host - got: ' . implode(' | ', $failures)
        );
    }

    public function test_it_rejects_an_unapproved_connection_name(): void
    {
        $failures = DatabaseSafetyGuard::check('pgsql');

        $this->assertNotSame([], $failures);
        $this->assertTrue(
            (bool) array_filter($failures, fn ($f) => str_contains($f, 'database connection must be one of')),
            'Expected a failure naming the unapproved connection - got: ' . implode(' | ', $failures)
        );
    }

    public function test_it_rejects_a_database_matching_the_real_env_file(): void
    {
        $devEnv = tempnam(sys_get_temp_dir(), 'guard_dev_env_');
        file_put_contents($devEnv, "DB_DATABASE=matches_dev\n");

        try {
            $failures = $this->withMysqlConfig(
                ['database' => 'matches_dev_test', 'host' => 'localhost'],
                fn () => DatabaseSafetyGuard::check('mysql', $devEnv)
            );

            // matches_dev_test != matches_dev, so this specific check should
            // NOT fire - proves the comparison is exact, not a substring
            // match, before testing the real collision below.
            $this->assertFalse(
                (bool) array_filter($failures, fn ($f) => str_contains($f, 'matches this repository')),
                'A merely-similar name must not trigger the dev-database collision check.'
            );
        } finally {
            @unlink($devEnv);
        }

        $devEnv2 = tempnam(sys_get_temp_dir(), 'guard_dev_env_');
        file_put_contents($devEnv2, "DB_DATABASE=exact_match_test\n");

        try {
            $failures = $this->withMysqlConfig(
                ['database' => 'exact_match_test', 'host' => 'localhost'],
                fn () => DatabaseSafetyGuard::check('mysql', $devEnv2)
            );

            $this->assertTrue(
                (bool) array_filter($failures, fn ($f) => str_contains($f, 'matches this repository')),
                'Expected a failure when the resolved database exactly matches the real .env DB_DATABASE - got: ' . implode(' | ', $failures)
            );
        } finally {
            @unlink($devEnv2);
        }
    }

    public function test_it_rejects_stale_cached_configuration_that_disagrees_with_env_testing_on_disk(): void
    {
        $testingEnv = tempnam(sys_get_temp_dir(), 'guard_testing_env_');
        file_put_contents($testingEnv, "DB_DATABASE=civicdemo_test\n");

        try {
            // config() resolves to a DIFFERENT database than .env.testing on
            // disk actually says - exactly what a stale `config:cache`
            // taken before .env.testing was last edited would look like.
            $failures = $this->withMysqlConfig(
                ['database' => 'some_other_test_db_test', 'host' => 'localhost'],
                fn () => DatabaseSafetyGuard::check('mysql', base_path('.env'), $testingEnv)
            );

            $this->assertNotSame([], $failures);
            $this->assertTrue(
                (bool) array_filter($failures, fn ($f) => str_contains($f, 'appears stale')),
                'Expected a failure naming stale configuration - got: ' . implode(' | ', $failures)
            );
        } finally {
            @unlink($testingEnv);
        }
    }

    public function test_ensure_safe_to_destroy_throws_with_every_failing_reason(): void
    {
        try {
            $this->withMysqlConfig(
                ['database' => '', 'host' => 'unapproved-host.example.com'],
                function () {
                    DatabaseSafetyGuard::ensureSafeToDestroy('mysql');

                    return null;
                }
            );
            $this->fail('Expected UnsafeTestDatabaseException.');
        } catch (UnsafeTestDatabaseException $e) {
            // Both the blank-database and unapproved-host checks must be
            // reported together, not just the first one found.
            $this->assertGreaterThanOrEqual(2, count($e->reasons));
        }
    }
}
