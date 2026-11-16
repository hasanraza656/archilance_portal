<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetings: a small preview picture (thumbnail) for each recording, shown on the Meetings page.
 *
 * Additive and guarded: safe to run twice, touches no existing data. The portal works without it (meetings then show a
 * neutral placeholder instead of a picture).
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('calls') && !Schema::hasColumn('calls', 'recording_thumb')) {
            Schema::table('calls', function (Blueprint $t) {
                $t->string('recording_thumb', 500)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
