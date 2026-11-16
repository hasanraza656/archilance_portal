<?php

namespace App\Support;

use App\Models\User;
use App\Services\HiringSetup;

/**
 * Who may do what in Hiring.
 *  - admin: everything
 *  - executive (employee with type Executive): everything
 *  - HR team (people listed in Hiring settings): run the board, schedule interviews, manage questions
 * Interviewers who are not on the HR team only ever see the interviews they were given.
 */
class HiringAccess
{
    public static function isAdmin(User $u): bool
    {
        return in_array((int) $u->user_role, [1, 2], true);
    }

    public static function isExecutive(User $u): bool
    {
        return (int) $u->user_role === 7 || ((int) $u->user_role === 3 && $u->employee_type === 'Executive');
    }

    /** Admin or executive: may change who is on the HR team and who is notified. */
    public static function isLead(User $u): bool
    {
        return self::isAdmin($u) || self::isExecutive($u);
    }

    public static function isHr(User $u): bool
    {
        return in_array((int) $u->id, HiringSetup::hrTeam(), true);
    }

    /** May use the board. */
    public static function canManage(User $u): bool
    {
        return self::isLead($u) || self::isHr($u);
    }
}
