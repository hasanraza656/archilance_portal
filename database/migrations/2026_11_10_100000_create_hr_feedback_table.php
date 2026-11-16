<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HR team feedback: one row per person. A row starts as "skipped" when they dismiss the
 * popup, and becomes "submitted" when they answer. Guarded with hasTable() so it is safe to run twice.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('hr_feedback')) {
            return;
        }

        Schema::create('hr_feedback', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('status', 20)->default('skipped'); // skipped | submitted
            $table->unsignedTinyInteger('overall')->nullable();
            $table->unsignedTinyInteger('satisfaction')->nullable();
            $table->unsignedTinyInteger('communication')->nullable();
            $table->unsignedTinyInteger('response')->nullable();
            $table->unsignedTinyInteger('resolution')->nullable();
            $table->text('comment')->nullable();
            $table->timestamp('skipped_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_feedback');
    }
};
