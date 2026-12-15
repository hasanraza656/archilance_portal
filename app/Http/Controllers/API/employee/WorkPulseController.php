<?php

namespace App\Http\Controllers\API\employee;

use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use App\Models\WorkSession;
use App\Traits\CalculatesIdleTime;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * GET /employee/work-pulse
 *
 * Raw material for the time tracker's "how is your week going" banner: net
 * worked seconds per calendar day for last week + this week so far, plus the
 * days the person is on approved leave. Deliberately data-only — the wording is
 * composed in the tracker, which also knows the company holiday calendar.
 *
 * Always scoped to the signed-in user (no id parameter), so unlike the
 * work-diary average endpoint there is nothing to guard against.
 *
 * TIME ZONE: sessions are stored in the server's zone (config app.timezone, Karachi), but a
 * person's "today" and "this week (Mon-Sun)" are THEIR local ones. The tracker therefore sends
 * `?tz=<IANA name>` (e.g. America/New_York) and days / the week boundary / "still running today"
 * are worked out in that zone. Without `tz` (older tracker builds) everything is exactly as
 * before, in the server's zone. Worked seconds are plain instants, so they are unaffected.
 */
class WorkPulseController extends Controller
{
    use CalculatesIdleTime;

    /** The zone the person asked for (a valid IANA name), else the server's zone. */
    private function requestedTimezone(Request $request): string
    {
        $tz = trim((string) $request->query('tz', ''));
        if ($tz !== '' && strlen($tz) <= 64 && preg_match('/^[A-Za-z0-9_\/+\-]+$/', $tz)) {
            try {
                new \DateTimeZone($tz);

                return $tz;
            } catch (\Throwable $e) {
                // unknown zone: fall through to the server's
            }
        }

        return config('app.timezone');
    }

    public function show(Request $request)
    {
        $user = Auth::user();
        $tz = $this->requestedTimezone($request);

        // "Today" and the Monday-Sunday week in the person's own zone.
        $today = Carbon::now($tz)->startOfDay();
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $lastWeekStart = $weekStart->copy()->subWeek();

        // Sessions are dated in the server's zone, which can be a day either side of the person's
        // date, so look one day wider and let the per-day bucket below decide.
        $sessions = WorkSession::where('user_id', $user->id)
            ->whereBetween('start_date', [
                $lastWeekStart->copy()->subDay()->toDateString(),
                $today->copy()->addDay()->toDateString(),
            ])
            ->get(['id', 'start_date', 'start_time', 'end_date', 'end_time', 'type', 'last_heartbeat']);

        $adjustments = $sessions->isEmpty()
            ? collect()
            : DB::table('session_time_adjustments')
                ->whereIn('session_id', $sessions->pluck('id'))
                ->get(['session_id', 'start_time', 'end_time'])
                ->groupBy('session_id');

        // Every day in range starts at zero so the client gets a dense list.
        $perDay = [];
        $manualPerDay = [];
        for ($d = $lastWeekStart->copy(); $d->lte($today); $d->addDay()) {
            $perDay[$d->toDateString()] = 0;
            $manualPerDay[$d->toDateString()] = 0;
        }

        foreach ($sessions as $session) {
            try {
                $start = Carbon::parse($session->start_date . ' ' . $session->start_time);
            } catch (\Throwable $e) {
                continue;
            }

            // The day this session belongs to, as the PERSON sees it (the stored start is server time).
            $localDay = $start->copy()->setTimezone($tz)->toDateString();

            if (empty($session->end_time)) {
                // Still running only counts if it started today; an old unclosed
                // session would otherwise inflate a past day with days of "work".
                if ($localDay !== $today->toDateString()) {
                    continue;
                }
                $end = WorkSession::confirmedEndOf($session); // now() while live, last heartbeat once pending
            } else {
                try {
                    $end = Carbon::parse(($session->end_date ?: $session->start_date) . ' ' . $session->end_time);
                } catch (\Throwable $e) {
                    continue;
                }
            }

            // A session that runs past the person's midnight is split there, so each day shows its own hours
            // (a 23:30-00:30 shift is 30 minutes yesterday and 30 minutes today, not 60 on the first day).
            $endLocal = $end->copy()->setTimezone($tz);
            $cursor = $start->copy()->setTimezone($tz)->startOfDay();
            for ($guard = 0; $cursor->lte($endLocal) && $guard < 8; $guard++, $cursor->addDay()) {
                $day = $cursor->toDateString();
                if (!array_key_exists($day, $perDay)) {
                    continue;
                }
                $segStart = $start->gt($cursor) ? $start->copy() : $cursor->copy()->setTimezone($start->getTimezone());
                $dayEnd = $cursor->copy()->addDay();
                $segEnd = $end->lt($dayEnd) ? $end->copy() : $dayEnd->copy()->setTimezone($end->getTimezone());
                if ($segEnd->lte($segStart)) {
                    continue;
                }

                $seconds = $this->sessionWorkedSeconds($adjustments->get($session->id, collect()), $segStart, $segEnd, empty($session->end_time) ? $end : null);
                $perDay[$day] += $seconds;
                if ($session->type === 'Manual') {
                    $manualPerDay[$day] += $seconds; // already inside worked_seconds; sent separately so the tracker can split it
                }
            }
        }

        return response()->json([
            'timezone' => $tz,
            'today' => $today->toDateString(),
            'weekday' => (int) $today->dayOfWeekIso, // 1 = Monday … 7 = Sunday
            'week_start' => $weekStart->toDateString(),
            'last_week_start' => $lastWeekStart->toDateString(),
            'days' => collect($perDay)
                ->map(fn ($seconds, $date) => ['date' => $date, 'worked_seconds' => (int) $seconds, 'manual_seconds' => (int) ($manualPerDay[$date] ?? 0)])
                ->values(),
            'leave_dates' => $this->leaveDates($user->id, $lastWeekStart, $today),
        ]);
    }

    /** Weekday dates inside [from, to] covered by an approved leave request. */
    private function leaveDates(int $userId, Carbon $from, Carbon $to): array
    {
        $leaves = LeaveRequest::where('user_id', $userId)
            ->where('status', 'Approved')
            ->where('start_date', '<=', $to->toDateString())
            ->where('end_date', '>=', $from->toDateString())
            ->get(['start_date', 'end_date']);

        $dates = [];
        foreach ($leaves as $leave) {
            try {
                $cursor = Carbon::parse($leave->start_date)->startOfDay();
                $last = Carbon::parse($leave->end_date)->startOfDay();
            } catch (\Throwable $e) {
                continue;
            }

            for (; $cursor->lte($last); $cursor->addDay()) {
                // Compare calendar dates, not instants: $from/$to are midnight in the person's zone,
                // the leave dates are plain dates.
                $date = $cursor->toDateString();
                if ($date < $from->toDateString() || $date > $to->toDateString() || $cursor->isWeekend()) {
                    continue;
                }
                $dates[$cursor->toDateString()] = true;
            }
        }

        return array_keys($dates);
    }
}
