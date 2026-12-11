<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A second email address for notifications (for people whose main work email is not receiving mail), plus the day the
 * person last pressed "Not now" on the reminder, so the reminder shows once a day at most.
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }
        if (!Schema::hasColumn('users', 'secondary_email')) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('secondary_email', 190)->nullable();
            });
        }
        if (!Schema::hasColumn('users', 'secondary_email_skipped_on')) {
            Schema::table('users', function (Blueprint $t) {
                $t->date('secondary_email_skipped_on')->nullable();
            });
        }
    }

    public function down(): void
    {
        // intentionally left empty: never drop data
    }
};
