<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Leave requests of a few people (the HR team lead) are for admins only: no executive, manager or teammate may see
 * them or be e-mailed about them. Everything else about leave works as before.
 */
class LeavePrivacy
{
    /** @return int[] */
    public static function adminOnlyIds(): array
    {
        return array_map('intval', (array) config('leave_privacy.admin_only_user_ids', []));
    }

    public static function isAdminOnly(?int $userId): bool
    {
        return $userId !== null && in_array((int) $userId, self::adminOnlyIds(), true);
    }

    public static function viewerIsAdmin(): bool
    {
        $v = Auth::user();

        return $v && (int) $v->user_role === 2;
    }

    /** The user ids whose leave the current viewer must not see (empty for admins). @return int[] */
    public static function hiddenFromViewer(): array
    {
        return self::viewerIsAdmin() ? [] : self::adminOnlyIds();
    }

    /** E-mail addresses of the admin accounts only. @return string[] */
    public static function adminEmails(): array
    {
        return User::where('user_role', 2)->whereNotNull('email')->pluck('email')->filter()->all();
    }
}
