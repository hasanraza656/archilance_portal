<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\SecondaryEmail;
use Illuminate\Http\Request;

/** My second email for notifications: read, save or clear, and "Not now" on the reminder. */
class SecondaryEmailController extends Controller
{
    private function state(Request $request): array
    {
        $u = $request->user()->fresh();

        return [
            'enabled' => SecondaryEmail::enabled() && SecondaryEmail::appliesTo($u),
            'email' => SecondaryEmail::enabled() ? ($u->secondary_email ?: null) : null,
            'primary' => $u->email,
            'needs_prompt' => SecondaryEmail::needsPrompt($u, $request->query('today')),
        ];
    }

    /** GET /api/secondary-email?today=YYYY-MM-DD */
    public function show(Request $request)
    {
        return response()->json($this->state($request));
    }

    /** PUT /api/secondary-email  { email: "name@gmail.com" | "" } */
    public function update(Request $request)
    {
        if (!SecondaryEmail::enabled()) {
            return response()->json(['message' => 'This is not available yet.'], 503);
        }
        $u = $request->user();
        if (!SecondaryEmail::appliesTo($u)) {
            return response()->json(['message' => 'This is not needed for your account.'], 403);
        }
        [$clean, $error] = SecondaryEmail::clean($request->input('email'), $u);
        if ($error) {
            return response()->json(['message' => $error, 'errors' => ['email' => [$error]]], 422);
        }
        $u->update(['secondary_email' => $clean] + ($clean ? ['secondary_email_skipped_on' => null] : []));

        return response()->json($this->state($request) + ['message' => $clean ? 'Saved. Notifications will also be sent to ' . $clean . '.' : 'Removed.']);
    }

    /** POST /api/secondary-email/skip  { today: "YYYY-MM-DD" }: do not ask again today. */
    public function skip(Request $request)
    {
        if (!SecondaryEmail::enabled()) {
            return response()->json(['ok' => true]);
        }
        $u = $request->user();
        if (SecondaryEmail::appliesTo($u) && empty($u->secondary_email)) {
            $u->update(['secondary_email_skipped_on' => SecondaryEmail::dayOf($request->input('today'))]);
        }

        return response()->json(['ok' => true]);
    }
}
