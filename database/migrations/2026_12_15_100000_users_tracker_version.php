<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The desktop tracker version each person last started a session with (the tracker sends it with every
 * session start), and when. Shown to admins on the Employees list next to the version from daily reports.
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 * On production run the same change by hand:
 *   ALTER TABLE users ADD tracker_version VARCHAR(40) NULL, ADD tracker_version_seen_at DATETIME NULL;
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }
        Schema::table('users', function (Blueprint $t) {
            if (!Schema::hasColumn('users', 'tracker_version')) {
                $t->string('tracker_version', 40)->nullable();
            }
            if (!Schema::hasColumn('users', 'tracker_version_seen_at')) {
                $t->dateTime('tracker_version_seen_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        // intentionally left empty: never drop data
    }
};
