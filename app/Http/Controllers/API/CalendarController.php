<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\CalendarProviders;
use App\Services\CalendarSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Connect a Google or Outlook calendar and choose what is added to it. Open to every signed-in user (it is their own
 * calendar). Everything answers "not set up yet" until the keys are filled in and the calendar_sync database update ran.
 */
class CalendarController extends Controller
{
    private function present(object $c): array
    {
        return [
            'id' => (int) $c->id, 'provider' => $c->provider, 'label' => CalendarProviders::PROVIDERS[$c->provider] ?? $c->provider,
            'account_email' => $c->account_email, 'status' => $c->status, 'last_error' => $c->last_error,
            'last_synced_at' => $c->last_synced_at, 'prefs' => CalendarSync::prefs($c),
            'events' => (int) DB::table('calendar_events')->where('connection_id', $c->id)->count(),
        ];
    }

    private function mine($id)
    {
        return DB::table('calendar_connections')->where('id', $id)->where('user_id', Auth::id())->first();
    }

    /** GET /api/calendar/status */
    public function status()
    {
        $ready = CalendarSync::ready();

        return response()->json([
            'ready' => $ready,
            'providers' => collect(CalendarProviders::PROVIDERS)->map(fn ($label, $id) => ['id' => $id, 'label' => $label, 'configured' => $ready && CalendarProviders::configured($id)])->values(),
            'options' => CalendarSync::options(),
            'connections' => $ready ? DB::table('calendar_connections')->where('user_id', Auth::id())->orderBy('id')->get()->map(fn ($c) => $this->present($c))->values() : [],
        ]);
    }

    /** POST /api/calendar/{provider}/connect - returns the address to send the person to (Google / Microsoft sign-in). */
    public function connect($provider)
    {
        if (!CalendarSync::ready() || !isset(CalendarProviders::PROVIDERS[$provider]) || !CalendarProviders::configured($provider)) {
            return response()->json(['message' => 'This calendar is not set up yet. Please ask an admin.'], 503);
        }
        $state = Crypt::encryptString(json_encode(['uid' => Auth::id(), 'p' => $provider, 'exp' => time() + 900, 'n' => bin2hex(random_bytes(6))]));

        return response()->json(['url' => CalendarProviders::authUrl($provider, $state)]);
    }

    /** GET /api/calendar/callback/{provider}?code=&state= - Google / Microsoft send the person back here. */
    public function callback(Request $request, $provider)
    {
        $back = rtrim((string) config('calls.portal_url'), '/') . '/profile?tab=calendars&calendar=';
        if (!CalendarSync::ready() || !isset(CalendarProviders::PROVIDERS[$provider]) || !CalendarProviders::configured($provider)) {
            return redirect($back . 'error');
        }
        if ($request->filled('error')) {
            return redirect($back . 'cancelled');
        }
        try {
            $st = json_decode(Crypt::decryptString((string) $request->query('state')), true);
        } catch (\Throwable $e) {
            $st = null;
        }
        if (!is_array($st) || ($st['p'] ?? null) !== $provider || ($st['exp'] ?? 0) < time() || empty($st['uid'])) {
            return redirect($back . 'error');
        }
        $tokens = $request->filled('code') ? CalendarProviders::exchange($provider, (string) $request->query('code')) : null;
        if (!$tokens) {
            return redirect($back . 'error');
        }
        $existing = DB::table('calendar_connections')->where('user_id', $st['uid'])->where('provider', $provider)->first();
        $fields = [
            'account_email' => $tokens['email'] ?: ($existing->account_email ?? null),
            'access_token' => Crypt::encryptString($tokens['access_token']),
            'refresh_token' => $tokens['refresh_token'] ? Crypt::encryptString($tokens['refresh_token']) : ($existing->refresh_token ?? null),
            'expires_at' => now()->addSeconds($tokens['expires_in']),
            'status' => 'active', 'last_error' => null, 'updated_at' => now(),
        ];
        if ($existing) {
            DB::table('calendar_connections')->where('id', $existing->id)->update($fields);
            $id = $existing->id;
        } else {
            $id = DB::table('calendar_connections')->insertGetId($fields + ['user_id' => $st['uid'], 'provider' => $provider, 'prefs' => json_encode(CalendarSync::defaultPrefs()), 'created_at' => now()]);
        }
        // a first batch right away; the rest follows in the background
        try {
            CalendarSync::syncConnection(DB::table('calendar_connections')->where('id', $id)->first(), 25);
        } catch (\Throwable $e) {
            \Log::info('First calendar sync failed: ' . $e->getMessage());
        }

        return redirect($back . 'connected');
    }

    /** PUT /api/calendar/connections/{id}  { prefs: { interviews, project_due, task_due, leave } } */
    public function update(Request $request, $id)
    {
        $c = $this->mine($id);
        if (!$c) {
            return response()->json(['message' => 'Calendar not found.'], 404);
        }
        $data = $request->validate(['prefs' => 'required|array']);
        $prefs = array_merge(CalendarSync::prefs($c), collect($data['prefs'])->only(array_keys(CalendarSync::defaultPrefs()))->map(fn ($v) => (bool) $v)->all());
        DB::table('calendar_connections')->where('id', $c->id)->update(['prefs' => json_encode($prefs), 'updated_at' => now()]);
        $fresh = $this->mine($id);
        try {
            CalendarSync::syncConnection($fresh, 40);
        } catch (\Throwable $e) {
            \Log::info('Calendar sync after changing choices failed: ' . $e->getMessage());
        }

        return response()->json($this->present($this->mine($id)));
    }

    /** POST /api/calendar/connections/{id}/sync - "Sync now" */
    public function sync($id)
    {
        $c = $this->mine($id);
        if (!$c) {
            return response()->json(['message' => 'Calendar not found.'], 404);
        }
        if ($c->status === 'revoked') {
            return response()->json(['message' => 'Access was removed. Connect the calendar again.'], 409);
        }
        $r = CalendarSync::syncConnection($c, 150);

        return response()->json(['result' => $r, 'connection' => $this->present($this->mine($id))]);
    }

    /** DELETE /api/calendar/connections/{id} - disconnect; the events we added are removed from their calendar. */
    public function destroy($id)
    {
        $c = $this->mine($id);
        if (!$c) {
            return response()->json(['message' => 'Calendar not found.'], 404);
        }
        $removed = 0;
        try {
            $removed = CalendarSync::removeAll($c);
        } catch (\Throwable $e) {
            \Log::info('Removing calendar events failed: ' . $e->getMessage());
        }
        DB::table('calendar_events')->where('connection_id', $c->id)->delete();
        DB::table('calendar_connections')->where('id', $c->id)->delete();

        return response()->json(['ok' => true, 'removed' => $removed]);
    }
}
