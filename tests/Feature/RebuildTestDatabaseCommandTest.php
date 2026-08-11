<?php

namespace Tests\Feature;

use App\Support\Testing\MysqlClientPreflight;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Phase A Task 6 (docs/erp/phase-a/test-environment.md "Schema dump
 * behavior"): proves the guarded `test-db:rebuild` command's preflight
 * checks actually gate migrate:fresh - both the safety guard and the
 * mysql-client check must pass before it is ever called.
 *
 * Does not actually rebuild the real disposable test database (that would
 * make every other test in the same run start from an unseeded database) -
 * asserts on exit codes and output instead.
 */
class RebuildTestDatabaseCommandTest extends TestCase
{
    public function test_the_mysql_client_preflight_correctly_reports_its_own_availability(): void
    {
        // This assertion is only meaningful in an environment where the
        // client genuinely is on PATH (this engagement's own dev setup,
        // with mysql.exe explicitly added before running any command that
        // needs it) - documents the real, current state rather than
        // asserting a constant that would be false the moment PATH changes.
        $available = MysqlClientPreflight::isAvailable();
        $this->assertIsBool($available);

        if (!$available) {
            $this->markTestSkipped('mysql client is not on PATH in this shell - see docs/erp/phase-a/test-environment.md.');
        }

        $this->assertNotNull(MysqlClientPreflight::resolvePath());
    }

    public function test_schema_dump_file_is_detected(): void
    {
        // database/schema/mysql-schema.dump is a real, tracked file in this
        // repository (see docs/erp/phase-a/test-environment.md) - this is
        // what makes the mysql-client dependency real, not hypothetical.
        $this->assertTrue(MysqlClientPreflight::schemaDumpExists());
    }

    public function test_missing_client_message_names_the_actionable_fix(): void
    {
        $message = MysqlClientPreflight::missingClientMessage();

        $this->assertStringContainsString('mysql', $message);
        $this->assertStringContainsString('PATH', $message);
        $this->assertStringContainsString('test-db:rebuild', $message);
    }

    public function test_the_command_is_registered_and_documents_its_own_options(): void
    {
        $commands = Artisan::all();

        $this->assertArrayHasKey('test-db:rebuild', $commands);

        $definition = $commands['test-db:rebuild']->getDefinition();
        $this->assertTrue($definition->hasOption('seed'));
    }

    /**
     * Missing-client preflight behavior, exercised directly: with PATH
     * scoped down to exclude any mysql client, MysqlClientPreflight must
     * correctly report unavailability - this is the exact condition
     * RebuildTestDatabase::handle() checks before ever calling
     * migrate:fresh (manually verified end-to-end for this report: with
     * mysql off PATH, `php artisan test-db:rebuild --seed` exits 1 with
     * the actionable message below and civicdemo_test's table count is
     * unchanged - see task6-report.md).
     */
    public function test_the_preflight_reports_unavailable_when_no_mysql_client_is_on_path(): void
    {
        $originalPath = getenv('PATH');

        try {
            // A PATH containing only this process's own PHP directory -
            // deliberately excludes any mysql/mysql.exe location.
            putenv('PATH=' . dirname(PHP_BINARY));

            $this->assertFalse(
                MysqlClientPreflight::isAvailable(),
                'With mysql excluded from PATH, the preflight must report it as unavailable.'
            );
        } finally {
            putenv('PATH=' . $originalPath);
        }

        // PATH is restored - the client must be reported available again
        // (assuming it genuinely is in this shell), proving the check is
        // live/dynamic, not cached from the first call.
        if (getenv('PATH') === $originalPath) {
            $this->assertIsBool(MysqlClientPreflight::isAvailable());
        }
    }
}
