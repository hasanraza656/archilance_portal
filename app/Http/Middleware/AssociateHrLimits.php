<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits for users flagged `is_associate_hr` (HR Team > "Associate HR"). Everything else they can already do stays as is;
 * only two things are closed, on the server so hiding a button is not the only protection:
 *   1. money: salaries, payroll, payslips (any method);
 *   2. deleting: every DELETE request, plus the delete-like actions that are sent as POST (remove / delete / destroy).
 * For anyone not flagged this does nothing at all.
 */
class AssociateHrLimits
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !$user->is_associate_hr) {
            return $next($request);
        }

        $path = strtolower($request->path());

        if (preg_match('#(^|/)(salary|salaries|payroll[a-z-]*|payslips?|recurring)(/|$)#', $path)) {
            return $this->deny('Salary and payroll information is not available to Associate HR.');
        }

        $deleteLike = $request->isMethod('DELETE')
            || ($request->isMethod('POST') && preg_match('#(^|/)(delete|remove|destroy|purge)[a-z-]*(/|$)#', $path));

        if ($deleteLike) {
            return $this->deny('Associate HR cannot delete things.');
        }

        return $next($request);
    }

    private function deny(string $message): Response
    {
        return response()->json(['message' => $message, 'code' => 'associate_hr_restricted'], 403);
    }
}
