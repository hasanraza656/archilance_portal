<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chat: remember the sender's own message id (chats.client_id) so a message that is sent twice by a retry (the
 * phone lost the connection after the server had already saved it) is stored only ONCE. Used by the offline
 * outbox of the mobile app. Additive and guarded: safe to run twice, existing rows keep client_id = NULL, and
 * NULLs never collide in the unique index.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('chats') || Schema::hasColumn('chats', 'client_id')) {
            return;
        }
        Schema::table('chats', function (Blueprint $t) {
            $t->string('client_id', 64)->nullable()->after('thread_root_id');
            $t->unique(['sender_id', 'client_id'], 'chats_sender_client_unique');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('chats') && Schema::hasColumn('chats', 'client_id')) {
            Schema::table('chats', function (Blueprint $t) {
                $t->dropUnique('chats_sender_client_unique');
                $t->dropColumn('client_id');
            });
        }
    }
};
