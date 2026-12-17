<?php

namespace App\Services;

use App\Models\User;
use App\Models\WorkSession;
use App\Traits\CalculatesIdleTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Recap 2026" - one person's year in numbers (read-only, self only).
 *
 * Worked time is the same net-of-idle time the rest of the portal uses (CalculatesIdleTime), cut at the person's
 * own local hour boundaries, so a day, a weekday and the peak hour are all in THEIR time zone. Nothing here compares a
 * person with colleagues: every number is about themselves.
 */
class RecapService
{
    use CalculatesIdleTime;

    /** Is the feature switched on for this user at all (flag + test list + role)? Cheap, no queries. */
    public function isOpenFor(User $user): bool
    {
        if (!config('recap.enabled')) {
            return false;
        }
        $test = (array) config('recap.test_user_ids', []);
        if (!empty($test)) {
            return in_array((int) $user->id, $test, true);
        }

        return in_array((int) $user->user_role, (array) config('recap.roles', [3, 6, 7]), true);
    }

    /** The timezone asked for (valid IANA name) else the server's. */
    public function timezone(?string $tz): string
    {
        $tz = trim((string) $tz);
        if ($tz !== '' && strlen($tz) <= 64 && preg_match('/^[A-Za-z0-9_\/+\-]+$/', $tz)) {
            try {
                new \DateTimeZone($tz);

                return $tz;
            } catch (\Throwable $e) {
            }
        }

        return config('app.timezone');
    }

    /** @return array<string,mixed> */
    public function forUser(User $user, ?string $tzName = null): array
    {
        $tz = $this->timezone($tzName);
        $year = (int) config('recap.year', 2026);
        $minutes = (int) config('recap.cache_minutes', 30);
        $compute = fn () => $this->build($user, $tz, $year);

        if ($minutes <= 0) {
            return $compute();
        }

        return Cache::remember("recap:{$year}:{$user->id}:{$tz}", now()->addMinutes($minutes), $compute);
    }

    private function build(User $user, string $tz, int $year): array
    {
        $yStart = Carbon::create($year, 1, 1, 0, 0, 0, $tz);
        $yNextStart = Carbon::create($year + 1, 1, 1, 0, 0, 0, $tz);
        $now = Carbon::now($tz);
        $yEnd = $now->lt($yNextStart) ? $now->copy() : $yNextStart->copy();
        $today = $now->toDateString();

        // Earliest tracked work ever (tenure) - cheap, indexed by user.
        $firstEver = DB::table('work_sessions')->where('user_id', $user->id)->min('start_date');

        $sessions = WorkSession::where('user_id', $user->id)
            ->whereBetween('start_date', [
                $yStart->copy()->subDay()->toDateString(),
                $yNextStart->copy()->addDay()->toDateString(),
            ])
            ->get(['id', 'task_id', 'start_date', 'start_time', 'end_date', 'end_time', 'type', 'last_heartbeat']);

        $adjustments = collect();
        foreach ($sessions->pluck('id')->chunk(2000) as $ids) {
            $adjustments = $adjustments->concat(
                DB::table('session_time_adjustments')->whereIn('session_id', $ids)->get(['session_id', 'start_time', 'end_time'])
            );
        }
        $adjustments = $adjustments->groupBy('session_id');

        $perDay = [];       // 'Y-m-d' => seconds
        $perHour = array_fill(0, 24, 0);
        $perWeekday = array_fill(1, 7, 0);
        $perMonth = array_fill(1, 12, 0);
        $perTask = [];      // task_id => seconds
        $longestSession = ['seconds' => 0, 'date' => null];
        $manual = 0;

        foreach ($sessions as $s) {
            try {
                $start = Carbon::parse($s->start_date . ' ' . $s->start_time);
            } catch (\Throwable $e) {
                continue;
            }
            if (empty($s->end_time)) {
                // A running session counts only if it started today (an old unclosed one would add phantom days).
                if ($start->copy()->setTimezone($tz)->toDateString() !== $today) {
                    continue;
                }
                $end = WorkSession::confirmedEndOf($s);
                $open = $end;
            } else {
                try {
                    $end = Carbon::parse(($s->end_date ?: $s->start_date) . ' ' . $s->end_time);
                } catch (\Throwable $e) {
                    continue;
                }
                $open = null;
            }
            if ($end->lte($start)) {
                continue;
            }

            $merged = $this->mergeIdleIntervals($adjustments->get($s->id, collect()), $open);

            // Walk the session in local-hour slices; each slice is credited to its local day / hour / weekday / month.
            $cursor = $start->copy()->setTimezone($tz)->startOfHour();
            $sessionTotal = 0;
            for ($guard = 0; $cursor->lt($end) && $guard < 400; $guard++) {
                $sliceEnd = $cursor->copy()->addHour();
                $a = $start->gt($cursor) ? $start->copy() : $cursor->copy();
                $b = $end->lt($sliceEnd) ? $end->copy() : $sliceEnd->copy();
                $cursor = $sliceEnd;
                if ($b->lte($a)) {
                    continue;
                }
                $sec = max(0, (int) abs($b->diffInSeconds($a)) - $this->idleSecondsBetween($merged, $a, $b));
                if ($sec <= 0) {
                    continue;
                }
                $local = $a->copy()->setTimezone($tz);
                if ($local->lt($yStart) || $local->gte($yEnd->copy()->addSecond())) {
                    continue;
                }
                $day = $local->toDateString();
                $perDay[$day] = ($perDay[$day] ?? 0) + $sec;
                $perHour[(int) $local->format('G')] += $sec;
                $perWeekday[(int) $local->dayOfWeekIso] += $sec;
                $perMonth[(int) $local->month] += $sec;
                $sessionTotal += $sec;
            }

            if ($sessionTotal > 0) {
                if (!empty($s->task_id)) {
                    $perTask[(int) $s->task_id] = ($perTask[(int) $s->task_id] ?? 0) + $sessionTotal;
                }
                if ($s->type === 'Manual') {
                    $manual += $sessionTotal;
                }
                if ($sessionTotal > $longestSession['seconds']) {
                    $longestSession = ['seconds' => $sessionTotal, 'date' => $start->copy()->setTimezone($tz)->toDateString()];
                }
            }
        }

        $total = array_sum($perDay);
        $activeDays = count($perDay);
        ksort($perDay);

        // ---- eligibility -------------------------------------------------------------------------------------------
        $minTenure = (int) config('recap.min_tenure_days', 30);
        $tenureDays = $firstEver ? (int) Carbon::parse($firstEver, $tz)->startOfDay()->diffInDays($now->copy()->startOfDay()) : 0;
        $eligible = $tenureDays >= $minTenure && $total >= (float) config('recap.min_hours', 10) * 3600;

        // ---- days -------------------------------------------------------------------------------------------------
        $bestDay = ['date' => null, 'seconds' => 0];
        foreach ($perDay as $d => $sec) {
            if ($sec > $bestDay['seconds']) {
                $bestDay = ['date' => $d, 'seconds' => $sec];
            }
        }
        $streak = $this->longestStreak(array_keys(array_filter($perDay, fn ($s) => $s >= 900))); // a day counts from 15 minutes

        // ---- weekday / hour / month -------------------------------------------------------------------------------
        $busiestWeekday = $this->argMax($perWeekday);
        $peakHour = $this->argMax($perHour);
        $bestMonth = $this->argMax($perMonth);

        $dayparts = [
            'early' => array_sum(array_slice($perHour, 5, 5)),   // 05-09
            'day' => array_sum(array_slice($perHour, 10, 8)),    // 10-17
            'evening' => array_sum(array_slice($perHour, 18, 4)), // 18-21
            'night' => array_sum(array_slice($perHour, 22, 2)) + array_sum(array_slice($perHour, 0, 5)), // 22-04
        ];

        // ---- projects & tasks -------------------------------------------------------------------------------------
        $taskRows = empty($perTask) ? collect() : DB::table('project_tasks')
            ->whereIn('id', array_keys($perTask))
            ->get(['id', 'project_id', 'task_title'])->keyBy('id');
        $projectIds = $taskRows->pluck('project_id')->unique()->filter()->values();
        $projectNames = $projectIds->isEmpty() ? collect() : DB::table('projects')->whereIn('id', $projectIds)->pluck('project_name', 'id');

        $perProject = [];
        foreach ($perTask as $taskId => $sec) {
            $pid = $taskRows->get($taskId)->project_id ?? null;
            if ($pid) {
                $perProject[$pid] = ($perProject[$pid] ?? 0) + $sec;
            }
        }
        arsort($perProject);
        $projectTotal = array_sum($perProject) ?: 1;
        $topProjects = [];
        foreach (array_slice($perProject, 0, 5, true) as $pid => $sec) {
            $topProjects[] = [
                'name' => trim((string) ($projectNames[$pid] ?? 'Project')) ?: 'Project',
                'seconds' => (int) $sec,
                'share' => round($sec / $projectTotal * 100, 1),
            ];
        }
        arsort($perTask);
        $topTask = null;
        foreach (array_slice($perTask, 0, 1, true) as $taskId => $sec) {
            $row = $taskRows->get($taskId);
            $topTask = [
                'title' => trim((string) ($row->task_title ?? '')) ?: 'A task',
                'project' => $row && isset($projectNames[$row->project_id]) ? trim((string) $projectNames[$row->project_id]) : null,
                'seconds' => (int) $sec,
            ];
        }

        // ---- tasks finished this year (tasks the person is assigned to, completed in the year) --------------------
        $tasksCompleted = (int) DB::table('task_assignees as ta')
            ->join('project_tasks as pt', 'pt.id', '=', 'ta.task_id')
            ->where('ta.employee_id', $user->id)
            ->whereNull('pt.deleted_at')
            ->whereBetween('pt.completed_date', [$yStart->toDateString(), $yNextStart->copy()->subDay()->toDateString()])
            ->count();

        // ---- the player type --------------------------------------------------------------------------------------
        $topShare = $topProjects[0]['share'] ?? 0;
        $persona = $this->persona($streak['days'], $topShare, count($perProject), $dayparts, $total);

        return [
            'year' => $year,
            'timezone' => $tz,
            'eligible' => $eligible,
            'name' => $user->name,
            'tenure_days' => $tenureDays,
            'first_day' => $firstEver,
            'total_seconds' => (int) $total,
            'active_days' => $activeDays,
            'avg_seconds_per_active_day' => $activeDays ? (int) round($total / $activeDays) : 0,
            'best_day' => $bestDay,
            'longest_streak' => $streak,
            'longest_session' => $longestSession,
            'manual_seconds' => (int) $manual,
            'busiest_weekday' => $busiestWeekday ? ['iso' => $busiestWeekday, 'seconds' => (int) $perWeekday[$busiestWeekday]] : null,
            'weekdays' => array_values($perWeekday),
            'peak_hour' => $peakHour !== null ? ['hour' => $peakHour, 'seconds' => (int) $perHour[$peakHour]] : null,
            'hours' => array_values($perHour),
            'dayparts' => $dayparts,
            'best_month' => $bestMonth ? ['month' => $bestMonth, 'seconds' => (int) $perMonth[$bestMonth]] : null,
            'months' => array_values($perMonth),
            'projects_count' => count($perProject),
            'tasks_count' => count($perTask),
            'tasks_completed' => $tasksCompleted,
            'top_projects' => $topProjects,
            'top_task' => $topTask,
            'days' => $perDay, // 'Y-m-d' => seconds (active days only)
            'persona' => $persona,
        ];
    }

    /** Index with the largest value (first wins on a tie); null when everything is zero. */
    private function argMax(array $values): ?int
    {
        $best = null;
        $max = 0;
        foreach ($values as $k => $v) {
            if ($v > $max) {
                $max = $v;
                $best = (int) $k;
            }
        }

        return $best;
    }

    /**
     * Longest run of working days. Saturday and Sunday never break a run (nobody is expected to work them), so
     * Friday followed by Monday is consecutive; a missed Monday-Friday day ends the run.
     *
     * @param  string[]  $dates  sorted 'Y-m-d' dates with work
     * @return array{days:int,from:?string,to:?string}
     */
    private function longestStreak(array $dates): array
    {
        sort($dates);
        $best = ['days' => 0, 'from' => null, 'to' => null];
        $runStart = null;
        $runLen = 0;
        $prev = null;
        foreach ($dates as $d) {
            $cur = Carbon::parse($d);
            $consecutive = false;
            if ($prev) {
                $consecutive = true;
                for ($x = $prev->copy()->addDay(); $x->lt($cur); $x->addDay()) {
                    if ($x->isWeekday()) {
                        $consecutive = false;
                        break;
                    }
                }
            }
            if ($consecutive) {
                $runLen++;
            } else {
                $runLen = 1;
                $runStart = $d;
            }
            if ($runLen > $best['days']) {
                $best = ['days' => $runLen, 'from' => $runStart, 'to' => $d];
            }
            $prev = $cur;
        }

        return $best;
    }

    /** Pick one friendly "player type" from the person's own pattern. Priority: consistency, focus, range, time of day. */
    private function persona(int $streak, float $topShare, int $projects, array $dayparts, int $total): array
    {
        if ($total <= 0) {
            return ['key' => 'rising_star', 'reason' => []];
        }
        if ($streak >= 20) {
            return ['key' => 'marathoner', 'reason' => ['streak' => $streak]];
        }
        if ($projects >= 2 && $topShare >= 55) {
            return ['key' => 'deep_diver', 'reason' => ['share' => $topShare]];
        }
        if ($projects >= 6) {
            return ['key' => 'explorer', 'reason' => ['projects' => $projects]];
        }
        arsort($dayparts);
        $top = array_key_first($dayparts);
        if (($dayparts[$top] / $total) >= 0.4) {
            return ['key' => match ($top) {
                'early' => 'early_bird',
                'evening', 'night' => 'night_owl',
                default => 'steady_pro',
            }, 'reason' => ['share' => round($dayparts[$top] / $total * 100)]];
        }

        return ['key' => 'steady_pro', 'reason' => []];
    }
}
