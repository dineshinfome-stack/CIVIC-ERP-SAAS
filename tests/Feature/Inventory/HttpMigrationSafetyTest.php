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

    /**
     * A prior version of this file ended with
     * test_civicdemo_remains_unchanged_after_all_http_safety_tests(),
     * which opened a direct read-only connection to civicdemo and
     * asserted its table_count/companies/users/max_batch against
     * numbers hardcoded from one specific point in time (515 tables,
     * batch 39). Removed during the
     * hotfix/phase-1a-inventory-permission-provisioning review: civicdemo
     * is a real, live-deployed database whose legitimate schema and data
     * evolve between sessions (confirmed directly - it was later found
     * at 519 tables/batch 40, a legitimate state change unrelated to any
     * automated test run, which made the hardcoded assertion fail even
     * though nothing was actually wrong). A fixed baseline hardcoded into
     * a portable automated test is not hermetic: it depends on
     * deployment state and, because it ran last in this file, on test
     * execution order too.
     *
     * The actual safety guarantee that test existed to protect -
     * "civicdemo is never mutated as a side effect of anything this
     * suite does" - remains fully covered without it:
     * - every test above proves HTTP requests never execute a real
     *   migrate, via the disposable marker-migration technique, not by
     *   inspecting civicdemo directly;
     * - App\Support\Testing\DatabaseSafetyGuard::ensureSafeToDestroy()
     *   gates every destructive operation in this file (setUp/tearDown
     *   above) and refuses to run against anything but a recognizably
     *   disposable test database;
     * - .env.testing resolving this entire process to civicdemo_test
     *   (not civicdemo) is enforced by phpunit.xml's APP_ENV=testing,
     *   independent of anything in this file;
     * - check_migrate_status() source-level regression guards above
     *   (never calls migrate --force, never calls optimize:clear, never
     *   session-caches) cover the actual mechanism, not just its
     *   civicdemo-specific symptom.
     *
     * A real, read-only civicdemo fingerprint comparison (table_count,
     * companies, users, max_batch, before and after a change) is still
     * the right check when actually deploying or reviewing a change that
     * touches civicdemo - it now lives as an explicit, deliberate,
     * manually-run step in deployment/review documentation instead
     * (docs/erp/phase-1/phase-1a-inventory-permission-provisioning.md
     * §8, and the incident report's own verification steps), not as a
     * hardcoded assertion inside the portable suite every contributor's
     * `php artisan test` run depends on passing.
     */
}
