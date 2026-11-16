<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * A tiny read-only roster for the public website (archilance.net).
 *
 * The website asks "who is on the staff list, and who has been deleted?" so it can hide people from its team page and
 * org chart when their portal account is soft-deleted (and show them again if the account is restored).
 *
 *   GET /api/site-sync/roster      header  X-Site-Sync-Key: <SITE_SYNC_KEY from .env>
 *
 * It only returns the portal id, the name, the work email (used to match people reliably) and the deletion time of
 * staff accounts (admins and employees). No phone numbers, salaries or customer accounts, and it changes nothing. With SITE_SYNC_KEY empty the route answers
 * 404, as if it did not exist.
 */
class SiteSyncController extends Controller
{
    /** user_role: 2 admin, 3 employee. Customers (4, 5) are never included. */
    private const STAFF_ROLES = [2, 3];

    public function roster(Request $request)
    {
        $key = (string) config('site_sync.key');

        if ($key === '') {
            abort(404);
        }

        $given = (string) $request->header('X-Site-Sync-Key');

        // compare hashes so the check takes the same time whatever the guess
        if ($given === '' || ! hash_equals(hash('sha256', $key), hash('sha256', $given))) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized.'], 401);
        }

        $users = User::withTrashed()
            ->whereIn('user_role', self::STAFF_ROLES)
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'deleted_at'])
            ->map(fn ($u) => [
                'id' => (int) $u->id,
                'name' => (string) $u->name,
                'email' => strtolower(trim((string) $u->email)),
                'deleted_at' => $u->deleted_at ? $u->deleted_at->toIso8601String() : null,
            ])
            ->values();

        return response()->json([
            'ok' => true,
            'generated_at' => now()->toIso8601String(),
            'users' => $users,
        ]);
    }
}
