<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\RecapService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * GET /api/recap  - the signed-in person's "Recap 2026" numbers (read-only, self only).
 *
 * Inert unless RECAP_ENABLED=true; while RECAP_TEST_USER_IDS is set only those people get it.
 * Everybody else (and every ineligible person) just gets {"available": false}, so the web app shows nothing.
 */
class RecapController extends Controller
{
    public function show(Request $request, RecapService $recap)
    {
        $user = Auth::user();
        if (!$user || !$recap->isOpenFor($user)) {
            return response()->json(['available' => false]);
        }

        try {
            $data = $recap->forUser($user, $request->query('tz'));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['available' => false]);
        }

        // Test users may preview it even before they meet the 1-month / minimum-hours rule (as long as there is any work).
        $isTester = in_array((int) $user->id, (array) config('recap.test_user_ids', []), true);
        if (!$data['eligible'] && !($isTester && $data['total_seconds'] > 0)) {
            return response()->json(['available' => false]);
        }

        return response()->json(['available' => true, 'recap' => $data]);
    }
}
