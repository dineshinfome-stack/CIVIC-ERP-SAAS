<?php

namespace Tests\Feature;

use App\Models\MobileAppDownloadSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Phase A Task 6 (docs/erp/phase-a/test-environment.md "Legacy tests"):
 * previously used RefreshDatabase with no seeding - the first test using
 * that trait in a given phpunit process runs a real, unseeded migrate:fresh,
 * wiping every other test's seed data (the admin user/company fixtures most
 * of this suite depends on) for the rest of that process, regardless of
 * execution order. This table needs no schema rebuild to test correctly: it
 * is a genuine app-migration-time singleton (2026_04_15_100000_create_
 * mobile_app_download_settings_table.php inserts its one row directly in
 * up()), already present after the one migrate:fresh the whole suite
 * bootstraps from - DatabaseTransactions (roll back per test, never touch
 * schema) is both sufficient and correct here.
 */
class MobileAppDownloadSettingsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_guest_is_redirected_from_downloads_settings(): void
    {
        $this->get(route('downloads.index'))->assertRedirect();
    }

    public function test_guest_is_redirected_from_app_settings_index(): void
    {
        $this->get(route('app-settings.index'))->assertRedirect();
    }

    public function test_migration_seeds_singleton_download_settings_row(): void
    {
        $this->assertDatabaseCount('mobile_app_download_settings', 1);

        $row = MobileAppDownloadSetting::query()->first();
        $this->assertNotNull($row);
        $this->assertSame(MobileAppDownloadSetting::DEFAULT_APP_IOS, $row->app_ios);
        $this->assertSame(MobileAppDownloadSetting::DEFAULT_APP_ANDROID, $row->app_android);
    }

    public function test_instance_returns_existing_row(): void
    {
        MobileAppDownloadSetting::query()->delete();

        MobileAppDownloadSetting::query()->create([
            'app_ios' => 'https://apps.apple.com/app/example',
            'app_android' => null,
        ]);

        $instance = MobileAppDownloadSetting::instance();

        $this->assertSame('https://apps.apple.com/app/example', $instance->app_ios);
        $this->assertNull($instance->app_android);
    }
}
