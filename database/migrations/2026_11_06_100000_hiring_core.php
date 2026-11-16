<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hiring module, part 1: job categories, candidates, their files / notes / timeline, the interview question bank,
 * grading criteria and the module settings (who is on the HR team, who gets notified).
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('hiring_settings')) {
            Schema::create('hiring_settings', function (Blueprint $t) {
                $t->id();
                $t->string('name', 60)->unique();
                $t->text('value')->nullable(); // JSON
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('hiring_categories')) {
            Schema::create('hiring_categories', function (Blueprint $t) {
                $t->id();
                $t->string('name', 120);
                $t->string('slug', 60)->unique();
                $t->boolean('active')->default(true);
                $t->unsignedInteger('sort_order')->default(0);
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('hiring_candidates')) {
            Schema::create('hiring_candidates', function (Blueprint $t) {
                $t->id();
                $t->string('name', 150);
                $t->string('email', 190)->nullable()->index();
                $t->string('phone', 40)->nullable();
                $t->string('city', 120)->nullable();
                $t->unsignedBigInteger('category_id')->nullable()->index();
                $t->string('position', 160)->nullable();          // the exact role, e.g. "Senior Revit Modeler"
                $t->string('source', 60)->nullable();             // LinkedIn, Referral, Website, ...
                $t->string('linkedin_url', 300)->nullable();
                $t->string('portfolio_url', 300)->nullable();
                $t->decimal('experience_years', 4, 1)->nullable();
                $t->string('current_salary', 60)->nullable();
                $t->string('expected_salary', 60)->nullable();
                $t->string('notice_period', 60)->nullable();
                $t->string('stage', 24)->default('to_contact')->index(); // see App\Support\HiringStages
                $t->unsignedInteger('stage_order')->default(0);          // position inside the column
                $t->timestamp('stage_changed_at')->nullable();
                $t->unsignedBigInteger('owner_id')->nullable()->index(); // HR person looking after this candidate
                $t->decimal('score', 4, 2)->nullable();                  // average of interview grades, 0-5
                $t->string('decision', 20)->nullable();                  // pass | hold | reject (HR's own call)
                $t->text('summary')->nullable();
                $t->string('reject_reason', 300)->nullable();
                $t->date('revisit_on')->nullable();                      // talent pool: look again on
                $t->string('offer_salary', 60)->nullable();
                $t->string('offer_status', 16)->nullable();             // sent | accepted | declined
                $t->date('offer_sent_on')->nullable();
                $t->date('joining_date')->nullable();
                $t->unsignedBigInteger('hired_user_id')->nullable()->index();
                $t->timestamp('onboarded_at')->nullable();
                $t->timestamp('archived_at')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
                $t->softDeletes();
                $t->index(['stage', 'stage_order']);
            });
        }

        if (!Schema::hasTable('hiring_candidate_files')) {
            Schema::create('hiring_candidate_files', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('candidate_id')->index();
                $t->string('kind', 12)->default('other'); // cv | test | other
                $t->string('name', 255);
                $t->string('path', 500);
                $t->string('mime', 120)->nullable();
                $t->unsignedBigInteger('size')->nullable();
                $t->unsignedBigInteger('uploaded_by')->nullable(); // null = the candidate, through their link
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('hiring_candidate_notes')) {
            Schema::create('hiring_candidate_notes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('candidate_id')->index();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->text('body');
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('hiring_activity')) {
            Schema::create('hiring_activity', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('candidate_id')->index();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('type', 30);                // created | moved | note | file | interview | offer | hired | ...
                $t->string('message', 500);
                $t->text('meta')->nullable();          // JSON
                $t->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('hiring_questions')) {
            Schema::create('hiring_questions', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('category_id')->nullable()->index(); // null = asked for every job
                $t->string('topic', 80)->nullable();                         // "Revit", "Communication", ...
                $t->text('question');
                $t->text('answer')->nullable();                              // what a good answer sounds like
                $t->string('level', 12)->default('basic');                   // basic | medium | advanced
                $t->boolean('active')->default(true);
                $t->unsignedInteger('sort_order')->default(0);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('hiring_criteria')) {
            Schema::create('hiring_criteria', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('category_id')->nullable()->index(); // null = used for every job
                $t->string('name', 80);
                $t->string('hint', 200)->nullable();
                $t->unsignedTinyInteger('weight')->default(1);
                $t->boolean('active')->default(true);
                $t->unsignedInteger('sort_order')->default(0);
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
