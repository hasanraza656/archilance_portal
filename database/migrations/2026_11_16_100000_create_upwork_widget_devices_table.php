<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inbox Glance (Android widget for Upwork unread messages). One row per phone that connected an Upwork account.
 * Tokens and the cached unread list are stored encrypted. Guarded, so it is safe to run twice.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('upwork_widget_devices')) {
            return;
        }
        Schema::create('upwork_widget_devices', function (Blueprint $table) {
            $table->id();
            $table->char('device_hash', 64)->unique();      // sha256 of the secret key the phone holds
            $table->string('status', 20)->default('active'); // active | auth_failed | scope_blocked
            $table->boolean('enabled')->default(true);       // the widget's on/off switch
            $table->text('fcm_token')->nullable();
            $table->text('access_token')->nullable();        // encrypted
            $table->text('refresh_token')->nullable();       // encrypted
            $table->timestamp('token_expires_at')->nullable();
            $table->text('shape')->nullable();               // the message query Upwork accepted (JSON)
            $table->longText('unread')->nullable();          // encrypted JSON: the current unread list
            $table->string('state_hash', 40)->nullable();    // fingerprint of the last pushed state
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamp('last_changed_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();   // last time the phone itself asked
            $table->string('last_error', 255)->nullable();
            $table->unsignedSmallInteger('fail_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upwork_widget_devices');
    }
};
