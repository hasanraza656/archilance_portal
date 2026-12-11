<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HR "needs attention" page: what the HR team did about each person (contacted, note, snoozed), so two people do not
 * reach out about the same thing and a handled person can be set aside. Guarded with hasTable() so it is safe to run twice.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('hr_followups')) {
            return;
        }

        Schema::create('hr_followups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');           // the person being followed up
            $table->unsignedBigInteger('author_id');         // the HR person who did it
            $table->string('kind', 20);                      // contacted | note | snooze
            $table->text('note')->nullable();
            $table->date('snooze_until')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'id'], 'hr_followups_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_followups');
    }
};
