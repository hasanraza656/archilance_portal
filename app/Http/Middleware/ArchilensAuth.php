<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Archilens;
use Closure;
use Illuminate\Http\Request;

/**
 * Sign-in for the Revit add-in. Its tokens live in their own table, so they open NOTHING else in the portal
 * (the rest of the portal only knows Sanctum tokens).
 */
class ArchilensAuth
{
    public function handle(Request $request, Closure $next)
    {
        $token = Archilens::authenticate($request->bearerToken());
        if (!$token) {
            return response()->json(['error' => ['code' => 'invalid_token', 'message' => 'Your Archilens sign-in has expired. Please sign in again.']], 401)
                ->header('WWW-Authenticate', 'Bearer error="invalid_token"');
        }
        $user = User::find($token->user_id);
        if (!Archilens::eligible($user)) {
            return response()->json(['error' => ['code' => 'not_allowed', 'message' => 'Archilens is for Archilance team members.']], 403);
        }
        $request->attributes->set('al_token', $token);
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
