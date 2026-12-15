<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\TrackerErrorReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * POST /api/tracker-error-report - the desktop tracker uploads the grouped problems it noticed on one day.
 *
 * Safe by design: it never fails loudly (the tracker ignores the answer), it identifies the person from the login
 * token (never from what the client claims), it caps everything it stores, and until the database update has been
 * applied it simply answers "not supported" without touching anything.
 */
class TrackerErrorReportController extends Controller
{
    private const MAX_EVENTS = 300;

    public function store(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['ok' => false], 401);
        }

        try {
            if (!Schema::hasTable('tracker_error_reports')) {
                return response()->json(['ok' => false, 'supported' => false]);
            }

            $date = (string) $request->input('log_date');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                return response()->json(['ok' => false, 'message' => 'bad date'], 422);
            }
            $day = Carbon::parse($date);
            if ($day->gt(now()->addDay()) || $day->lt(now()->subDays(40))) {
                return response()->json(['ok' => false, 'message' => 'date out of range'], 422);
            }

            $events = [];
            $occurrences = 0;
            $errors = 0;
            foreach (array_slice((array) $request->input('events', []), 0, self::MAX_EVENTS) as $e) {
                if (!is_array($e)) {
                    continue;
                }
                $count = max(1, min(1000000, (int) ($e['count'] ?? 1)));
                $level = ($e['level'] ?? 'error') === 'warn' ? 'warn' : 'error';
                $events[] = [
                    'cat' => $this->clip($e['cat'] ?? 'other', 24),
                    'level' => $level,
                    'src' => $this->clip($e['src'] ?? '', 16),
                    'msg' => $this->clip($e['msg'] ?? '', 700),
                    'stack' => $this->clip($e['stack'] ?? '', 1800),
                    'count' => $count,
                    'first' => $this->clip($e['first'] ?? '', 32),
                    'last' => $this->clip($e['last'] ?? '', 32),
                    'ctx' => $this->clip($e['ctx'] ?? '', 500),
                ];
                $occurrences += $count;
                if ($level === 'error') {
                    $errors++;
                }
            }

            $row = TrackerErrorReport::where('user_id', $user->id)->whereDate('log_date', $day->toDateString())->first()
                ?? new TrackerErrorReport(['user_id' => $user->id, 'log_date' => $day->toDateString()]);
            $row->user_name = $this->clip($user->name, 190);
            $row->user_email = $this->clip($user->email, 190);
            $row->app_version = $this->clip($request->input('app_version'), 40);
            $row->os = $this->clip($request->input('os'), 160);
            $row->events_count = count($events);
            $row->occurrences = $occurrences;
            $row->errors_count = $errors;
            $row->events = json_encode($events, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $row->save();

            return response()->json(['ok' => true]);
        } catch (\Throwable $e) {
            \Log::warning('Tracker error report not stored: ' . $e->getMessage());

            return response()->json(['ok' => false]);
        }
    }

    /**
     * GET /api/admin/tracker-versions - admin only. The desktop app version each person was last seen running, taken
     * from their newest daily report (the tracker sends its version and OS with every report it uploads).
     * Answers { versions: { "<user_id>": { version, os, seen } } }; people with no report are simply absent.
     */
    public function versions()
    {
        try {
            if (!Schema::hasTable('tracker_error_reports')) {
                return response()->json(['supported' => false, 'versions' => (object) []]);
            }

            $latest = TrackerErrorReport::query()
                ->whereNotNull('app_version')->where('app_version', '<>', '')
                ->selectRaw('user_id, MAX(log_date) AS last_day')
                ->groupBy('user_id');

            $rows = TrackerErrorReport::query()
                ->joinSub($latest, 'latest', function ($join) {
                    $join->on('tracker_error_reports.user_id', '=', 'latest.user_id')
                        ->on('tracker_error_reports.log_date', '=', 'latest.last_day');
                })
                ->whereNotNull('tracker_error_reports.app_version')->where('tracker_error_reports.app_version', '<>', '')
                ->orderByDesc('tracker_error_reports.updated_at')
                ->get([
                    'tracker_error_reports.user_id',
                    'tracker_error_reports.app_version',
                    'tracker_error_reports.os',
                    'tracker_error_reports.log_date',
                    'tracker_error_reports.updated_at',
                ]);

            $versions = [];
            foreach ($rows as $r) {
                if (isset($versions[$r->user_id])) {
                    continue; // one row per person and day, but stay safe if a day ever has two
                }
                $versions[$r->user_id] = [
                    'version' => $r->app_version,
                    'os' => $r->os,
                    'seen' => $r->updated_at ? $r->updated_at->toDateTimeString() : (string) $r->log_date,
                    'source' => 'report',
                ];
            }

            // The version sent with each session start (users.tracker_version) reaches everyone, not only
            // people whose tracker reported a problem. The newer of the two wins; the OS still comes from the
            // report, since a session start does not send it.
            if (Schema::hasColumn('users', 'tracker_version')) {
                $started = \DB::table('users')
                    ->whereNotNull('tracker_version')->where('tracker_version', '<>', '')
                    ->get(['id', 'tracker_version', 'tracker_version_seen_at']);
                foreach ($started as $u) {
                    $seen = $u->tracker_version_seen_at ? Carbon::parse($u->tracker_version_seen_at)->toDateTimeString() : null;
                    $current = $versions[$u->id] ?? null;
                    if (!$current || ($seen && (!$current['seen'] || $seen > $current['seen']))) {
                        $versions[$u->id] = [
                            'version' => $u->tracker_version,
                            'os' => $current['os'] ?? null,
                            'seen' => $seen,
                            'source' => 'session',
                        ];
                    }
                }
            }

            return response()->json(['supported' => true, 'versions' => (object) $versions]);
        } catch (\Throwable $e) {
            \Log::warning('Tracker versions not loaded: ' . $e->getMessage());

            return response()->json(['supported' => false, 'versions' => (object) []]);
        }
    }

    /**
     * GET /api/admin/tracker-errors - admin only. One row per person per day, newest first, with filters
     * (dates, person, kind, errors only) and totals for everything the filters match.
     */
    public function adminIndex(Request $request)
    {
        try {
            if (!Schema::hasTable('tracker_error_reports')) {
                return response()->json(['supported' => false]);
            }

            $q = TrackerErrorReport::query()->where('events_count', '>', 0);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('from'))) {
                $q->whereDate('log_date', '>=', $request->query('from'));
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('to'))) {
                $q->whereDate('log_date', '<=', $request->query('to'));
            }
            if ($request->filled('user_id')) {
                $q->where('user_id', (int) $request->query('user_id'));
            }
            $search = trim((string) $request->query('q', ''));
            if ($search !== '') {
                $like = '%' . addcslashes($search, '%_\\') . '%';
                $q->where(function ($w) use ($like) {
                    $w->where('user_name', 'like', $like)->orWhere('user_email', 'like', $like)->orWhere('events', 'like', $like);
                });
            }
            $cat = (string) $request->query('cat', '');
            if ($cat !== '' && isset(\App\Console\Commands\TrackerErrorDigest::CATEGORIES[$cat])) {
                $q->where('events', 'like', '%"cat":"' . $cat . '"%');
            } else {
                $cat = '';
            }
            $level = (string) $request->query('level', '');
            if (in_array($level, ['error', 'warn'], true)) {
                $q->where('events', 'like', '%"level":"' . $level . '"%');
            } else {
                $level = '';
            }

            // totals for everything the filters match (not only this page)
            $sum = ['people' => [], 'problems' => 0, 'occurrences' => 0, 'errors' => 0, 'byCat' => []];
            foreach ((clone $q)->limit(2000)->get(['user_id', 'events']) as $r) {
                $sum['people'][$r->user_id] = true;
                foreach ($r->eventList() as $e) {
                    if ($cat !== '' && ($e['cat'] ?? '') !== $cat) {
                        continue;
                    }
                    if ($level !== '' && ($e['level'] ?? '') !== $level) {
                        continue;
                    }
                    $sum['problems']++;
                    $sum['occurrences'] += (int) ($e['count'] ?? 1);
                    if (($e['level'] ?? '') === 'error') {
                        $sum['errors']++;
                    }
                    $k = $e['cat'] ?? 'other';
                    $sum['byCat'][$k] = ($sum['byCat'][$k] ?? 0) + (int) ($e['count'] ?? 1);
                }
            }
            arsort($sum['byCat']);

            $per = max(5, min(50, (int) $request->query('per_page', 15)));
            $page = $q->orderByDesc('log_date')->orderByDesc('updated_at')->orderByDesc('id')->paginate($per, ['*'], 'page', max(1, (int) $request->query('page', 1)));

            $rows = $page->getCollection()->map(function ($r) use ($cat, $level) {
                $events = array_values(array_filter($r->eventList(), fn ($e) => ($cat === '' || ($e['cat'] ?? '') === $cat) && ($level === '' || ($e['level'] ?? '') === $level)));
                usort($events, fn ($a, $b) => [($a['level'] ?? '') === 'error' ? 0 : 1, -($a['count'] ?? 1)] <=> [($b['level'] ?? '') === 'error' ? 0 : 1, -($b['count'] ?? 1)]);

                return [
                    'id' => $r->id,
                    'user' => ['id' => $r->user_id, 'name' => $r->user_name, 'email' => $r->user_email],
                    'date' => $r->log_date->toDateString(),
                    'app_version' => $r->app_version,
                    'os' => $r->os,
                    'problems' => $r->events_count,
                    'occurrences' => $r->occurrences,
                    'errors' => $r->errors_count,
                    'emailed_at' => $r->emailed_at?->toIso8601String(),
                    'received_at' => $r->updated_at?->toIso8601String(),
                    'events' => $events,
                ];
            })->values();

            $categories = [];
            foreach (\App\Console\Commands\TrackerErrorDigest::CATEGORIES as $key => [$label, $hint]) {
                $categories[] = ['key' => $key, 'label' => $label, 'hint' => $hint];
            }

            return response()->json([
                'supported' => true,
                'data' => $rows,
                'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
                'summary' => [
                    'people' => count($sum['people']),
                    'problems' => $sum['problems'],
                    'occurrences' => $sum['occurrences'],
                    'errors' => $sum['errors'],
                    'by_cat' => $sum['byCat'],
                ],
                'categories' => $categories,
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Tracker error list failed: ' . $e->getMessage());

            return response()->json(['supported' => true, 'failed' => true, 'data' => [], 'meta' => ['page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0], 'summary' => ['people' => 0, 'problems' => 0, 'occurrences' => 0, 'errors' => 0, 'by_cat' => []], 'categories' => []]);
        }
    }

    private function clip($value, int $max): string
    {
        $value = is_scalar($value) ? (string) $value : (is_array($value) ? json_encode($value) : '');

        return mb_substr($value, 0, $max);
    }
}
