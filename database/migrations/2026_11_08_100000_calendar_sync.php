<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calendar sync: one row per connected calendar (Google or Outlook) with its tokens (encrypted) and what the person
 * wants added; and one row per event we put in a calendar, so a change updates it instead of duplicating it.
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('calendar_connections')) {
            Schema::create('calendar_connections', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->string('provider', 10);                    // google | outlook
                $t->string('account_email', 190)->nullable();
                $t->text('access_token')->nullable();          // encrypted
                $t->text('refresh_token')->nullable();         // encrypted
                $t->timestamp('expires_at')->nullable();
                $t->text('prefs')->nullable();                 // JSON: what to add
                $t->string('status', 12)->default('active');   // active | error | revoked
                $t->string('last_error', 300)->nullable();
                $t->timestamp('last_synced_at')->nullable();
                $t->timestamps();
                $t->unique(['user_id', 'provider'], 'calendar_conn_unique');
            });
        }

        if (!Schema::hasTable('calendar_events')) {
            Schema::create('calendar_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('connection_id')->index();
                $t->string('source', 20);                      // interview | project | task | leave
                $t->unsignedBigInteger('source_id');
                $t->string('remote_id', 255);
                $t->string('hash', 40);
                $t->timestamps();
                $t->unique(['connection_id', 'source', 'source_id'], 'calendar_event_unique');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
