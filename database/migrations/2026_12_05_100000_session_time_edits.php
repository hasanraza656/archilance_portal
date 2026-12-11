<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who changed (or auto-corrected) the start / end time of a work session, and what it was before.
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('session_time_edits')) {
            return;
        }
        Schema::create('session_time_edits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('session_id')->index();
            $t->unsignedBigInteger('user_id')->index();          // the employee the session belongs to
            $t->unsignedBigInteger('edited_by')->nullable();      // admin id; null when the server did it itself
            $t->string('source', 20);                             // admin | mcp | guard
            $t->dateTime('old_start')->nullable();
            $t->dateTime('old_end')->nullable();
            $t->dateTime('new_start')->nullable();
            $t->dateTime('new_end')->nullable();
            $t->dateTime('claimed_start')->nullable();            // guard rows: the start the tracker claimed
            $t->string('status', 20)->nullable();                 // guard rows: pending | reviewed
            $t->string('reason', 500)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // intentionally left empty: never drop data
    }
};
