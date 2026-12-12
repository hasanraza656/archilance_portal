<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks an idle row that the heartbeat watchdog (app:check-heart-beat) closed when it auto-closed
 * a silent session. Such an end is a GUESS (the session's last known activity), so when the
 * tracker comes back and reports the real idle "end", that row is extended to it.
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('session_time_adjustments')) {
            return;
        }
        if (!Schema::hasColumn('session_time_adjustments', 'closed_by_watchdog')) {
            Schema::table('session_time_adjustments', function (Blueprint $t) {
                $t->boolean('closed_by_watchdog')->default(false);
            });
        }
    }

    public function down(): void
    {
        // intentionally left empty: never drop data
    }
};
