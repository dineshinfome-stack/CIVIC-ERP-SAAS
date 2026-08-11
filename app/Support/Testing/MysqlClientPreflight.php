<?php

namespace App\Support\Testing;

use Symfony\Component\Process\ExecutableFinder;

/**
 * Phase A Task 6 (docs/erp/phase-a/test-environment.md "Schema dump
 * behavior"): this repository's `migrate:fresh` depends on the `mysql` CLI
 * client being on PATH - `database/schema/mysql-schema.dump` exists, so
 * Laravel's schema-dump fast path shells out to `mysql` to load it before
 * running any migrations newer than the dump (see Illuminate\Database\
 * Schema\MySqlSchemaState). If that binary is missing, `migrate:fresh` has
 * ALREADY dropped and recreated the database (that step needs no external
 * binary) by the time the load fails - leaving a genuinely empty
 * disposable database with no schema and no clear signal why, unless
 * something checks for the binary FIRST, before `migrate:fresh` ever runs.
 *
 * This class only checks; it never modifies PATH or attempts to locate a
 * fallback installation on its own - the fix is always for the developer
 * to add their MySQL client's `bin` directory to PATH (documented in
 * test-environment.md), not for this repository to guess where XAMPP/MySQL
 * happens to be installed on a given machine.
 */
class MysqlClientPreflight
{
    private const CANDIDATE_NAMES = ['mysql', 'mysql.exe'];

    /** Common local install locations to suggest in the error message - never searched automatically, only named as a hint. */
    private const COMMON_WINDOWS_HINTS = [
        'D:\\xampp\\mysql\\bin',
        'C:\\xampp\\mysql\\bin',
        'C:\\Program Files\\MySQL\\MySQL Server 8.0\\bin',
    ];

    public static function isAvailable(): bool
    {
        return self::resolvePath() !== null;
    }

    public static function resolvePath(): ?string
    {
        $finder = new ExecutableFinder();

        foreach (self::CANDIDATE_NAMES as $name) {
            $path = $finder->find($name);

            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    public static function schemaDumpExists(): bool
    {
        return is_file(database_path('schema/mysql-schema.dump'));
    }

    /**
     * A clear, actionable message for a human - not just "not found."
     */
    public static function missingClientMessage(): string
    {
        $hints = implode("\n    - ", self::COMMON_WINDOWS_HINTS);

        return <<<MSG
        The 'mysql' CLI client was not found on PATH.

        This repository's migrate:fresh depends on it: database/schema/mysql-schema.dump
        exists, and Laravel loads that dump via the mysql client before running any newer
        migrations. Without it, migrate:fresh would drop and recreate the database and then
        fail to load the schema - leaving a disposable database that is empty, not freshly
        migrated.

        Add your MySQL/MariaDB client's bin directory to PATH before running migrate:fresh
        or test-db:rebuild. Common locations on this kind of local XAMPP setup:
            - {$hints}

        Example (Git Bash): PATH="/d/xampp/mysql/bin:\$PATH" php artisan test-db:rebuild --seed
        MSG;
    }
}
