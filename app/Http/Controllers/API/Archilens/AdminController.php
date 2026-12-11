<?php

namespace App\Http\Controllers\API\Archilens;

use App\Http\Controllers\Controller;
use App\Services\Archilens;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Admin page for the Revit add-in: who uses it and how much, the default monthly family allowance, per-employee
 * custom limits, and the add-in's own settings. Admin only (route group role:2). Reads are safe before the database
 * update is applied (they return ready=false).
 */
class AdminController extends Controller
{
    private function month(Request $r): string
    {
        $m = (string) $r->query('month', '');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) ? $m : Archilens::monthKey();
    }

    /** GET /admin/archilens/overview?month=YYYY-MM */
    public function overview(Request $request)
    {
        if (!Archilens::ready()) {
            return response()->json(['ready' => false, 'message' => 'Run the "Archilens add-in" database update in System Settings first.']);
        }
        $month = $this->month($request);
        $from = Carbon::createFromFormat('Y-m-d', $month . '-01', config('app.timezone'))->startOfMonth();
        $to = $from->copy()->addMonth();

        $families = DB::table('archilens_runs')->where('month', $month)->whereIn('status', ['reserved', 'done'])
            ->selectRaw('user_id, COUNT(*) as n')->groupBy('user_id')->pluck('n', 'user_id');
        $failed = DB::table('archilens_runs')->where('month', $month)->where('status', 'failed')
            ->selectRaw('user_id, COUNT(*) as n')->groupBy('user_id')->pluck('n', 'user_id');
        $ai = DB::table('archilens_usage')->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw('user_id, COUNT(*) as calls, SUM(input_tokens) as tin, SUM(output_tokens) as tout, SUM(cost_usd) as cost, MAX(created_at) as last_call')
            ->groupBy('user_id')->get()->keyBy('user_id');
        $devices = DB::table('archilens_tokens')->whereNull('revoked_at')->where('refresh_expires_at', '>', now())
            ->selectRaw('user_id, COUNT(*) as n, MAX(last_used_at) as last_used')->groupBy('user_id')->get()->keyBy('user_id');
        $limits = DB::table('archilens_limits')->get()->keyBy('user_id');
        $default = max(0, (int) Archilens::setting('default_monthly_families'));

        // Everyone who is active this month or has a custom limit or a connected app.
        $ids = collect($families->keys())->merge($ai->keys())->merge($devices->keys())->merge($limits->keys())->merge($failed->keys())->unique()->values();
        $users = DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'email', 'profile_pic', 'user_role', 'employee_type', 'deleted_at'])->keyBy('id');

        $rows = $ids->map(function ($id) use ($users, $families, $failed, $ai, $devices, $limits, $default) {
            $u = $users[$id] ?? null;
            $lim = $limits[$id] ?? null;
            $custom = $lim && $lim->monthly_families !== null;
            $limit = $custom ? (int) $lim->monthly_families : $default;
            $used = (int) ($families[$id] ?? 0);
            $a = $ai[$id] ?? null;
            $last = collect([$a->last_call ?? null, $devices[$id]->last_used ?? null])->filter()->max();

            return [
                'user_id' => (int) $id,
                'name' => $u->name ?? ('User #' . $id),
                'email' => $u->email ?? null,
                'profile_pic' => $u->profile_pic ?? null,
                'employee_type' => $u->employee_type ?? null,
                'removed' => (bool) ($u->deleted_at ?? false),
                'families_used' => $used,
                'families_limit' => $limit,
                'custom_limit' => $custom,
                'limit_note' => $lim->note ?? null,
                'failed_runs' => (int) ($failed[$id] ?? 0),
                'ai_calls' => (int) ($a->calls ?? 0),
                'input_tokens' => (int) ($a->tin ?? 0),
                'output_tokens' => (int) ($a->tout ?? 0),
                'cost_usd' => round((float) ($a->cost ?? 0), 4),
                'devices' => (int) ($devices[$id]->n ?? 0),
                'last_used_at' => $last,
            ];
        })->sortByDesc('families_used')->values();

        return response()->json([
            'ready' => true,
            'enabled' => Archilens::enabled(),
            'env_enabled' => (bool) config('archilens.enabled'),
            'month' => $month,
            'default_monthly_families' => $default,
            'totals' => [
                'people' => $rows->count(),
                'families' => $rows->sum('families_used'),
                'ai_calls' => $rows->sum('ai_calls'),
                'cost_usd' => round($rows->sum('cost_usd'), 4),
                'devices' => $rows->sum('devices'),
            ],
            'rows' => $rows,
        ]);
    }

    /** GET /admin/archilens/users/{id}?month= : one person's families, recent AI calls, devices, history. */
    public function show(Request $request, int $id)
    {
        if (!Archilens::ready()) {
            return response()->json(['ready' => false]);
        }
        $month = $this->month($request);
        $u = DB::table('users')->where('id', $id)->first(['id', 'name', 'email', 'employee_type']);
        if (!$u) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return response()->json([
            'user' => $u,
            'quota' => Archilens::quota($id),
            'limit' => Archilens::limitFor($id),
            'runs' => DB::table('archilens_runs')->where('user_id', $id)->where('month', $month)->orderByDesc('id')->limit(200)
                ->get(['run_id', 'status', 'family_name', 'created_at', 'finished_at']),
            'recent_ai' => DB::table('archilens_usage')->where('user_id', $id)->orderByDesc('id')->limit(50)
                ->get(['created_at', 'provider', 'model', 'input_tokens', 'output_tokens', 'cost_usd', 'latency_ms', 'http_status', 'run_id']),
            'devices' => DB::table('archilens_tokens')->where('user_id', $id)->whereNull('revoked_at')->where('refresh_expires_at', '>', now())
                ->orderByDesc('last_used_at')->get(['id', 'device_name', 'revit_version', 'client_version', 'last_used_at', 'created_at']),
            'audit' => DB::table('archilens_audit')->where('user_id', $id)->orderByDesc('id')->limit(30)->get(['event', 'actor_id', 'ip', 'created_at']),
        ]);
    }

    /** GET /admin/archilens/settings */
    public function settings()
    {
        return response()->json([
            'ready' => Archilens::ready(),
            'settings' => Archilens::allSettings(),
            'env_enabled' => (bool) config('archilens.enabled'),
            'gateway_configured' => (string) config('archilens.gateway_secret') !== '' && (string) config('archilens.gateway_url') !== '',
        ]);
    }

    /** PUT /admin/archilens/settings */
    public function updateSettings(Request $request)
    {
        if (!Archilens::ready()) {
            return response()->json(['message' => 'Run the "Archilens add-in" database update first.'], 409);
        }
        $v = Validator::make($request->all(), [
            'enabled' => 'sometimes|boolean',
            'default_monthly_families' => 'sometimes|integer|min:0|max:100000',
            'min_supported_version' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\d+(\.\d+){0,3}$/'],
            'latest_version' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\d+(\.\d+){0,3}$/'],
            'download_url' => 'sometimes|nullable|url|max:300',
            'message' => 'sometimes|nullable|string|max:300',
            'allowed_models' => 'sometimes|array|max:30',
            'allowed_models.*' => 'string|max:80',
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }
        $before = Archilens::allSettings();
        foreach ($v->validated() as $k => $val) {
            if (in_array($k, ['min_supported_version', 'latest_version'], true) && ($val === null || $val === '')) {
                $val = '0.0.0';
            }
            if (in_array($k, ['download_url', 'message'], true) && $val === null) {
                $val = '';
            }
            if ($k === 'allowed_models') {
                $val = array_values(array_unique(array_filter(array_map('trim', (array) $val))));
            }
            Archilens::putSetting($k, $val);
        }
        $after = Archilens::allSettings();
        $changed = array_keys(array_filter($after, fn ($x, $k) => $x !== $before[$k], ARRAY_FILTER_USE_BOTH));
        Archilens::audit('settings_changed', null, (int) $request->user()->id, ['changed' => $changed, 'new' => array_intersect_key($after, array_flip($changed))], $request->ip());

        return response()->json(['ok' => true, 'settings' => $after]);
    }

    /**
     * PUT /admin/archilens/limits/{userId} {monthly_families: int|null, note?}
     * null = back to the company default, 0 = blocked from building families.
     */
    public function setLimit(Request $request, int $userId)
    {
        if (!Archilens::ready()) {
            return response()->json(['message' => 'Run the "Archilens add-in" database update first.'], 409);
        }
        $v = Validator::make($request->all(), [
            'monthly_families' => 'present|nullable|integer|min:0|max:100000',
            'note' => 'nullable|string|max:250',
        ]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }
        $user = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first(['id', 'user_role']);
        if (!$user || !Archilens::eligible(\App\Models\User::find($userId))) {
            return response()->json(['message' => 'Only Archilance admins and employees can use Archilens.'], 422);
        }
        $old = Archilens::limitFor($userId);
        $new = $request->input('monthly_families');
        $note = $request->filled('note') ? trim((string) $request->input('note')) : null;

        if ($new === null && $note === null) {
            DB::table('archilens_limits')->where('user_id', $userId)->delete();
        } else {
            DB::table('archilens_limits')->updateOrInsert(['user_id' => $userId], [
                'monthly_families' => $new === null ? null : (int) $new,
                'note' => $note,
                'updated_by' => $request->user()->id,
                'updated_at' => now(),
                'created_at' => now(),
            ]);
        }
        Archilens::audit('limit_changed', $userId, (int) $request->user()->id, ['from' => $old['limit'], 'to' => $new === null ? 'default' : (int) $new, 'note' => $note], $request->ip());

        return response()->json(['ok' => true, 'limit' => Archilens::limitFor($userId), 'quota' => Archilens::quota($userId)]);
    }

    /** DELETE /admin/archilens/devices/{id} : sign one add-in out. */
    public function revokeDevice(Request $request, int $id)
    {
        $row = DB::table('archilens_tokens')->where('id', $id)->whereNull('revoked_at')->first();
        if (!$row) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        Archilens::revokeToken($id, 'admin');
        Archilens::audit('revoked', (int) $row->user_id, (int) $request->user()->id, ['token_id' => $id, 'by' => 'admin'], $request->ip());

        return response()->json(['ok' => true]);
    }

    /** POST /admin/archilens/users/{id}/sign-out-all */
    public function signOutAll(Request $request, int $id)
    {
        $n = DB::table('archilens_tokens')->where('user_id', $id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_reason' => 'admin', 'updated_at' => now()]);
        Archilens::audit('revoked_all', $id, (int) $request->user()->id, ['count' => $n], $request->ip());

        return response()->json(['ok' => true, 'revoked' => $n]);
    }
}
