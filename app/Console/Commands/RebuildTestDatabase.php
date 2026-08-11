<?php

namespace App\Console\Commands;

use App\Support\Testing\DatabaseSafetyGuard;
use App\Support\Testing\MysqlClientPreflight;
use App\Support\Testing\UnsafeTestDatabaseException;
use Illuminate\Console\Command;

/**
 * Phase A Task 6 (docs/erp/phase-a/test-environment.md): the ONE supported
 * way to rebuild the disposable test database from scratch. Wraps
 * `migrate:fresh` (optionally `--seed`) with, in order:
 *
 * 1. DatabaseSafetyGuard::ensureSafeToDestroy() - refuses to run against
 *    anything that doesn't look like a disposable civicdemo_test-shaped
 *    database. Never reaches migrate:fresh if this fails.
 * 2. MysqlClientPreflight - refuses to run if the `mysql` CLI client isn't
 *    on PATH, since this repository's migrate:fresh depends on it to load
 *    database/schema/mysql-schema.dump (see that class's docblock). Also
 *    never reaches migrate:fresh if this fails - the whole point is that
 *    migrate:fresh's own DROP DATABASE step must never run if the schema
 *    load that comes after it is doomed to fail.
 *
 * Only once both preflight checks pass does this command actually call
 * migrate:fresh - so a missing PATH entry or a misconfigured connection
 * produces a clear, actionable error instead of a silently empty database.
 */
class RebuildTestDatabase extends Command
{
    protected $signature = 'test-db:rebuild {--seed : Also run database seeders after migrating} {--force : Required in production-like environments - has no effect here since the safety guard already refuses non-testing environments}';

    protected $description = 'Guarded migrate:fresh for the disposable test database - refuses to run unless the safety guard and mysql-client preflight both pass';

    public function handle(): int
    {
        $this->info('Running database safety guard...');

        try {
            DatabaseSafetyGuard::ensureSafeToDestroy();
        } catch (UnsafeTestDatabaseException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Safety guard passed.');

        $this->info('Checking for the mysql CLI client (required to load database/schema/mysql-schema.dump)...');

        if (MysqlClientPreflight::schemaDumpExists() && !MysqlClientPreflight::isAvailable()) {
            $this->error(MysqlClientPreflight::missingClientMessage());

            return self::FAILURE;
        }

        $this->info('mysql client check passed.');

        $database = config('database.connections.' . config('database.default') . '.database');
        $this->info("Rebuilding disposable database [{$database}]...");

        $exitCode = $this->call('migrate:fresh', array_filter([
            '--seed' => $this->option('seed'),
        ]));

        if ($exitCode !== self::SUCCESS) {
            $this->error('migrate:fresh failed - see output above.');

            return $exitCode;
        }

        $this->info("Database [{$database}] rebuilt successfully" . ($this->option('seed') ? ' and seeded.' : '.'));

        return self::SUCCESS;
    }
}
