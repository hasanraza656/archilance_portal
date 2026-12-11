<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Archilens (the Revit add-in): sign-in codes, add-in logins, the families each person builds, AI usage, settings,
 * custom limits and an audit trail. Additive and guarded: safe to run twice, touches no existing table.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('archilens_device_codes')) {
            Schema::create('archilens_device_codes', function (Blueprint $t) {
                $t->id();
                $t->string('device_hash', 64)->unique();       // sha256 of the secret the add-in polls with
                $t->string('user_code', 12)->unique();          // what the person sees: ABCD-EFGH
                $t->string('client', 40)->nullable();
                $t->string('client_version', 40)->nullable();
                $t->string('revit_version', 40)->nullable();
                $t->string('device_name', 120)->nullable();
                $t->string('ip', 64)->nullable();
                $t->string('status', 12)->default('pending');   // pending | approved | denied | used
                $t->unsignedBigInteger('user_id')->nullable();
                $t->dateTime('expires_at');
                $t->dateTime('last_polled_at')->nullable();
                $t->unsignedInteger('polls')->default(0);
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('archilens_tokens')) {
            Schema::create('archilens_tokens', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('access_hash', 64)->unique();
                $t->string('refresh_hash', 64)->unique();
                $t->string('prev_refresh_hash', 64)->nullable()->index();   // the one before: reusing it means theft
                $t->string('device_name', 120)->nullable();
                $t->string('revit_version', 40)->nullable();
                $t->string('client_version', 40)->nullable();
                $t->dateTime('access_expires_at');
                $t->dateTime('refresh_expires_at');
                $t->dateTime('last_used_at')->nullable();
                $t->string('last_ip', 64)->nullable();
                $t->dateTime('revoked_at')->nullable();
                $t->string('revoked_reason', 40)->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('archilens_runs')) {
            Schema::create('archilens_runs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->string('run_id', 64);                      // chosen by the add-in, one per family it builds
                $t->string('month', 7);                        // YYYY-MM in Pakistan time: the month it counts in
                $t->string('status', 12)->default('reserved'); // reserved | done | failed (failed does not count)
                $t->string('family_name', 190)->nullable();
                $t->unsignedBigInteger('token_id')->nullable();
                $t->dateTime('finished_at')->nullable();
                $t->timestamps();
                $t->unique(['user_id', 'run_id']);
                $t->index(['user_id', 'month']);
            });
        }

        if (!Schema::hasTable('archilens_usage')) {
            Schema::create('archilens_usage', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->index();
                $t->string('run_id', 64)->nullable();
                $t->string('provider', 20);
                $t->string('model', 80)->nullable();
                $t->unsignedInteger('input_tokens')->default(0);
                $t->unsignedInteger('output_tokens')->default(0);
                $t->decimal('cost_usd', 12, 6)->default(0);
                $t->unsignedInteger('latency_ms')->nullable();
                $t->string('provider_request_id', 120)->nullable();
                $t->unsignedSmallInteger('http_status')->nullable();
                $t->timestamp('created_at')->nullable()->index();
            });
        }

        if (!Schema::hasTable('archilens_settings')) {
            Schema::create('archilens_settings', function (Blueprint $t) {
                $t->string('name', 60)->primary();
                $t->text('value')->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('archilens_limits')) {
            Schema::create('archilens_limits', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->unique();
                $t->unsignedInteger('monthly_families')->nullable();   // null = use the company default
                $t->string('note', 255)->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('archilens_audit')) {
            Schema::create('archilens_audit', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->nullable()->index();
                $t->unsignedBigInteger('actor_id')->nullable();
                $t->string('event', 40);
                $t->string('ip', 64)->nullable();
                $t->text('meta')->nullable();
                $t->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        // intentionally left empty: never drop data
    }
};
