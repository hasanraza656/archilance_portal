<?php

namespace App\Http\Middleware;

use App\Services\Archilens;
use Closure;
use Illuminate\Http\Request;

/** Everything the Revit add-in talks to is "not found" until Archilens is switched on (.env and the admin switch). */
class ArchilensEnabled
{
    public function handle(Request $request, Closure $next)
    {
        if (!Archilens::enabled()) {
            return response()->json(['error' => ['code' => 'not_available', 'message' => 'Archilens is not available.']], 404);
        }

        return $next($request);
    }
}
