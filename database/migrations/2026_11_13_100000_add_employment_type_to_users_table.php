<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permanent vs part-time staff. Everyone starts as "permanent" (the column default), so nothing changes for anyone
 * until an admin marks a person as part-time.
 *
 * Additive and guarded: safe to run twice, touches no existing data.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('users') || Schema::hasColumn('users', 'employment_type')) {
            return;
        }
        Schema::table('users', function (Blueprint $t) {
            $t->string('employment_type', 20)->default('permanent');
        });
    }

    public function down(): void
    {
        // intentionally left empty: never drop data
    }
};
