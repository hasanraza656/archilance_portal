<?php

namespace App\Http\Controllers\API\Archilens;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Archilens;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * What the Revit add-in calls (/api/v1/archilens/...): sign-in by device code, refresh, who am I, usage, settings, and the
 * family counter. Everything here sits behind the "archilens.enabled" middleware; all but the first three also behind
 * "archilens.auth".
 */
class AddinController extends Controller
{
    private function oauthError(string $code, string $description, int $status = 400, array $extra = [])
    {
        return response()->json(array_merge(['error' => $code, 'error_description' => $description], $extra), $status);
    }

    private function error(string $code, string $message, int $status, array $extra = [], array $headers = [])
    {
        return response()->json(['error' => array_merge(['code' => $code, 'message' => $message], $extra)], $status, $headers);
    }

    // ── sign-in (device authorization, RFC 8628 style) ──────────────────────

    /** POST /auth/device */
    public function device(Request $request)
    {
        $v = Validator::make($request->all(), [
            'client' => 'nullable|string|max:40',
            'version' => 'nullable|string|max:40',
            'revit_version' => 'nullable|string|max:40',
            'device_name' => 'nullable|string|max:120',
        ]);
        if ($v->fails()) {
            return $this->oauthError('invalid_request', $v->errors()->first());
        }

        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no 0/O/1/I: easy to read aloud
        do {
            $raw = '';
            for ($i = 0; $i < 8; $i++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $userCode = substr($raw, 0, 4) . '-' . substr($raw, 4);
        } while (DB::table('archilens_device_codes')->where('user_code', $userCode)->exists());

        $deviceCode = 'dc_' . Str::random(48);
        $ttl = (int) config('archilens.device_code_ttl', 600);
        DB::table('archilens_device_codes')->insert([
            'device_hash' => Archilens::hash($deviceCode),
            'user_code' => $userCode,
            'client' => $request->input('client'),
            'client_version' => $request->input('version'),
            'revit_version' => $request->input('revit_version'),
            'device_name' => $request->input('device_name'),
            'ip' => $request->ip(),
            'status' => 'pending',
            'expires_at' => now()->addSeconds($ttl),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $base = rtrim((string) (config('archilens.connect_url') ?: rtrim((string) config('calls.portal_url'), '/') . '/archilens/connect'), '/');

        return response()->json([
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'verification_uri' => $base,
            'verification_uri_complete' => $base . '?code=' . $userCode,
            'expires_in' => $ttl,
            'interval' => (int) config('archilens.poll_interval', 3),
        ]);
    }

    /** POST /auth/token - the add-in polls this until the person approves in the browser. */
    public function token(Request $request)
    {
        $code = (string) $request->input('device_code', '');
        if ($code === '') {
            return $this->oauthError('invalid_request', 'device_code is required.');
        }
        $row = DB::table('archilens_device_codes')->where('device_hash', Archilens::hash($code))->first();
        if (!$row) {
            return $this->oauthError('invalid_grant', 'Unknown device code.');
        }

        $interval = (int) config('archilens.poll_interval', 3);
        $tooFast = $row->last_polled_at && Carbon::parse($row->last_polled_at)->gt(now()->subSeconds($interval));
        DB::table('archilens_device_codes')->where('id', $row->id)->update(['last_polled_at' => now(), 'polls' => $row->polls + 1]);

        if ($row->status === 'used') {
            return $this->oauthError('invalid_grant', 'This sign-in was already completed.');
        }
        if (Carbon::parse($row->expires_at)->isPast()) {
            return $this->oauthError('expired_token', 'The sign-in code expired. Start again.');
        }
        if ($row->status === 'denied') {
            return $this->oauthError('access_denied', 'The sign-in was declined.');
        }
        if ($row->status !== 'approved') {
            if ($tooFast) {
                return $this->oauthError('slow_down', 'Polling too fast. Wait longer between requests.', 400, ['interval' => $interval + 5]);
            }

            return $this->oauthError('authorization_pending', 'Waiting for the person to approve in the browser.');
        }

        $user = User::find($row->user_id);
        if (!Archilens::eligible($user)) {
            return $this->oauthError('access_denied', 'Archilens is for Archilance team members.', 403);
        }

        // Single use: flip the status first so two polls at once cannot both get tokens.
        $won = DB::table('archilens_device_codes')->where('id', $row->id)->where('status', 'approved')->update(['status' => 'used', 'updated_at' => now()]);
        if (!$won) {
            return $this->oauthError('invalid_grant', 'This sign-in was already completed.');
        }

        $pair = Archilens::issueTokens((int) $user->id, [
            'device_name' => $row->device_name, 'revit_version' => $row->revit_version, 'client_version' => $row->client_version, 'ip' => $request->ip(),
        ]);
        Archilens::audit('token_issued', (int) $user->id, null, ['token_id' => $pair['token_id'], 'device' => $row->device_name], $request->ip());

        return response()->json([
            'access_token' => $pair['access_token'],
            'refresh_token' => $pair['refresh_token'],
            'token_type' => 'Bearer',
            'expires_in' => $pair['expires_in'],
            'user' => ['id' => (int) $user->id, 'name' => $user->name, 'email' => $user->email],
        ]);
    }

    /** POST /auth/refresh */
    public function refresh(Request $request)
    {
        $rt = (string) $request->input('refresh_token', '');
        if ($rt === '') {
            return $this->oauthError('invalid_request', 'refresh_token is required.');
        }
        [$pair, $err] = Archilens::refresh($rt, $request->ip());
        if ($err === 'access_denied') {
            return $this->oauthError('access_denied', 'Archilens is for Archilance team members.', 403);
        }
        if ($err) {
            return $this->oauthError('invalid_grant', 'This sign-in is no longer valid. Please sign in again.', 400);
        }

        return response()->json([
            'access_token' => $pair['access_token'],
            'refresh_token' => $pair['refresh_token'],
            'token_type' => 'Bearer',
            'expires_in' => $pair['expires_in'],
        ]);
    }

    /** POST /auth/logout */
    public function logout(Request $request)
    {
        $t = $request->attributes->get('al_token');
        Archilens::revokeToken((int) $t->id, 'logout');
        Archilens::audit('logout', (int) $t->user_id, null, ['token_id' => $t->id], $request->ip());

        return response()->json(['ok' => true]);
    }

    // ── information ─────────────────────────────────────────────────────────

    /** GET /me */
    public function me(Request $request)
    {
        $u = $request->user();
        $q = Archilens::quota((int) $u->id);

        return response()->json([
            'user' => ['id' => (int) $u->id, 'name' => $u->name, 'email' => $u->email],
            'entitlement' => [
                'plan' => 'team',
                'allowed' => $q['families_limit'] > 0,
                'status' => $q['families_limit'] < 1 ? 'blocked' : ($q['families_remaining'] < 1 ? 'limit_reached' : 'active'),
            ],
            'quota' => $q,
            // Same number under the name the add-in's first design used.
            'credits_remaining' => $q['families_remaining'],
        ]);
    }

    /** GET /client-config */
    public function clientConfig(Request $request)
    {
        $s = Archilens::allSettings();

        return response()->json([
            'min_supported_version' => $s['min_supported_version'],
            'latest_version' => $s['latest_version'],
            'download_url' => $s['download_url'],
            'message' => $s['message'],
            'allowed_models' => $s['allowed_models'],
            'ai_base_url' => config('archilens.gateway_url'),
            'poll_interval' => (int) config('archilens.poll_interval', 3),
        ]);
    }

    /** GET /usage?from=&to= (dates, default the last 30 days) */
    public function usage(Request $request)
    {
        $uid = (int) $request->user()->id;
        $tz = config('app.timezone');
        $to = $request->filled('to') ? Carbon::parse($request->input('to'), $tz)->endOfDay() : Carbon::now($tz)->endOfDay();
        $from = $request->filled('from') ? Carbon::parse($request->input('from'), $tz)->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $runs = DB::table('archilens_runs')->where('user_id', $uid)->whereBetween('created_at', [$from, $to])->orderByDesc('id')->limit(200)
            ->get(['run_id', 'status', 'family_name', 'created_at', 'finished_at']);
        $ai = DB::table('archilens_usage')->where('user_id', $uid)->whereBetween('created_at', [$from, $to])->get();

        $byRun = [];
        foreach ($ai as $a) {
            $k = $a->run_id ?: '-';
            $byRun[$k] = $byRun[$k] ?? ['ai_calls' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => 0.0];
            $byRun[$k]['ai_calls']++;
            $byRun[$k]['input_tokens'] += (int) $a->input_tokens;
            $byRun[$k]['output_tokens'] += (int) $a->output_tokens;
            $byRun[$k]['cost_usd'] = round($byRun[$k]['cost_usd'] + (float) $a->cost_usd, 6);
        }

        $days = [];
        foreach ($runs as $r) {
            $d = Carbon::parse($r->created_at)->format('Y-m-d');
            $days[$d] = $days[$d] ?? ['date' => $d, 'families' => 0, 'ai_calls' => 0, 'tokens' => 0, 'cost_usd' => 0.0];
            if (in_array($r->status, ['reserved', 'done'], true)) {
                $days[$d]['families']++;
            }
        }
        foreach ($ai as $a) {
            $d = Carbon::parse($a->created_at)->format('Y-m-d');
            $days[$d] = $days[$d] ?? ['date' => $d, 'families' => 0, 'ai_calls' => 0, 'tokens' => 0, 'cost_usd' => 0.0];
            $days[$d]['ai_calls']++;
            $days[$d]['tokens'] += (int) $a->input_tokens + (int) $a->output_tokens;
            $days[$d]['cost_usd'] = round($days[$d]['cost_usd'] + (float) $a->cost_usd, 6);
        }
        krsort($days);

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'quota' => Archilens::quota($uid),
            'totals' => [
                'families' => $runs->whereIn('status', ['reserved', 'done'])->count(),
                'ai_calls' => $ai->count(),
                'input_tokens' => (int) $ai->sum('input_tokens'),
                'output_tokens' => (int) $ai->sum('output_tokens'),
                'cost_usd' => round((float) $ai->sum('cost_usd'), 6),
            ],
            'by_day' => array_values($days),
            'runs' => $runs->map(fn ($r) => array_merge((array) $r, $byRun[$r->run_id] ?? []))->values(),
        ]);
    }

    // ── the family counter ──────────────────────────────────────────────────

    /** POST /runs {run_id, name?} - take one family from this month's allowance (once per run id). */
    public function startRun(Request $request)
    {
        $v = Validator::make($request->all(), ['run_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'], 'name' => 'nullable|string|max:190']);
        if ($v->fails()) {
            return $this->error('invalid_request', $v->errors()->first(), 422);
        }
        $t = $request->attributes->get('al_token');
        [$ok, $code, $status, $msg] = Archilens::reserveRun((int) $request->user()->id, (string) $request->input('run_id'), (int) $t->id, $request->input('name'));
        if (!$ok) {
            return $this->error($code, $msg, $status, ['quota' => Archilens::quota((int) $request->user()->id)]);
        }
        $q = Archilens::quota((int) $request->user()->id);

        return response()->json(['run_id' => $request->input('run_id'), 'quota' => $q, 'credits_remaining' => $q['families_remaining']], $status)
            ->header('X-Archilens-Credits-Remaining', (string) $q['families_remaining']);
    }

    /** POST /runs/{run_id}/finish {status: success|failed, name?} - a failed run is given back. */
    public function finishRun(Request $request, string $runId)
    {
        $v = Validator::make($request->all(), ['status' => 'required|in:success,failed', 'name' => 'nullable|string|max:190']);
        if ($v->fails()) {
            return $this->error('invalid_request', $v->errors()->first(), 422);
        }
        $uid = (int) $request->user()->id;
        if (!Archilens::finishRun($uid, $runId, $request->input('status') === 'success', $request->input('name'))) {
            return $this->error('unknown_run', 'No such run.', 404);
        }
        $q = Archilens::quota($uid);

        return response()->json(['ok' => true, 'quota' => $q, 'credits_remaining' => $q['families_remaining']])
            ->header('X-Archilens-Credits-Remaining', (string) $q['families_remaining']);
    }
}
