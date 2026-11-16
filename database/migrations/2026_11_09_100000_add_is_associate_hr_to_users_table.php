<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Associate HR" flag on users: an HR Team member who can do everything their access allows, except see
 * salaries / payroll and delete things (enforced by App\Http\Middleware\AssociateHrLimits).
 *
 * SAFETY: additive. Nullable-free tinyint defaulting to 0, so every existing user stays exactly as they were.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('users', 'is_associate_hr')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_associate_hr')->default(false);
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'is_associate_hr')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_associate_hr');
        });
    }
};
