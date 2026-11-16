<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daily problem reports uploaded by the desktop time tracker: one row per person per day, holding the grouped
 * problems the tracker noticed on that computer. Emailed once to the support addresses by `tracker:error-digest`.
 * Guarded with hasTable() so it is safe to run twice.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('tracker_error_reports')) {
            return;
        }

        Schema::create('tracker_error_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('user_name', 191)->nullable();
            $table->string('user_email', 191)->nullable();
            $table->date('log_date');
            $table->string('app_version', 40)->nullable();
            $table->string('os', 160)->nullable();
            $table->unsignedInteger('events_count')->default(0);   // distinct problems
            $table->unsignedInteger('occurrences')->default(0);    // how many times in total
            $table->unsignedInteger('errors_count')->default(0);   // distinct problems at "error" level
            $table->longText('events')->nullable();                // JSON list of grouped problems
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'log_date']);
            $table->index('log_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracker_error_reports');
    }
};
