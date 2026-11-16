<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Video calls: one row per call / meeting and one row per person invited to it. The audio and video themselves go
 * through the call server (LiveKit); this only remembers who was invited, who joined, and where the recording is.
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('calls')) {
            Schema::create('calls', function (Blueprint $t) {
                $t->id();
                $t->string('code', 24)->unique();
                $t->string('kind', 12)->default('group'); // direct | group | meeting
                $t->string('title', 160)->nullable();
                $t->unsignedBigInteger('host_id');
                $t->unsignedBigInteger('group_id')->nullable(); // chat group the call was started from
                $t->string('status', 12)->default('ringing'); // ringing | live | ended
                $t->boolean('record')->default(true);
                $t->timestamp('started_at')->nullable();
                $t->timestamp('ended_at')->nullable();
                $t->string('recording_state', 12)->default('none'); // none | recording | processing | ready | failed
                $t->string('recording_path', 500)->nullable();
                $t->unsignedBigInteger('recording_size')->nullable();
                $t->unsignedInteger('recording_seconds')->nullable();
                $t->timestamps();
                $t->index(['host_id', 'created_at']);
                $t->index('status');
            });
        }

        if (!Schema::hasTable('call_participants')) {
            Schema::create('call_participants', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('call_id');
                $t->unsignedBigInteger('user_id');
                $t->string('role', 10)->default('member'); // host | cohost | member
                $t->string('status', 10)->default('invited'); // invited | joined | declined | left | missed
                $t->unsignedBigInteger('invited_by')->nullable();
                $t->timestamp('joined_at')->nullable();
                $t->timestamp('left_at')->nullable();
                $t->timestamps();
                $t->unique(['call_id', 'user_id'], 'call_participants_unique');
                $t->index('user_id');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
