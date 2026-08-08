<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Doctrine DBAL mis-reads the ENUM default when renameColumn() introspects these
        // columns (produces an invalid quoted default like '''no'''), so the renames below
        // use raw SQL instead. Every step is guarded so a partially-applied run can resume.
        if (!Schema::hasColumn('performance_settings', 'meeting_slack_notification')) {
            Schema::table('performance_settings', function (Blueprint $table) {
                $table->enum('meeting_slack_notification', ['yes', 'no'])->default('no')->after('send_email_notification');
            });
        }
        if (!Schema::hasColumn('performance_settings', 'meeting_push_notification')) {
            Schema::table('performance_settings', function (Blueprint $table) {
                $table->enum('meeting_push_notification', ['yes', 'no'])->default('no')->after('meeting_slack_notification');
            });
        }
        if (!Schema::hasColumn('performance_settings', 'meeting_email_notification')) {
            Schema::table('performance_settings', function (Blueprint $table) {
                $table->enum('meeting_email_notification', ['yes', 'no'])->default('no')->after('meeting_push_notification');
            });
        }

        if (Schema::hasColumn('performance_settings', 'send_slack_notification') && !Schema::hasColumn('performance_settings', 'objective_slack_notification')) {
            DB::statement("ALTER TABLE performance_settings CHANGE send_slack_notification objective_slack_notification ENUM('yes','no') NOT NULL DEFAULT 'no'");
        }
        if (Schema::hasColumn('performance_settings', 'send_push_notification') && !Schema::hasColumn('performance_settings', 'objective_push_notification')) {
            DB::statement("ALTER TABLE performance_settings CHANGE send_push_notification objective_push_notification ENUM('yes','no') NOT NULL DEFAULT 'no'");
        }
        if (Schema::hasColumn('performance_settings', 'send_email_notification') && !Schema::hasColumn('performance_settings', 'objective_email_notification')) {
            DB::statement("ALTER TABLE performance_settings CHANGE send_email_notification objective_email_notification ENUM('yes','no') NOT NULL DEFAULT 'no'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('performance_settings', function (Blueprint $table) {
            $table->renameColumn('objective_slack_notification', 'send_slack_notification');
            $table->renameColumn('objective_push_notification', 'send_push_notification');
            $table->renameColumn('objective_email_notification', 'send_email_notification');

            $table->dropColumn('meeting_slack_notification');
            $table->dropColumn('meeting_push_notification');
            $table->dropColumn('meeting_email_notification');
        });
    }

};
