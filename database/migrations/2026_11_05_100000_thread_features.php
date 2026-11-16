<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Project chat and task comments: emoji reactions on their messages, and the read markers behind the unread badges.
 *
 * Additive and guarded: safe to run twice, touches no existing data, and the old screens and the Android app never read
 * this table. The portal works without it (messages then simply have no reactions).
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('thread_reactions')) {
            Schema::create('thread_reactions', function (Blueprint $t) {
                $t->id();
                $t->string('kind', 20);            // project_chat | task_comment
                $t->unsignedBigInteger('message_id');
                $t->unsignedBigInteger('user_id');
                $t->string('reaction', 16);
                $t->timestamps();
                $t->unique(['kind', 'message_id', 'user_id'], 'thread_reactions_one_per_user');
                $t->index(['kind', 'message_id'], 'thread_reactions_message');
            });
        }

        // Where each person has read up to in each thread (job chat / task comments, internal or shared): drives the unread badges.
        if (!Schema::hasTable('thread_reads')) {
            Schema::create('thread_reads', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->string('kind', 20);               // project_chat | task_comment
                $t->unsignedBigInteger('context_id'); // the project or the task
                $t->unsignedTinyInteger('scope');     // 0 internal, 1 shared with the customer
                $t->unsignedBigInteger('last_read_id')->default(0);
                $t->timestamps();
                $t->unique(['user_id', 'kind', 'context_id', 'scope'], 'thread_reads_one_per_user');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
