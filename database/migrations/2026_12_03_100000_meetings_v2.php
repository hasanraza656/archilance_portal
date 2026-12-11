<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetings v2: shareable meeting links (scheduled or instant), invitations by email, guests who join with just a name,
 * and recordings kept on the call server for a limited time.
 *
 *  - calls: when the meeting is (scheduled_at / duration_min / timezone), what it is about, who was emailed, whether
 *    outsiders may join, where the recording is stored (recording_store: vps | onedrive) and when it is deleted.
 *  - call_guests: people who joined a meeting link without an Archilance account.
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('calls')) {
            $add = [
                'scheduled_at' => fn (Blueprint $t) => $t->timestamp('scheduled_at')->nullable(),
                'duration_min' => fn (Blueprint $t) => $t->unsignedSmallInteger('duration_min')->nullable(),
                'timezone' => fn (Blueprint $t) => $t->string('timezone', 64)->nullable(),
                'description' => fn (Blueprint $t) => $t->text('description')->nullable(),
                'invite_emails' => fn (Blueprint $t) => $t->text('invite_emails')->nullable(), // JSON list
                'invite_seq' => fn (Blueprint $t) => $t->unsignedSmallInteger('invite_seq')->default(0), // calendar update counter
                'guests_allowed' => fn (Blueprint $t) => $t->boolean('guests_allowed')->default(true),
                'recording_store' => fn (Blueprint $t) => $t->string('recording_store', 10)->nullable(), // vps | onedrive
                'recording_expires_at' => fn (Blueprint $t) => $t->timestamp('recording_expires_at')->nullable(),
            ];
            foreach ($add as $column => $define) {
                if (!Schema::hasColumn('calls', $column)) {
                    Schema::table('calls', fn (Blueprint $t) => $define($t));
                }
            }
        }

        if (!Schema::hasTable('call_guests')) {
            Schema::create('call_guests', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('call_id');
                $t->string('name', 80);
                $t->string('email', 190)->nullable();
                $t->string('ip', 45)->nullable();
                $t->string('status', 10)->default('joined'); // joined | left
                $t->timestamp('joined_at')->nullable();
                $t->timestamp('left_at')->nullable();
                $t->timestamps();
                $t->index(['call_id', 'status'], 'call_guests_call_status');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
