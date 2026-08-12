<?php

namespace Tests\Feature\Inventory;

use App\Support\Testing\DatabaseSafetyGuard;
use App\Models\User;
use App\Models\UserAuth;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Phase 1A exit blocker (docs/erp/phase-1/phase-1a-database-incident.md).
 * Proves app/Helper/start.php's check_migrate_status() can never mutate
 * the database as a side effect of an HTTP request - the exact
 * mechanism behind both civicdemo schema-mutation incidents recorded in
 * that document.
 *
 * A disposable, genuinely-pending migration file (a marker table this
 * test creates on disk and removes afterward, never committed) proves
 * the negative directly: if any HTTP request under test ever caused a
 * real `migrate` to run, this marker table would exist and its
 * migration would be recorded as run. Every test but the one explicit
 * "CLI migration still works" test asserts neither happened.
 */
class HttpMigrationSafetyTest extends TestCase
{
    private const MARKER_TABLE = 'zzz_http_migration_safety_marker';
    private const MARKER_MIGRATION_NAME = '9999_12_31_235959_create_http_migration_safety_marker_table';

    private string $markerMigrationPath;

    protected function setUp(): void
    {
        parent::setUp();

        DatabaseSafetyGuard::ensureSafeToDestroy();

        $this->markerMigrationPath = database_path('migrations/' . self::MARKER_MIGRATION_NAME . '.php');

        file_put_contents($this->markerMigrationPath, $this->markerMigrationContents());

        // Belt and braces: make sure this migration is genuinely,
        // provably pending before the test body runs.
        Schema::dropIfExists(self::MARKER_TABLE);
        DB::table('migrations')->where('migration', self::MARKER_MIGRATION_NAME)->delete();
    }

    protected function tearDown(): void
    {
        DatabaseSafetyGuard::ensureSafeToDestroy();

        Schema::dropIfExists(self::MARKER_TABLE);
        DB::table('migrations')->where('migration', self::MARKER_MIGRATION_NAME)->delete();

        if (isset($this->markerMigrationPath) && is_file($this->markerMigrationPath)) {
            unlink($this->markerMigrationPath);
        }

        parent::tearDown();
    }

    private function markerMigrationContents(): string
    {
        return <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zzz_http_migration_safety_marker', function (Blueprint $table) {
            $table->id();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zzz_http_migration_safety_marker');
    }
};

PHP;
    }

    private function assertMarkerStillPending(string $context): void
    {
        $this->assertFalse(
            Schema::hasTable(self::MARKER_TABLE),
            "The disposable marker table must not exist after {$context} - its existence would prove a real migration ran."
        );
        $this->assertFalse(
            DB::table('migrations')->where('migration', self::MARKER_MIGRATION_NAME)->exists(),
            "The disposable marker migration must not be recorded as run after {$context}."
        );
    }

    private function adminUserAuth(): UserAuth
    {
        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        return UserAuth::findOrFail($admin->user_auth_id);
    }

    public function test_pending_migration_plus_ordinary_authenticated_request_does_not_apply_it(): void
    {
        $this->actingAs($this->adminUserAuth());

        $response = $this->get(route('profile-settings.index'));

        $response->assertStatus(503);
        $this->assertMarkerStillPending('an ordinary authenticated GET /');
    }

    public function test_pending_migration_plus_login_route_does_not_apply_it(): void
    {
        // Unauthenticated - exercises Fortify::loginView()'s own
        // checkMigrateStatus() call site, distinct from Controller's.
        //
        // Modules\Subdomain\Http\Middleware\SubdomainCheck runs before
        // Fortify's login view and independently aborts with a custom
        // 325 ("company not found") status unless the request's Host
        // header matches getDomain()'s resolved root domain - which
        // falls back to $_SERVER['SERVER_NAME'] ?? 'worksuite-saas.test'
        // when app.main_domain_name is unset (true in this test
        // environment). This is unrelated, pre-existing, subdomain-
        // routing behavior, not part of what this test is proving -
        // requesting the absolute URL matching that same fallback host
        // lets the request reach Fortify's login view at all, exactly
        // as it would on a real single-tenant install with no
        // subdomain configured.
        $response = $this->get('http://worksuite-saas.test/login');

        $response->assertStatus(503);
        $this->assertMarkerStillPending('an unauthenticated GET to the login route');
    }

    public function test_ajax_and_non_ajax_requests_are_equally_non_mutating(): void
    {
        $this->actingAs($this->adminUserAuth());

        $nonAjax = $this->get(route('profile-settings.index'));
        $ajax = $this->get(route('profile-settings.index'), ['X-Requested-With' => 'XMLHttpRequest']);

        $nonAjax->assertStatus(503);
        $ajax->assertStatus(503);
        $this->assertMarkerStillPending('both an AJAX and a non-AJAX request');
    }

    public function test_clearing_session_and_repeating_request_still_does_not_migrate(): void
    {
        $this->actingAs($this->adminUserAuth());

        $first = $this->get(route('profile-settings.index'));
        $first->assertStatus(503);

        session()->flush();

        $second = $this->get(route('profile-settings.index'));
        $second->assertStatus(503);

        $this->assertMarkerStillPending('a repeated request after the session was cleared');
    }

    public function test_request_returns_the_controlled_maintenance_response(): void
    {
        $this->actingAs($this->adminUserAuth());

        $response = $this->get(route('profile-settings.index'));

        $response->assertStatus(503);

        $jsonResponse = $this->get(route('profile-settings.index'), ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $jsonResponse->assertStatus(503);
        $jsonResponse->assertJsonStructure(['message']);
    }

    public function test_migrate_check_command_remains_read_only(): void
    {
        $exitCode = Artisan::call('migrate:check');

        // Non-zero confirms migrate:check itself correctly observed the
        // pending marker migration - i.e. this test's premise is real,
        // not a false positive from a broken check.
        $this->assertNotSame(0, $exitCode);
        $this->assertMarkerStillPending('running migrate:check directly');
    }

    public function test_explicit_guarded_cli_migration_still_works_against_civicdemo_test(): void
    {
        DatabaseSafetyGuard::ensureSafeToDestroy();

        $relativePath = 'database/migrations/' . self::MARKER_MIGRATION_NAME . '.php';

        $exitCode = Artisan::call('migrate', [
            '--path' => $relativePath,
            '--realpath' => false,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertTrue(Schema::hasTable(self::MARKER_TABLE), 'An explicit, deliberate CLI migrate must still work.');

        // This test intentionally applies the marker migration, so it
        // must also intentionally reverse it before finishing - every
        // other test in this class assumes it stays pending.
        Artisan::call('migrate:rollback', [
            '--path' => $relativePath,
            '--realpath' => false,
            '--force' => true,
        ]);

        $this->assertFalse(Schema::hasTable(self::MARKER_TABLE));
    }

    public function test_check_migrate_status_source_never_calls_migrate_force(): void
    {
        $functionBody = $this->extractCheckMigrateStatusSource();

        $this->assertStringNotContainsString("Artisan::call('migrate',", $functionBody);
        $this->assertStringNotContainsString('Artisan::call("migrate",', $functionBody);
        $this->assertStringContainsString("Artisan::call('migrate:check')", $functionBody, 'The read-only pending check itself must remain present.');
    }

    public function test_check_migrate_status_source_never_calls_optimize_clear(): void
    {
        $functionBody = $this->extractCheckMigrateStatusSource();

        $this->assertStringNotContainsString('optimize:clear', $functionBody);
    }

    public function test_check_migrate_status_source_never_caches_a_result_in_session(): void
    {
        // Regression guard for the stale-session bypass fixed in this
        // review (docs/erp/phase-1/phase-1a-database-incident.md
        // §"stale session"): a session-cached result would let a
        // session established before a deployment keep skipping the
        // check after new migrations land mid-session. The full
        // behavioral proof is
        // test_a_clean_session_does_not_survive_a_migration_introduced_mid_session()
        // below - this is a source-level guard against the specific
        // pattern regressing, not the primary evidence.
        $functionBody = $this->extractCheckMigrateStatusSource();

        $this->assertStringNotContainsString('session()->has(', $functionBody);
        $this->assertStringNotContainsString("session(['check_migrate_status'", $functionBody);
        $this->assertStringNotContainsString('session([\'check_migrate_status\'', $functionBody);
    }

    public function test_a_clean_session_does_not_survive_a_migration_introduced_mid_session(): void
    {
        // This class's shared setUp() always pre-creates the marker
        // migration file (every other test in this file wants it
        // pending from the start) - this test is the opposite shape: it
        // needs to start genuinely clean and introduce the migration
        // partway through, so it undoes setUp()'s marker file first.
        if (is_file($this->markerMigrationPath)) {
            unlink($this->markerMigrationPath);
        }
        $this->assertSame(0, Artisan::call('migrate:check'), 'Precondition failed: no migration should be pending before step 1.');

        $this->actingAs($this->adminUserAuth());

        // Every request in this test is AJAX - not because AJAX vs
        // non-AJAX matters to check_migrate_status() itself (proven
        // elsewhere in this file to be treated identically), but to
        // sidestep a separate, pre-existing, unrelated testing-
        // environment limitation: AccountBaseController only sets
        // $currentRouteName (read by the full-page sidebar layout)
        // when app()->runningInConsole() is false, which is never true
        // under `php artisan test` regardless of the route hit -
        // reproducible against the pre-existing, unrelated
        // taxes.index route too, so it is not specific to this
        // controller or to Phase 1A. The AJAX branch of
        // ProfileSettingController::index() returns Reply::dataOnly()
        // and never renders that layout at all, which is what every
        // other "must succeed" assertion in this file already relies on.
        $ajaxHeaders = ['X-Requested-With' => 'XMLHttpRequest'];

        // Step 1: first request, genuinely no pending migrations - succeeds normally.
        $first = $this->get(route('profile-settings.index'), $ajaxHeaders);
        $first->assertOk();

        // Step 2: the same session is reused for every subsequent call
        // in this test (Laravel's test HTTP client carries session
        // cookies across calls within one test method) - nothing here
        // re-authenticates or starts a fresh session.

        // Step 3: a new migration "lands" mid-session - simulated by
        // writing this test's own disposable marker migration file to
        // disk right now, after the first request already succeeded.
        file_put_contents($this->markerMigrationPath, $this->markerMigrationContents());

        // Step 4: the very next request from that same, already-
        // established session must still fail closed.
        $second = $this->get(route('profile-settings.index'), $ajaxHeaders);
        $second->assertStatus(503);

        // Step 5: the marker migration must still be genuinely unapplied.
        $this->assertMarkerStillPending('a request from a session that was already established before the migration was introduced');

        // Step 6: an operator applies it deliberately via CLI...
        $relativePath = 'database/migrations/' . self::MARKER_MIGRATION_NAME . '.php';
        $exitCode = Artisan::call('migrate', [
            '--path' => $relativePath,
            '--realpath' => false,
            '--force' => true,
        ]);
        $this->assertSame(0, $exitCode);
        $this->assertTrue(Schema::hasTable(self::MARKER_TABLE));

        // ...and the very next request, still the same session, recovers
        // normally with no manual session/cache clear required.
        $third = $this->get(route('profile-settings.index'), $ajaxHeaders);
        $third->assertOk();

        // This test intentionally applies the marker migration, so it
        // must also intentionally reverse it before finishing.
        Artisan::call('migrate:rollback', [
            '--path' => $relativePath,
            '--realpath' => false,
            '--force' => true,
        ]);
        $this->assertFalse(Schema::hasTable(self::MARKER_TABLE));
    }

    private function extractCheckMigrateStatusSource(): string
    {
        $source = file_get_contents(app_path('Helper/start.php'));
        $this->assertNotFalse($source);

        $start = strpos($source, 'function check_migrate_status()');
        $this->assertNotFalse($start, 'Could not locate check_migrate_status() in app/Helper/start.php.');

        $end = strpos($source, "if (!function_exists('countries'))", $start);
        $this->assertNotFalse($end, 'Could not locate the end boundary of check_migrate_status().');

        return substr($source, $start, $end - $start);
    }

    public function test_civicdemo_remains_unchanged_after_all_http_safety_tests(): void
    {
        $fingerprint = $this->readCivicdemoFingerprint();

        if ($fingerprint === null) {
            $this->markTestSkipped('Could not open a direct read-only connection to civicdemo to verify its fingerprint.');
        }

        $this->assertSame(515, $fingerprint['table_count'], 'civicdemo table_count must remain at the restored baseline.');
        $this->assertSame(1, $fingerprint['companies'], 'civicdemo companies count must remain at the restored baseline.');
        $this->assertSame(3, $fingerprint['users'], 'civicdemo users count must remain at the restored baseline.');
        $this->assertSame(0, $fingerprint['invoices']);
        $this->assertSame(0, $fingerprint['payments']);
        $this->assertSame(39, $fingerprint['max_batch'], 'civicdemo migrations table max batch must remain at the restored baseline (39) - a value of 40 would mean Phase 1A migrations were silently re-applied.');
    }

    /**
     * Opens a direct, read-only PDO connection to civicdemo using the
     * real .env (not .env.testing/config()) - deliberately independent
     * of whatever connection this test process itself is using, so this
     * check is meaningful even if Laravel's own config were somehow
     * wrong. Read-only: SELECT COUNT/MAX queries only, never executed
     * through Laravel's query builder or any connection that could be
     * mistaken for a destructive-operation target.
     */
    private function readCivicdemoFingerprint(): ?array
    {
        $envPath = base_path('.env');

        if (!is_file($envPath) || !is_readable($envPath)) {
            return null;
        }

        $contents = file_get_contents($envPath);
        $read = function (string $key) use ($contents): ?string {
            if (!preg_match('/^' . preg_quote($key, '/') . '=(.*)$/m', $contents, $matches)) {
                return null;
            }

            return trim($matches[1], " \t\n\r\0\x0B\"'");
        };

        $database = $read('DB_DATABASE');
        $host = $read('DB_HOST');
        $port = $read('DB_PORT') ?? '3306';
        $username = $read('DB_USERNAME');
        $password = $read('DB_PASSWORD') ?? '';

        if ($database !== 'civicdemo' || $host === null || $username === null) {
            return null;
        }

        try {
            $pdo = new \PDO(
                "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
                $username,
                $password,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable $e) {
            return null;
        }

        $scalar = function (string $sql) use ($pdo) {
            $statement = $pdo->query($sql);

            return $statement === false ? null : $statement->fetchColumn();
        };

        return [
            'table_count' => (int) $scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'),
            'companies' => (int) $scalar('SELECT COUNT(*) FROM companies'),
            'users' => (int) $scalar('SELECT COUNT(*) FROM users'),
            'invoices' => (int) $scalar('SELECT COUNT(*) FROM invoices'),
            'payments' => (int) $scalar('SELECT COUNT(*) FROM payments'),
            'max_batch' => (int) $scalar('SELECT COALESCE(MAX(batch), 0) FROM migrations'),
        ];
    }
}
