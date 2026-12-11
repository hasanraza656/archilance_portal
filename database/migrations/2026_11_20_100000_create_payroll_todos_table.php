<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll to-do notes: a checklist per payroll month ("collect attendance", "send Payoneer batch", ...), with who
 * completed each item and when. Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('payroll_todos')) {
            return;
        }

        Schema::create('payroll_todos', function (Blueprint $t) {
            $t->id();
            $t->date('month');                                   // first day of the payroll month the item belongs to
            $t->string('title', 300);
            $t->text('details')->nullable();
            $t->boolean('is_done')->default(false);
            $t->unsignedBigInteger('done_by')->nullable();       // who ticked it off
            $t->timestamp('done_at')->nullable();
            $t->boolean('important')->default(false);
            $t->date('due_on')->nullable();
            $t->unsignedInteger('position')->default(0);         // order inside the month
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['month', 'is_done'], 'payroll_todos_month_done');
        });
    }

    public function down(): void
    {
        // Intentionally empty: additive only.
    }
};
