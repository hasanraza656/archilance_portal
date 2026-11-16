<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hiring: three details chosen when a candidate is added (employee type, gender, who they report to), so they can be
 * carried into the account when the candidate is added to the team.
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('hiring_candidates')) {
            return;
        }
        Schema::table('hiring_candidates', function (Blueprint $t) {
            if (!Schema::hasColumn('hiring_candidates', 'employee_type')) {
                $t->string('employee_type', 30)->nullable();
            }
            if (!Schema::hasColumn('hiring_candidates', 'gender')) {
                $t->string('gender', 10)->nullable();
            }
            if (!Schema::hasColumn('hiring_candidates', 'reports_to')) {
                $t->unsignedBigInteger('reports_to')->nullable();
            }
        });
    }

    public function down(): void
    {
        // intentionally left empty: never drop data
    }
};
