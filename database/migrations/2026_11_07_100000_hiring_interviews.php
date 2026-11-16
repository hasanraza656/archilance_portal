<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hiring module, part 2: interviews (when, who takes it, the private links, the result) and the marks given in them.
 * The question marks / grades are created here too so the interview room can use them without another update.
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('hiring_interviews')) {
            Schema::create('hiring_interviews', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('candidate_id')->index();
                $t->unsignedTinyInteger('round_no')->default(1);
                $t->string('level', 60)->nullable();                 // HR screening, Technical, Final ...
                $t->dateTime('starts_at')->index();                  // stored in UTC
                $t->string('tz', 60)->default('Asia/Karachi');       // the time zone it was planned in (shown to everyone)
                $t->unsignedSmallInteger('duration_min')->default(45);
                $t->string('status', 12)->default('scheduled')->index(); // scheduled | live | done | cancelled | no_show
                $t->unsignedBigInteger('interviewer_user_id')->nullable()->index();
                $t->string('ext_name', 150)->nullable();             // interviewer who is not in the portal
                $t->string('ext_email', 190)->nullable();
                $t->string('ext_code', 255)->nullable();             // their access code (sent by email), stored encrypted
                $t->string('candidate_token', 48)->unique();
                $t->string('interviewer_token', 48)->unique();
                $t->string('room_code', 24)->unique();
                $t->text('notify_ids')->nullable();                  // JSON: extra people told about this interview
                $t->text('note')->nullable();                        // what to cover / anything for the interviewer
                $t->string('decision', 12)->nullable();              // pass | hold | reject
                $t->decimal('score', 4, 2)->nullable();              // 0-5
                $t->text('summary')->nullable();
                $t->timestamp('done_at')->nullable();
                $t->timestamp('reminded_at')->nullable();
                $t->string('cancel_reason', 300)->nullable();
                $t->timestamp('candidate_joined_at')->nullable();
                $t->timestamp('interviewer_joined_at')->nullable();
                $t->unsignedBigInteger('call_id')->nullable();        // the call room used (interview room, next phase)
                $t->string('recording_state', 12)->default('none');
                $t->string('recording_path', 500)->nullable();
                $t->unsignedInteger('recording_seconds')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
                $t->index(['status', 'starts_at']);
            });
        }

        if (!Schema::hasTable('hiring_interview_grades')) {
            Schema::create('hiring_interview_grades', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('interview_id')->index();
                $t->unsignedBigInteger('criterion_id');
                $t->unsignedBigInteger('graded_by')->nullable();     // null = an outside interviewer
                $t->string('graded_by_name', 150)->nullable();
                $t->unsignedTinyInteger('score');                    // 1-5
                $t->string('comment', 500)->nullable();
                $t->timestamps();
                $t->unique(['interview_id', 'criterion_id', 'graded_by'], 'hiring_grade_unique');
            });
        }

        if (!Schema::hasTable('hiring_interview_questions')) {
            Schema::create('hiring_interview_questions', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('interview_id')->index();
                $t->unsignedBigInteger('question_id')->nullable();
                $t->string('question', 2000);
                $t->string('rating', 10)->nullable();                // good | ok | weak | skipped
                $t->string('note', 500)->nullable();
                $t->timestamp('asked_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
