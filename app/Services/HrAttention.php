<?php

namespace App\Services;

use App\Http\Controllers\API\admin\SummaryController;
use App\Models\EmployeeEvaluation;
use App\Models\InterneeRating;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Models\WorkSession;
use App\Traits\CalculatesIdleTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Who needs a conversation?" for the HR team.
 *
 * Reads what the portal already knows about each person (tracked hours, manual hours, idle time, leave, silent absences,
 * ratings, overdue tasks) for a date range, turns it into a few clearly named SIGNALS with a severity,
 * rolls them into one attention score, and writes a short plain-language summary of what looks wrong and what to ask.
 *
 * It only ever INFORMS. It changes nothing and judges nobody: every line says what the numbers are, and the summary always
 * leaves room for a reason the numbers cannot see (illness, a broken tracker, a project that ended).
 *
 * Hours rules are the Summary page's own (same exclusions, idle removed by CalculatesIdleTime, manual time kept apart from
 * tracked time, today never counted as a missed day, approved leave removed from the days expected), so the numbers here
 * agree with the rest of the portal.
 *
 * Fast on purpose: one pass over the sessions, a handful of grouped queries, and the finished result is cached for a few
 * minutes (the cache holds the heavy part only; follow-up state is added fresh on every request).
 */
class HrAttention
{
    use CalculatesIdleTime;

    public const CACHE_SECONDS = 300;
    /** Manual hours below this are ignored by the "Most manual hours" list (a few small entries are normal). */
    public const MANUAL_LIST_MIN_SECONDS = 5 * 3600;
    public const MAX_DAYS = 400;
    /** Longer than this and the "previous period" comparison is skipped (it would double the work for little value). */
    public const COMPARE_MAX_DAYS = 62;

    /** What a person with a full-time schedule is expected to record on a working day (the payroll policy's figure). */
    public static function hoursPerDay(): float
    {
        return WorkHoursPolicy::hoursPerDay();
    }

    /** Points per severity (1 mild, 2 worth a look, 3 serious). Combined so several problems add up without ever passing 100. */
    private const POINTS = [1 => 8, 2 => 18, 3 => 30];
    private const LEVEL_HIGH = 50;
    private const LEVEL_MEDIUM = 25;
    private const LEVEL_LOW = 18;

    public const SIGNALS = [
        'low_hours'   => ['label' => 'Low hours',        'icon' => 'solar:clock-circle-bold-duotone',     'order' => 1],
        'manual_heavy' => ['label' => 'Manual hours',     'icon' => 'solar:pen-new-square-linear',   'order' => 2],
        'absences'    => ['label' => 'Days with no record', 'icon' => 'solar:calendar-remove-bold-duotone', 'order' => 3],
        'leaves'      => ['label' => 'Many leaves',      'icon' => 'solar:calendar-mark-bold-duotone',     'order' => 4],
        'low_rating'  => ['label' => 'Low ratings',      'icon' => 'solar:star-bold-duotone',             'order' => 5],
        'declining'   => ['label' => 'Hours dropping',   'icon' => 'solar:graph-down-bold-duotone',       'order' => 6],
        'high_idle'   => ['label' => 'Inactive time',   'icon' => 'solar:pause-circle-bold-duotone',     'order' => 7],
        'overdue'     => ['label' => 'Late tasks',      'icon' => 'solar:danger-triangle-bold-duotone',  'order' => 8],
    ];

    /** The rules in plain words, shown to HR ("how does this work?") so the list is never a black box. */
    public static function rules(): array
    {
        $h = (int) self::hoursPerDay();

        return [
            ['key' => 'low_hours', 'label' => 'Low hours', 'text' => "The tracker recorded much less than a normal working day ({$h} hours) on the days they were expected to work. Days of approved leave and public holidays are not counted against them. Part-time staff are not checked on this."],
            ['key' => 'manual_heavy', 'label' => 'Manual hours', 'text' => 'Most of their hours were added manually instead of being recorded by the tracker. Manual hours cannot be checked with screenshots, so it is worth asking about.'],
            ['key' => 'absences', 'label' => 'Days with no record', 'text' => 'Working days with no time at all and no approved leave - for example a forgotten leave request, a broken tracker, or an unannounced day off.'],
            ['key' => 'leaves', 'label' => 'Many leaves', 'text' => 'A large part of the working days were approved leave. Maternity, paternity and marriage leave are never counted.'],
            ['key' => 'low_rating', 'label' => 'Low ratings', 'text' => 'Weekly ratings from their managers are low (it looks at the last four weeks or more, because ratings arrive late). You can see which manager gave which rating. Ratings of managers stay anonymous.'],
            ['key' => 'declining', 'label' => 'Hours dropping', 'text' => 'They are working clearly fewer hours than in the previous period of the same length, after a period with normal hours.'],
            ['key' => 'high_idle', 'label' => 'Inactive time', 'text' => 'A big share of their tracked time had no keyboard or mouse activity.'],
            ['key' => 'overdue', 'label' => 'Late tasks', 'text' => 'Several tasks assigned to them are past their due date and still open.'],
        ];
    }

    /* ----------------------------------------------------------------------------------------------------------------- */
    /* Ranges                                                                                                             */
    /* ----------------------------------------------------------------------------------------------------------------- */

    /** @return array{0:Carbon,1:Carbon,2:string,3:string} from, to (end of day), label, key */
    public static function resolveRange(?string $key, ?string $from = null, ?string $to = null): array
    {
        $today = Carbon::today();
        $key = in_array($key, ['this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'custom'], true) ? $key : 'this_month';

        switch ($key) {
            case 'this_week':
                $a = $today->copy()->startOfWeek(Carbon::MONDAY);
                $b = $today->copy();
                $label = 'This week';
                break;
            case 'last_week':
                $a = $today->copy()->subWeek()->startOfWeek(Carbon::MONDAY);
                $b = $a->copy()->addDays(6);
                $label = 'Last week';
                break;
            case 'last_month':
                $a = $today->copy()->subMonthNoOverflow()->startOfMonth();
                $b = $a->copy()->endOfMonth()->startOfDay();
                $label = 'Last month';
                break;
            case 'this_year':
                $a = $today->copy()->startOfYear();
                $b = $today->copy();
                $label = 'This year';
                break;
            case 'custom':
                try {
                    $a = Carbon::parse((string) $from)->startOfDay();
                    $b = Carbon::parse((string) $to)->startOfDay();
                } catch (\Throwable $e) {
                    throw new \InvalidArgumentException('Pick a valid start and end date.');
                }
                if ($b->lt($a)) {
                    [$a, $b] = [$b, $a];
                }
                if ($b->gt($today)) {
                    $b = $today->copy();
                }
                if ($a->gt($b)) {
                    $a = $b->copy();
                }
                if ($a->diffInDays($b) + 1 > self::MAX_DAYS) {
                    throw new \InvalidArgumentException('Pick a range of at most ' . self::MAX_DAYS . ' days.');
                }
                $label = 'Custom';
                break;
            default:
                $a = $today->copy()->startOfMonth();
                $b = $today->copy();
                $label = 'This month';
        }

        return [$a, $b->copy()->endOfDay(), $label, $key];
    }

    /* ----------------------------------------------------------------------------------------------------------------- */
    /* The list                                                                                                           */
    /* ----------------------------------------------------------------------------------------------------------------- */

    /**
     * Everyone who needs attention in the range, worst first, plus the headline numbers and a short overview.
     * Cached; pass $fresh to rebuild.
     */
    public function overview(Carbon $from, Carbon $to, bool $fresh = false): array
    {
        $key = 'hr_attention:v1:' . $from->toDateString() . ':' . $to->toDateString() . ':' . Carbon::today()->toDateString();
        if ($fresh) {
            Cache::forget($key);
        }
        $cached = true;
        $data = Cache::remember($key, self::CACHE_SECONDS, function () use ($from, $to, &$cached) {
            $cached = false;

            return $this->compute($from, $to);
        });
        $data['cached'] = $cached;

        return $data;
    }

    /** Everyone in scope, as users: real, active staff the Summary page also counts (no tests, outsource, executives). */
    private function scope(Carbon $from, Carbon $to)
    {
        $excluded = app(SummaryController::class)->excludedUserIds();
        $q = User::query()
            ->where('user_role', 3)
            ->whereNull('deleted_at')
            ->whereNotIn('id', $excluded)
            ->where(function ($w) use ($to) {
                $w->whereNull('joining_date')->orWhere('joining_date', '<=', $to->toDateString());
            });
        if (Schema::hasColumn('users', 'hire_end_date')) {
            $q->where(function ($w) use ($from) {
                $w->whereNull('hire_end_date')->orWhere('hire_end_date', '>=', $from->toDateString());
            });
        }

        return $q->get();
    }

    private function compute(Carbon $from, Carbon $to): array
    {
        @set_time_limit(120);
        $today = Carbon::today();
        $users = $this->scope($from, $to);
        $ids = $users->pluck('id')->map(fn ($i) => (int) $i)->all();

        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $compare = $days <= self::COMPARE_MAX_DAYS;
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $from->copy()->subDays($days)->startOfDay();

        $time = $this->timeFor($ids, $from, $to, $compare ? [$prevFrom, $prevTo] : null);
        $leaves = $this->leavesFor($ids, $from, $to, $compare ? [$prevFrom, $prevTo] : null);
        $off = $this->companyOffDays($time['cur']['perDay'], $ids, $from, $to);
        $offPrev = $compare ? $this->companyOffDays($time['prev']['perDay'], $ids, $prevFrom, $prevTo) : [];

        $ratingsFrom = $from->copy()->min($to->copy()->subDays(27))->startOfDay();
        $ratings = $this->ratingsFor($ids, $ratingsFrom, $to);
        $internee = $this->interneeFor($ids, $ratingsFrom, $to);
        $leadership = $this->leadershipFor($users, $to);
        $overdue = $this->overdueFor($ids);

        $items = [];
        $manualList = [];
        $healthy = 0;
        foreach ($users as $u) {
            $m = $this->metricsFor($u, $from, $to, $today, $time, $leaves, $off, $compare ? [$prevFrom, $prevTo] : null, $offPrev, $ratings, $internee, $leadership, $overdue, $days);
            $r = self::evaluate($m);
            // Everyone with a real amount of manual hours gets listed on its own (flagged or not), biggest first, so HR can
            // always ask "who types in a lot of hours?" - the main list only holds people with enough OTHER reasons too.
            if ($m['manual'] >= self::MANUAL_LIST_MIN_SECONDS) {
                $manualList[] = $this->shape($u, $m, $r['level'] === 'healthy' ? self::manualOnly($m) : $r);
            }
            if ($r['level'] === 'healthy') {
                $healthy++;
                continue;
            }
            $items[] = $this->shape($u, $m, $r);
        }
        usort($manualList, fn ($a, $b) => $b['metrics']['manual_s'] <=> $a['metrics']['manual_s'] ?: strcmp($a['name'], $b['name']));
        $manualList = array_slice($manualList, 0, 80);

        usort($items, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']));

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days, 'compared' => $compare],
            'generated_at' => Carbon::now()->toIso8601String(),
            'people' => count($users),
            'healthy' => $healthy,
            'items' => $items,
            'manual' => $manualList,
            'overview' => self::overviewText($items, count($users), $healthy),
            'rules' => self::rules(),
        ];
    }

    /* ----------------------------------------------------------------------------------------------------------------- */
    /* Gathering the facts                                                                                                */
    /* ----------------------------------------------------------------------------------------------------------------- */

    /**
     * One pass over the sessions of both periods. Per person and period: tracked, manual and idle seconds (clamped to the
     * period, like the Summary), a per-day split (by the session's start day) and the manual entries with / without proof.
     *
     * @return array{cur:array,prev:array}
     */
    private function timeFor(array $ids, Carbon $from, Carbon $to, ?array $prev): array
    {
        $out = ['cur' => ['by' => [], 'perDay' => []], 'prev' => ['by' => [], 'perDay' => []]];
        if (!$ids) {
            return $out;
        }
        $periods = ['cur' => [$from, $to]];
        if ($prev) {
            $periods['prev'] = [$prev[0], $prev[1]];
        }
        $lo = $prev ? $prev[0] : $from;
        $hasProof = Schema::hasColumn('work_sessions', 'proof_path');
        $cols = ['id', 'user_id', 'start_date', 'start_time', 'end_date', 'end_time', 'type', 'last_heartbeat'];
        if ($hasProof) {
            $cols[] = 'proof_path';
        }

        WorkSession::query()
            ->select($cols)
            ->whereIn('user_id', $ids)
            ->where(function ($q) use ($lo, $to) {
                $q->whereBetween('start_date', [$lo->toDateString(), $to->toDateString()])
                    ->orWhereBetween('end_date', [$lo->toDateString(), $to->toDateString()])
                    ->orWhere(function ($q2) use ($lo, $to) {
                        $q2->where('start_date', '<', $lo->toDateString())
                            ->where(function ($q3) use ($to) {
                                $q3->whereNull('end_date')->orWhere('end_date', '>', $to->toDateString());
                            });
                    });
            })
            ->orderBy('id')
            ->chunkById(1500, function ($chunk) use ($periods, $hasProof, &$out) {
                $adj = [];
                foreach (DB::table('session_time_adjustments')->whereIn('session_id', $chunk->pluck('id')->all())->get(['session_id', 'start_time', 'end_time']) as $a) {
                    $adj[$a->session_id][] = $a;
                }
                foreach ($chunk as $s) {
                    $start = $this->parse($s->start_date . ' ' . $s->start_time);
                    if (!$start) {
                        continue;
                    }
                    $end = is_null($s->end_time) ? WorkSession::confirmedEndOf($s) : $this->parse(($s->end_date ?? $s->start_date) . ' ' . $s->end_time);
                    if (!$end) {
                        continue;
                    }
                    $uid = (int) $s->user_id;
                    $manual = $s->type === 'Manual';
                    foreach ($periods as $pk => [$pf, $pt]) {
                        $cs = $start->greaterThan($pf) ? $start : $pf;
                        $ce = $end->lessThan($pt) ? $end : $pt;
                        if ($ce->lessThanOrEqualTo($cs)) {
                            continue;
                        }
                        $idle = $this->sessionIdleSeconds(collect($adj[$s->id] ?? []), $cs, $ce, is_null($s->end_time) ? $end : null);
                        $dur = (int) abs($ce->diffInSeconds($cs));
                        $worked = max(0, $dur - $idle);
                        if ($worked === 0 && $idle === 0) {
                            continue;
                        }
                        $row = &$out[$pk]['by'][$uid];
                        $row ??= ['t' => 0, 'm' => 0, 'i' => 0, 'm_n' => 0, 'm_proof' => 0, 'memos' => []];
                        $day = (string) $s->start_date;
                        if ($manual) {
                            $row['m'] += $worked;
                            $row['m_n']++;
                            if ($hasProof && !empty($s->proof_path)) {
                                $row['m_proof']++;
                            }
                            $out[$pk]['perDay'][$uid][$day]['m'] = ($out[$pk]['perDay'][$uid][$day]['m'] ?? 0) + $worked;
                        } else {
                            $row['t'] += $worked;
                            $row['i'] += $idle;
                            $out[$pk]['perDay'][$uid][$day]['t'] = ($out[$pk]['perDay'][$uid][$day]['t'] ?? 0) + $worked;
                        }
                        unset($row);
                    }
                }
            });

        return $out;
    }

    /** Approved leave per person: weekday dates for the period (and the previous one), request counts and types. */
    private function leavesFor(array $ids, Carbon $from, Carbon $to, ?array $prev): array
    {
        $out = ['cur' => [], 'prev' => [], 'now' => []];
        if (!$ids || !Schema::hasTable('leave_requests')) {
            return $out;
        }
        $lo = $prev ? $prev[0] : $from;
        $rows = LeaveRequest::whereIn('user_id', $ids)
            ->where('status', 'Approved')
            ->where('start_date', '<=', $to->toDateString())
            ->where('end_date', '>=', $lo->toDateString())
            ->get(['user_id', 'start_date', 'end_date', 'leave_type', 'reason']);

        $today = Carbon::today();
        foreach ($rows as $r) {
            $uid = (int) $r->user_id;
            $type = LeavePolicy::normalizeType($r->leave_type);
            $s = Carbon::parse($r->start_date)->startOfDay();
            $e = Carbon::parse($r->end_date)->startOfDay();
            if ($s->lte($today) && $e->gte($today)) {
                $out['now'][$uid] = true;
            }
            $counted = !in_array($type, [LeavePolicy::MATERNITY, LeavePolicy::PATERNITY, LeavePolicy::MARRIAGE], true);
            $periods = ['cur' => [$from, $to]];
            if ($prev) {
                $periods['prev'] = $prev;
            }
            foreach ($periods as $pk => [$pf, $pt]) {
                $a = $s->greaterThan($pf->copy()->startOfDay()) ? $s : $pf->copy()->startOfDay();
                $b = $e->lessThan($pt->copy()->startOfDay()) ? $e : $pt->copy()->startOfDay();
                if ($b->lt($a)) {
                    continue;
                }
                $req = &$out[$pk][$uid];
                $req ??= ['dates' => [], 'requests' => 0, 'unpaid' => 0, 'edge' => 0, 'types' => [], 'all_dates' => []];
                $req['requests']++;
                for ($d = $a->copy(); $d->lte($b); $d->addDay()) {
                    if ($d->isWeekend()) {
                        continue;
                    }
                    $ds = $d->toDateString();
                    $req['all_dates'][$ds] = true;          // any approved leave: the day is explained
                    if (!$counted) {
                        continue;
                    }
                    if (!isset($req['dates'][$ds])) {
                        $req['dates'][$ds] = true;           // counted towards "many leaves"
                        $label = LeavePolicy::label($type);
                        $req['types'][$label] = ($req['types'][$label] ?? 0) + 1;
                        if ($type === LeavePolicy::UNPAID) {
                            $req['unpaid']++;
                        }
                        if ($d->isMonday() || $d->isFriday()) {
                            $req['edge']++;
                        }
                    }
                }
                unset($req);
            }
        }

        return $out;
    }

    /**
     * Weekdays nobody (or almost nobody) worked: a public holiday or company day off. Those are not "missed" by anyone.
     * Only trusted when enough people recorded time in the period for the pattern to mean something.
     *
     * @return array<string,true>
     */
    private function companyOffDays(array $perDay, array $ids, Carbon $from, Carbon $to): array
    {
        $workers = [];
        $byDay = [];
        foreach ($perDay as $uid => $days) {
            foreach ($days as $d => $v) {
                if (($v['t'] ?? 0) + ($v['m'] ?? 0) > 0) {
                    $workers[$uid] = true;
                    $byDay[$d] = ($byDay[$d] ?? 0) + 1;
                }
            }
        }
        if (count($workers) < 8) {
            return [];
        }
        $off = [];
        $end = $to->copy()->startOfDay()->min(Carbon::yesterday());
        for ($d = $from->copy()->startOfDay(); $d->lte($end); $d->addDay()) {
            if ($d->isWeekend()) {
                continue;
            }
            if (($byDay[$d->toDateString()] ?? 0) < 0.2 * count($workers)) {
                $off[$d->toDateString()] = true;
            }
        }

        return $off;
    }

    /** Weekly evaluations: each rating with who gave it. @return array<int,array> */
    private function ratingsFor(array $ids, Carbon $from, Carbon $to): array
    {
        if (!$ids || !Schema::hasTable('employee_evaluations')) {
            return [];
        }
        $rows = EmployeeEvaluation::with('manager:id,name')
            ->whereIn('employee_id', $ids)
            ->whereDate('week_start', '>=', $from->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
            ->whereDate('week_start', '<=', $to->toDateString())
            ->orderBy('week_start')
            ->get();
        $by = [];
        foreach ($rows as $r) {
            $by[(int) $r->employee_id][] = $r;
        }

        return $by;
    }

    private function interneeFor(array $ids, Carbon $from, Carbon $to): array
    {
        if (!$ids || !Schema::hasTable('internee_ratings')) {
            return [];
        }
        $rows = InterneeRating::whereIn('internee_id', $ids)
            ->where('did_not_work', false)
            ->whereDate('rating_date', '>=', $from->toDateString())
            ->whereDate('rating_date', '<=', $to->toDateString())
            ->get();
        $by = [];
        foreach ($rows as $r) {
            if ($r->average_rating !== null) {
                $by[(int) $r->internee_id][] = (float) $r->average_rating;
            }
        }

        return $by;
    }

    /** The latest anonymous manager / executive score (out of 10) for those who are rated that way. */
    private function leadershipFor($users, Carbon $to): array
    {
        $svc = app(ManagerRatingService::class);
        if (!$svc->tableReady()) {
            return [];
        }
        $out = [];
        foreach ($users as $u) {
            if (!in_array($u->employee_type, ['Manager', 'Executive'], true)) {
                continue;
            }
            foreach ([0, 1, 2] as $back) {
                $monthStart = $to->copy()->startOfMonth()->subMonthsNoOverflow($back);
                try {
                    $s = $svc->score($u, $monthStart);
                } catch (\Throwable $e) {
                    break;
                }
                if (($s['final'] ?? null) !== null) {
                    $out[(int) $u->id] = ['final' => (float) $s['final'], 'weak' => array_values($s['weak_areas'] ?? []), 'month' => $monthStart->format('M Y')];
                    break;
                }
            }
        }

        return $out;
    }

    private function overdueFor(array $ids): array
    {
        if (!$ids || !Schema::hasTable('task_assignees')) {
            return [];
        }
        try {
            $rows = DB::table('task_assignees as ta')
                ->join('project_tasks as t', 't.id', '=', 'ta.task_id')
                ->whereIn('ta.employee_id', $ids)
                ->whereNull('t.deleted_at')
                ->whereNotNull('t.due_date')
                ->whereDate('t.due_date', '<', Carbon::today()->toDateString())
                ->whereNotIn('t.task_status', ['Completed', 'On Hold'])
                ->groupBy('ta.employee_id')
                ->get(['ta.employee_id', DB::raw('COUNT(*) as n'), DB::raw('MIN(t.due_date) as oldest')]);
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->employee_id] = ['n' => (int) $r->n, 'oldest_days' => (int) Carbon::parse($r->oldest)->diffInDays(Carbon::today())];
        }

        return $out;
    }


    /* ----------------------------------------------------------------------------------------------------------------- */
    /* One person's numbers                                                                                               */
    /* ----------------------------------------------------------------------------------------------------------------- */

    private function metricsFor(User $u, Carbon $from, Carbon $to, Carbon $today, array $time, array $leaves, array $off, ?array $prev, array $offPrev, array $ratings, array $internee, array $leadership, array $overdue, int $rangeDays): array
    {
        $id = (int) $u->id;
        $joined = $u->joining_date ? Carbon::parse($u->joining_date)->startOfDay() : null;
        $end = ($u->hire_end_date ?? null) ? Carbon::parse($u->hire_end_date)->startOfDay() : null;

        $cur = $time['cur']['by'][$id] ?? ['t' => 0, 'm' => 0, 'i' => 0, 'm_n' => 0, 'm_proof' => 0];
        $perDay = $time['cur']['perDay'][$id] ?? [];
        $lv = $leaves['cur'][$id] ?? ['dates' => [], 'requests' => 0, 'unpaid' => 0, 'edge' => 0, 'types' => [], 'all_dates' => []];

        // Days this person was expected to work: weekdays inside their employment, up to yesterday (today is still running),
        // not a company day off.
        $last = $to->copy()->startOfDay();
        if ($last->gte($today)) {
            $last = $today->copy()->subDay();
        }
        if ($end && $end->lt($last)) {
            $last = $end->copy();
        }
        $first = $from->copy()->startOfDay();
        if ($joined && $joined->gt($first)) {
            $first = $joined->copy();
        }
        $workdays = [];
        for ($d = $first->copy(); $d->lte($last); $d->addDay()) {
            if (!$d->isWeekend() && !isset($off[$d->toDateString()])) {
                $workdays[] = $d->toDateString();
            }
        }
        $leaveDays = 0;
        $absent = [];
        foreach ($workdays as $d) {
            if (isset($lv['all_dates'][$d])) {
                $leaveDays++;
                continue;
            }
            if ((($perDay[$d]['t'] ?? 0) + ($perDay[$d]['m'] ?? 0)) <= 0) {
                $absent[] = $d;
            }
        }
        $expected = count($workdays) - $leaveDays;
        $counted = count($lv['dates']);

        // The previous period, for "falling hours".
        $prevInfo = null;
        if ($prev) {
            $p = $time['prev']['by'][$id] ?? ['t' => 0];
            $pl = $leaves['prev'][$id] ?? ['all_dates' => []];
            $pFirst = $prev[0]->copy()->startOfDay();
            if ($joined && $joined->gt($pFirst)) {
                $pFirst = $joined->copy();
            }
            $pLast = $prev[1]->copy()->startOfDay();
            $pDays = 0;
            for ($d = $pFirst->copy(); $d->lte($pLast); $d->addDay()) {
                if (!$d->isWeekend() && !isset($offPrev[$d->toDateString()]) && !isset($pl['all_dates'][$d->toDateString()])) {
                    $pDays++;
                }
            }
            if ($pDays >= 3) {
                $prevInfo = ['tracked' => (int) $p['t'], 'days' => $pDays, 'avg' => (int) round($p['t'] / $pDays)];
            }
        }

        // Weekly tracked hours (for the little trend line): Monday-bucketed, newest last, at most 12 weeks.
        $weeks = [];
        foreach ($perDay as $d => $v) {
            $wk = Carbon::parse($d)->startOfWeek(Carbon::MONDAY)->toDateString();
            $weeks[$wk] = ($weeks[$wk] ?? 0) + ($v['t'] ?? 0);
        }
        ksort($weeks);
        $weeks = array_slice($weeks, -12, null, true);

        // Ratings.
        $evals = $ratings[$id] ?? [];
        $rating = null;
        if ($evals) {
            $pcts = array_values(array_filter(array_map(fn ($e) => $e->overall_percent, $evals), fn ($v) => $v !== null));
            if ($pcts) {
                $crit = [];
                foreach (array_keys(EmployeeEvaluation::WEIGHTS) as $k) {
                    $crit[$k] = array_sum(array_map(fn ($e) => (float) $e->{$k}, $evals)) / count($evals);
                }
                asort($crit);
                $weakKey = array_key_first($crit);
                $rating = [
                    'n' => count($pcts),
                    'avg' => round(array_sum($pcts) / count($pcts), 1),
                    'latest' => end($pcts),
                    'prior' => count($pcts) > 2 ? round(array_sum(array_slice($pcts, 0, -2)) / (count($pcts) - 2), 1) : null,
                    'min' => min($pcts),
                    'weak' => ($crit[$weakKey] ?? 10) < 7 ? self::criterionLabel($weakKey) : null,
                ];
            }
        }
        $in = $internee[$id] ?? [];
        $joinedDays = $joined ? (int) $joined->diffInDays($today, false) : null;
        $probation = $u->probation_period_end_date ?? null;

        return [
            'id' => $id,
            'name' => (string) $u->name,
            'first' => trim(explode(' ', trim((string) $u->name))[0] ?? '') ?: (string) $u->name,
            'team' => trim((string) $u->employee_team) ?: null,
            'type' => $u->employee_type,
            'part_time' => in_array(strtolower(trim((string) ($u->employment_type ?? ''))), ['part_time', 'part-time', 'parttime'], true),
            'range_days' => $rangeDays,
            'tracked' => (int) $cur['t'],
            'manual' => (int) $cur['m'],
            'idle' => (int) $cur['i'],
            'manual_entries' => (int) $cur['m_n'],
            'manual_with_proof' => (int) $cur['m_proof'],
            'work_days' => count($workdays),
            'expected_days' => $expected,
            'required' => (int) round($expected * self::hoursPerDay() * 3600),
            'avg' => $expected > 0 ? (int) round($cur['t'] / $expected) : 0,
            'prev' => $prevInfo,
            'leave_days' => $counted,
            'leave_explained' => $leaveDays,
            'leave_requests' => (int) $lv['requests'],
            'leave_unpaid' => (int) $lv['unpaid'],
            'leave_edge' => (int) $lv['edge'],
            'leave_types' => $lv['types'],
            'absent_days' => count($absent),
            'absent_dates' => array_slice($absent, 0, 14),
            'weeks' => array_values(array_map(fn ($s) => round($s / 3600, 1), $weeks)),
            'rating' => $rating,
            'internee' => $in ? ['n' => count($in), 'avg' => round(array_sum($in) / count($in), 2)] : null,
            'leadership' => $leadership[$id] ?? null,
            'overdue' => $overdue[$id]['n'] ?? 0,
            'overdue_oldest' => $overdue[$id]['oldest_days'] ?? 0,
            'joined' => $joined?->toDateString(),
            'joined_days_ago' => $joinedDays,
            'new_joiner' => $joinedDays !== null && $joinedDays >= 0 && $joinedDays <= 30,
            'probation_end' => $probation ? Carbon::parse($probation)->toDateString() : null,
            'on_leave_now' => !empty($leaves['now'][$id]),
            'leaving' => $end?->toDateString(),
        ];
    }

    private static function criterionLabel(string $k): string
    {
        return [
            'quality' => 'Quality of work', 'timely_delivery' => 'Timely delivery', 'communication' => 'Communication',
            'understanding' => 'Understanding of tasks', 'ownership_initiative' => 'Ownership & initiative', 'productivity' => 'Productivity',
        ][$k] ?? $k;
    }

    /* ----------------------------------------------------------------------------------------------------------------- */
    /* Judging the numbers (pure: no database, easy to test)                                                              */
    /* ----------------------------------------------------------------------------------------------------------------- */

    public static function hm(int|float $seconds): string
    {
        $s = (int) max(0, round($seconds));
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);

        return $h > 0 ? ($m > 0 ? "{$h}h {$m}m" : "{$h}h") : "{$m}m";
    }

    private static function sev(float $v, array $steps, bool $descending = false): int
    {
        // steps: [sev1, sev2, sev3] thresholds. ascending => value >= step; descending => value < step
        $sev = 0;
        foreach ($steps as $i => $t) {
            if ($descending ? $v < $t : $v >= $t) {
                $sev = $i + 1;
            }
        }

        return $sev;
    }

    public static function evaluate(array $m): array
    {
        $sig = [];
        $add = function (string $key, int $sev, string $value, string $headline, string $text, array $extra = []) use (&$sig) {
            if ($sev > 0) {
                $sig[$key] = ['key' => $key, 'label' => self::SIGNALS[$key]['label'], 'icon' => self::SIGNALS[$key]['icon'], 'sev' => $sev, 'value' => $value, 'headline' => $headline, 'text' => $text] + $extra;
            }
        };

        $tracked = $m['tracked'];
        $manual = $m['manual'];
        $recorded = $tracked + $manual;
        $req = $m['required'];
        $pct = $req > 0 ? $tracked / $req : null;

        // 1. low hours - only a clearly low figure counts (under half of a normal schedule)
        if (!$m['part_time'] && $m['expected_days'] >= 3 && $pct !== null) {
            $sev = self::sev($pct * 100, [50, 35, 20], true);
            $p = round($pct * 100);
            $add('low_hours', $sev, $p . '%', $tracked < 60 ? 'No time recorded by the tracker' : 'Recorded only ' . $p . '% of the expected hours', $tracked < 60 ? 'The tracker recorded nothing, but about ' . self::hm($req) . ' was expected over ' . $m['expected_days'] . ' working days.' : 'The tracker recorded ' . self::hm($tracked) . ' but about ' . self::hm($req) . ' was expected over ' . $m['expected_days'] . ' working days.', ['pct' => $p]);
        }

        // 2. mostly manual hours
        if ($recorded >= 3 * 3600) {
            $share = $manual / $recorded * 100;
            $sev = self::sev($share, [50, 65, 80]);
            if ($sev === 0 && $manual >= 10 * 3600 && $share >= 35) {
                $sev = 1;
            }
            $proofText = $m['manual_entries'] > 0 ? ' ' . $m['manual_with_proof'] . ' of ' . $m['manual_entries'] . ' manual ' . ($m['manual_entries'] === 1 ? 'entry has' : 'entries have') . ' an attachment.' : '';
            $p = round($share);
            $add('manual_heavy', $sev, $p . '%', $p . '% of their hours are manual hours', self::hm($manual) . ' of ' . self::hm($recorded) . ' were manual hours, added by hand instead of recorded by the tracker.' . $proofText, ['pct' => $p]);
        }

        // 3. working days with nothing at all
        if ($m['absent_days'] >= 3 && $m['expected_days'] > 0) {
            $ratio = $m['absent_days'] / max(1, $m['expected_days']);
            $sev = $ratio >= 0.30 && $m['absent_days'] >= 5 ? 3 : ($ratio >= 0.20 ? 2 : ($ratio >= 0.15 ? 1 : 0));
            $n = $m['absent_days'];
            $add('absences', $sev, $n . ' days', $n . ' working days with nothing recorded', $n . ' working days have no tracked time or manual hours, and no approved leave.', ['dates' => $m['absent_dates']]);
        }

        // 4. many leaves
        if ($m['leave_days'] >= 4) {
            $ratio = $m['leave_days'] / max(1, $m['work_days']);
            $sev = $ratio >= 0.55 && $m['leave_days'] >= 6 ? 3 : ($ratio >= 0.40 && $m['leave_days'] >= 5 ? 2 : ($ratio >= 0.30 ? 1 : 0));
            $edge = $m['leave_edge'] / $m['leave_days'] >= 0.6;
            $n = $m['leave_days'];
            $add('leaves', $sev, $n . ' days', $n . ' days of leave (' . round($ratio * 100) . '% of the working days)', $n . ' days of approved leave across ' . $m['leave_requests'] . ' request' . ($m['leave_requests'] === 1 ? '' : 's') . ($edge ? ', mostly on Mondays and Fridays.' : '.'), ['edge' => $edge]);
        }

        // 5. ratings (the weakest source decides)
        $rs = 0;
        $rv = '';
        $rh = '';
        $rt = '';
        if ($m['rating']) {
            $r = $m['rating'];
            $s1 = self::sev($r['avg'], [65, 55, 45], true);
            $drop = $r['prior'] !== null && ($r['prior'] - $r['avg']) >= 20 ? 1 : 0;
            $s1 = max($s1, $drop);
            if ($s1 > $rs) {
                $rs = $s1;
                $rv = round($r['avg']) . '%';
                $rh = 'Managers rate their work low (' . round($r['avg']) . '%)';
                $rt = 'Weekly ratings average ' . round($r['avg']) . '% over ' . $r['n'] . ' week' . ($r['n'] === 1 ? '' : 's') . ' (the latest is ' . round($r['latest']) . '%)' . ($r['weak'] ? '. The weakest area is "' . $r['weak'] . '"' : '') . ($drop ? ', down from ' . round($r['prior']) . '% earlier.' : '.');
            }
        }
        if ($m['internee']) {
            $s2 = self::sev($m['internee']['avg'], [3.2, 2.8, 2.4], true);
            if ($s2 > $rs) {
                $rs = $s2;
                $rv = $m['internee']['avg'] . '/5';
                $rh = 'Intern grades are low (' . $m['internee']['avg'] . ' out of 5)';
                $rt = 'Daily grades average ' . $m['internee']['avg'] . ' out of 5 over ' . $m['internee']['n'] . ' ratings.';
            }
        }
        if ($m['leadership']) {
            $s3 = self::sev($m['leadership']['final'], [6.5, 5.5, 4.5], true);
            if ($s3 > $rs) {
                $rs = $s3;
                $rv = $m['leadership']['final'] . '/10';
                $rh = 'Leadership score is low (' . $m['leadership']['final'] . ' out of 10)';
                $rt = 'Their leadership score for ' . $m['leadership']['month'] . ' is ' . $m['leadership']['final'] . ' out of 10' . ($m['leadership']['weak'] ? '; the weakest areas are ' . implode(' and ', array_slice($m['leadership']['weak'], 0, 2)) : '') . '. These ratings are anonymous.';
            }
        }
        $add('low_rating', $rs, $rv, $rh, $rt);

        // 6. hours dropping
        if ($m['prev'] && $m['expected_days'] >= 3 && $m['prev']['avg'] >= 3 * 3600) {
            $drop = ($m['prev']['avg'] - $m['avg']) / $m['prev']['avg'] * 100;
            $sev = self::sev($drop, [40, 55, 70]);
            $p = round($drop);
            $add('declining', $sev, '-' . $p . '%', 'Working ' . $p . '% fewer hours than before', 'The tracker recorded about ' . self::hm($m['avg']) . ' a day now, compared with ' . self::hm($m['prev']['avg']) . ' a day in the previous period.', ['pct' => $p]);
        }

        // 7. inactive time
        if ($tracked + $m['idle'] >= 6 * 3600) {
            $idlePct = $m['idle'] / ($tracked + $m['idle']) * 100;
            $sev = self::sev($idlePct, [40, 50, 65]);
            $p = round($idlePct);
            $add('high_idle', $sev, $p . '%', $p . '% of tracked time was inactive', 'Out of the time the tracker was running, ' . self::hm($m['idle']) . ' had no keyboard or mouse activity.', ['pct' => $p]);
        }

        // 8. late tasks
        $n = $m['overdue'];
        $add('overdue', self::sev($n, [5, 10, 20]), (string) $n, $n . ' tasks are late', $n . ' open tasks are past their due date' . ($m['overdue_oldest'] > 0 ? ' (the oldest by ' . $m['overdue_oldest'] . ' days).' : '.'));

        // Score: independent problems combine, so two real problems read as "high" without ever passing 100.
        $rest = 1.0;
        foreach ($sig as $s) {
            $rest *= 1 - self::POINTS[$s['sev']] / 100;
        }
        $score = (int) round((1 - $rest) * 100);
        $notes = [];
        if ($m['new_joiner'] && $score > 0) {
            $score = (int) round($score * 0.5);
            $notes[] = 'They joined ' . ($m['joined_days_ago'] === 0 ? 'today' : $m['joined_days_ago'] . ' day' . ($m['joined_days_ago'] === 1 ? '' : 's') . ' ago') . ' and are still settling in, so this is taken more gently.';
        }
        $level = $score >= self::LEVEL_HIGH ? 'high' : ($score >= self::LEVEL_MEDIUM ? 'medium' : ($score >= self::LEVEL_LOW ? 'low' : 'healthy'));
        if (!$sig) {
            $level = 'healthy';
        }

        uasort($sig, fn ($a, $b) => $b['sev'] <=> $a['sev'] ?: self::SIGNALS[$a['key']]['order'] <=> self::SIGNALS[$b['key']]['order']);
        $sig = array_values($sig);

        [$summary, $ask, $patterns] = self::narrate($m, $sig);

        return ['score' => $score, 'level' => $level, 'signals' => $sig, 'summary' => $summary, 'ask' => $ask, 'patterns' => $patterns, 'notes' => $notes];
    }

    private static function narrate(array $m, array $sig): array
    {
        $keys = array_column($sig, 'key');
        $has = fn (string $k) => in_array($k, $keys, true);
        $by = array_column($sig, null, 'key');
        $first = $m['first'];
        $patterns = [];
        $ask = [];

        if (!$sig) {
            return [[], [], []];
        }

        // What we noticed: the strongest facts as plain sentences (at most three).
        $noticed = implode(' ', array_map(fn ($s) => rtrim($s['headline'], '.') . '.', array_slice($sig, 0, 3)));

        // What it might mean: read the signals together, in words anyone can follow.
        $read = [];
        if ($has('low_hours') && $has('manual_heavy')) {
            $patterns[] = 'manual_covering_gap';
            $read[] = 'Manual hours seem to be covering for time the tracker did not record. Either the tracker is not being used or not working for ' . $first . ', or some of the work happens away from the computer.';
            $ask[] = 'I noticed a lot of your hours are manual hours. Is the tracker giving you trouble, or is some of your work away from the computer?';
        } elseif ($has('manual_heavy')) {
            $patterns[] = 'manual_heavy';
            $read[] = 'Much of the time is manual hours, which cannot be checked against screenshots.' . (($m['manual_entries'] > 0 && $m['manual_with_proof'] < $m['manual_entries']) ? ' Some entries have no attachment.' : '');
            $ask[] = 'Could you walk me through what the manual entries were for?';
        }
        if ($has('low_hours') && !$has('manual_heavy')) {
            $good = $m['rating'] && $m['rating']['avg'] >= 75;
            if ($has('leaves')) {
                $patterns[] = 'low_hours_with_leave';
                $read[] = 'The low hours go together with a lot of leave, so this may be about being available rather than about effort.';
            } elseif ($good) {
                $patterns[] = 'low_hours_good_quality';
                $read[] = 'Their managers rate the work well (' . round($m['rating']['avg']) . '%), so this looks more like a tracking, scheduling or workload question than a quality problem.';
            } else {
                $patterns[] = 'low_hours';
                $read[] = 'Hours are well below a normal working day. Common reasons: not enough work assigned, waiting on other people, the tracker not working, or something personal.';
            }
            $ask[] = 'How is your workload at the moment? Do you have enough to do, or are you waiting on something?';
        }
        if ($has('absences')) {
            $patterns[] = 'silent_absence';
            $read[] = 'Some working days have nothing recorded and no leave on file. They may be forgotten leave requests, tracker problems, or days off agreed informally.';
            $ask[] = 'I could not see any time or leave for ' . self::dates($by['absences']['dates'] ?? []) . '. Was something going on?';
        }
        if ($has('leaves')) {
            $patterns[] = 'leave_pattern';
            $read[] = ($by['leaves']['edge'] ?? false) ? 'Leave is often taken around the weekend (Mondays and Fridays). It is best to understand this kindly rather than assume anything.' : 'They have needed quite a lot of leave in this period.';
            $ask[] = 'Is everything okay? You have needed quite a few days off lately. Is there anything we can support you with?';
        }
        if ($has('declining')) {
            $patterns[] = 'sudden_drop';
            $read[] = 'Their hours were normal before and have dropped. A sudden change like this often points to something new (a personal matter, burnout, or a project ending), so a caring check-in is the right start.';
            $ask[] = 'You have been working fewer hours than usual lately. Is anything making it harder to work?';
        }
        if ($has('low_rating')) {
            if ($m['required'] > 0 && $m['tracked'] / max(1, $m['required']) >= 0.8) {
                $patterns[] = 'hours_fine_quality_low';
                $read[] = 'Their hours are fine but their ratings are low. This usually means they need more guidance or support with the work, not more effort.';
            } else {
                $patterns[] = 'low_rating';
                $read[] = 'Ratings from their managers are below what we would expect' . (($m['rating']['weak'] ?? null) ? ', mainly on "' . $m['rating']['weak'] . '"' : '') . '.';
            }
            $ask[] = 'Your recent ratings were lower than before. What would help you do your best work?';
        }
        if ($has('overdue') && !$has('low_hours')) {
            $patterns[] = 'overdue';
            $read[] = 'Many tasks are late although their hours look normal. They may have too much on their plate, or something is blocking them that nobody has mentioned.';
            $ask[] = 'Is anything blocking your tasks, or is there too much assigned at once?';
        }
        if ($has('high_idle')) {
            $patterns[] = 'high_idle';
            $read[] = 'A lot of tracked time had no keyboard or mouse activity. That can be reading, meetings or thinking time, or it can mean they are not engaged.';
        }

        $context = [];
        if ($m['new_joiner']) {
            $context[] = 'They joined recently, so settling in may explain part of this.';
        }
        if ($m['probation_end']) {
            $d = Carbon::parse($m['probation_end']);
            if ($d->isFuture() && Carbon::today()->diffInDays($d) <= 21) {
                $context[] = 'Their probation ends on ' . $d->format('j M') . '.';
            }
        }
        if ($m['on_leave_now']) {
            $context[] = 'They are on approved leave right now.';
        }
        if ($m['leaving']) {
            $context[] = 'Their last working day is ' . Carbon::parse($m['leaving'])->format('j M') . '.';
        }

        $summary = [['title' => 'What we noticed', 'text' => $noticed]];
        if ($read) {
            $summary[] = ['title' => 'What it might mean', 'text' => implode(' ', array_slice($read, 0, 3))];
        }
        $summary[] = ['title' => 'A good first step', 'text' => 'Have a friendly, private chat and listen first. These numbers cannot show illness, a broken tracker or something agreed with their manager.' . ($context ? ' ' . implode(' ', $context) : '')];

        return [$summary, array_slice(array_values(array_unique($ask)), 0, 4), $patterns];
    }

    private static function dates(array $dates): string
    {
        $dates = array_slice($dates, 0, 3);
        $fmt = array_map(fn ($d) => Carbon::parse($d)->format('D j M'), $dates);

        return $fmt ? implode(', ', $fmt) : 'some days';
    }

    /** The headline for the whole list, in plain words. */
    public static function overviewText(array $items, int $people, int $healthy): array
    {
        $talk = array_values(array_filter($items, fn ($i) => in_array($i['level'], ['high', 'medium'], true)));
        $watch = count($items) - count($talk);
        if (count($items) === 0) {
            return ['paragraphs' => ['Nobody stands out this period. ' . $people . ' people were checked and none needs a conversation.'], 'top' => [], 'teams' => [], 'talk' => 0, 'watch' => 0];
        }

        $count = [];
        foreach ($talk as $i) {
            foreach ($i['signals'] as $s) {
                $count[$s['key']] = ($count[$s['key']] ?? 0) + 1;
            }
        }
        arsort($count);
        $top = [];
        foreach (array_slice($count, 0, 4, true) as $k => $c) {
            $top[] = ['key' => $k, 'label' => self::SIGNALS[$k]['label'], 'count' => $c];
        }
        $teams = [];
        foreach ($talk as $i) {
            $t = $i['team'] ?: 'No team';
            $teams[$t] = ($teams[$t] ?? 0) + 1;
        }
        arsort($teams);
        $teamRows = [];
        foreach (array_slice($teams, 0, 5, true) as $t => $c) {
            $teamRows[] = ['team' => $t, 'count' => $c];
        }

        $nt = count($talk);
        $p1 = $nt === 0
            ? 'Nobody needs a conversation right now.' . ($watch ? ' ' . $watch . ' ' . ($watch === 1 ? 'person is' : 'people are') . ' worth keeping an eye on.' : '')
            : $nt . ' ' . ($nt === 1 ? 'person may need' : 'people may need') . ' a conversation' . ($watch ? ', and ' . $watch . ' more ' . ($watch === 1 ? 'is' : 'are') . ' worth keeping an eye on.' : '.');
        $p2 = $top ? 'The most common reason is ' . strtolower($top[0]['label']) . ' (' . $top[0]['count'] . ' ' . ($top[0]['count'] === 1 ? 'person' : 'people') . ')' . (count($top) > 1 ? ', then ' . strtolower($top[1]['label']) . ' (' . $top[1]['count'] . ').' : '.') : null;
        $p3 = null;
        $firstTeam = array_key_first($teams);
        if ($firstTeam !== null && $teams[$firstTeam] >= 3 && $teams[$firstTeam] >= 0.4 * $nt) {
            $p3 = $firstTeam . ' has the most (' . $teams[$firstTeam] . ' of ' . $nt . '). It may be worth asking that team\'s manager whether something is affecting the whole group.';
        }

        return ['paragraphs' => array_values(array_filter([$p1, $p2, $p3])), 'top' => $top, 'teams' => $teamRows, 'talk' => $nt, 'watch' => $watch];
    }

    /* ----------------------------------------------------------------------------------------------------------------- */
    /* Shaping for the screen                                                                                             */
    /* ----------------------------------------------------------------------------------------------------------------- */

    /** What to show for a person who is not otherwise flagged but has a lot of manual hours: just that fact, kindly. */
    private static function manualOnly(array $m): array
    {
        $recorded = $m['tracked'] + $m['manual'];
        $share = $recorded > 0 ? (int) round($m['manual'] / $recorded * 100) : 0;
        $proof = $m['manual_entries'] > 0 ? ' ' . $m['manual_with_proof'] . ' of ' . $m['manual_entries'] . ' manual ' . ($m['manual_entries'] === 1 ? 'entry has' : 'entries have') . ' an attachment.' : '';
        $sig = [
            'key' => 'manual_heavy', 'label' => self::SIGNALS['manual_heavy']['label'], 'icon' => self::SIGNALS['manual_heavy']['icon'], 'sev' => 0,
            'value' => $share . '%', 'headline' => self::hm($m['manual']) . ' of manual hours (' . $share . '% of their recorded time)',
            'text' => self::hm($m['manual']) . ' of ' . self::hm($recorded) . ' was entered manually instead of recorded by the tracker.' . $proof,
        ];

        return [
            'score' => 0, 'level' => 'info', 'signals' => [$sig], 'patterns' => [], 'notes' => [],
            'summary' => [
                ['title' => 'What we noticed', 'text' => $sig['headline'] . '.' . $proof],
                ['title' => 'A good first step', 'text' => 'This is not a problem by itself: some work really happens away from the computer. If it feels like a lot, a friendly question about what the entries were for is enough.'],
            ],
            'ask' => ['Could you walk me through what the manual entries were for?'],
        ];
    }

    /** The digits WhatsApp's link needs: no plus or spaces; a local 0xxxxxxxxxx number is treated as Pakistani (92). */
    public static function whatsappNumber(?string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);
        if ($d === '' || strlen($d) < 7) {
            return null;
        }
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        } elseif (str_starts_with($d, '0')) {
            $d = '92' . substr($d, 1);
        }

        return $d;
    }

    private function shape(User $u, array $m, array $r): array
    {
        return [
            'id' => (int) $u->id,
            'name' => (string) $u->name,
            'email' => $u->email,
            'phone' => $u->phone ?? null,
            'whatsapp' => self::whatsappNumber($u->phone ?? null),
            'profile_pic' => $u->profile_pic,
            'team' => $m['team'],
            'employee_type' => $u->employee_type,
            'part_time' => $m['part_time'],
            'joined' => $m['joined'],
            'score' => $r['score'],
            'level' => $r['level'],
            'signals' => $r['signals'],
            'summary' => $r['summary'],
            'ask' => $r['ask'],
            'patterns' => $r['patterns'],
            'notes' => $r['notes'],
            'metrics' => [
                'tracked_s' => $m['tracked'], 'manual_s' => $m['manual'], 'idle_s' => $m['idle'], 'required_s' => $m['required'],
                'expected_days' => $m['expected_days'], 'work_days' => $m['work_days'],
                'leave_days' => $m['leave_days'], 'absent_days' => $m['absent_days'],
                'manual_entries' => $m['manual_entries'], 'manual_with_proof' => $m['manual_with_proof'],
                'weeks' => $m['weeks'],
                'rating_avg' => $m['rating']['avg'] ?? null, 'rating_n' => $m['rating']['n'] ?? 0,
                'overdue' => $m['overdue'],
            ],
            'context' => [
                'new_joiner' => $m['new_joiner'], 'on_leave_now' => $m['on_leave_now'],
                'probation_end' => $m['probation_end'], 'leaving' => $m['leaving'],
            ],
        ];
    }

    /* ----------------------------------------------------------------------------------------------------------------- */
    /* One person in depth                                                                                                */
    /* ----------------------------------------------------------------------------------------------------------------- */

    public function detail(int $userId, Carbon $from, Carbon $to): ?array
    {
        $u = User::where('user_role', 3)->whereNull('deleted_at')->find($userId);
        if (!$u || in_array($userId, app(SummaryController::class)->excludedUserIds(), true)) {
            return null;
        }
        $ids = [$userId];
        $time = $this->timeFor($ids, $from, $to, null);
        $perDay = $time['cur']['perDay'][$userId] ?? [];
        $leaves = $this->leavesFor($ids, $from, $to, null);
        $lv = $leaves['cur'][$userId]['all_dates'] ?? [];
        $today = Carbon::today();

        // Company days off need everybody's data; for one person, use the cached overview's reading of the same range if present,
        // otherwise treat only weekends as off.
        $daily = [];
        $last = $to->copy()->startOfDay()->min($today);
        for ($d = $from->copy()->startOfDay(); $d->lte($last); $d->addDay()) {
            if ($d->isWeekend() && !isset($perDay[$d->toDateString()])) {
                continue;
            }
            $ds = $d->toDateString();
            $t = $perDay[$ds]['t'] ?? 0;
            $mm = $perDay[$ds]['m'] ?? 0;
            $daily[] = ['date' => $ds, 'tracked_h' => round($t / 3600, 2), 'manual_h' => round($mm / 3600, 2), 'leave' => isset($lv[$ds]), 'weekend' => $d->isWeekend(), 'today' => $d->isSameDay($today)];
        }

        // Every weekly evaluation with who gave it and how.
        $evals = [];
        if (Schema::hasTable('employee_evaluations')) {
            $ef = $from->copy()->min($to->copy()->subDays(27))->startOfWeek(Carbon::MONDAY);
            foreach (EmployeeEvaluation::with('manager:id,name,profile_pic')->where('employee_id', $userId)
                ->whereDate('week_start', '>=', $ef->toDateString())->whereDate('week_start', '<=', $to->toDateString())
                ->orderByDesc('week_start')->limit(40)->get() as $e) {
                $evals[] = [
                    'week_start' => $e->week_start?->toDateString(),
                    'overall' => $e->overall_percent,
                    'rater' => $e->manager ? ['id' => (int) $e->manager->id, 'name' => $e->manager->name, 'profile_pic' => $e->manager->profile_pic] : null,
                    'scores' => collect(array_keys(EmployeeEvaluation::WEIGHTS))->mapWithKeys(fn ($k) => [$k => ['label' => self::criterionLabel($k), 'score' => (int) $e->{$k}]])->all(),
                    'comment' => $e->comments ? mb_substr((string) $e->comments, 0, 400) : null,
                ];
            }
        }

        // Leave requests in the period (plain list).
        $leaveList = [];
        if (Schema::hasTable('leave_requests')) {
            foreach (LeaveRequest::where('user_id', $userId)->where('start_date', '<=', $to->toDateString())->where('end_date', '>=', $from->toDateString())
                ->orderByDesc('start_date')->limit(30)->get(['start_date', 'end_date', 'leave_type', 'status', 'reason']) as $l) {
                $leaveList[] = [
                    'start' => Carbon::parse($l->start_date)->toDateString(), 'end' => Carbon::parse($l->end_date)->toDateString(),
                    'type' => LeavePolicy::label(LeavePolicy::normalizeType($l->leave_type)), 'status' => $l->status,
                    'reason' => $l->reason ? mb_substr((string) $l->reason, 0, 200) : null,
                ];
            }
        }

        // Manual entries (hours added by hand, with or without proof).
        $manual = [];
        $hasProof = Schema::hasColumn('work_sessions', 'proof_path');
        $mq = WorkSession::where('user_id', $userId)->where('type', 'Manual')
            ->whereBetween('start_date', [$from->toDateString(), $to->toDateString()])->orderByDesc('start_date')->limit(25);
        $cols = ['id', 'start_date', 'start_time', 'end_date', 'end_time', 'memo_content'];
        if ($hasProof) {
            $cols[] = 'proof_path';
        }
        foreach ($mq->get($cols) as $s) {
            $a = $this->parse($s->start_date . ' ' . $s->start_time);
            $b = $s->end_time ? $this->parse(($s->end_date ?? $s->start_date) . ' ' . $s->end_time) : null;
            $manual[] = [
                'date' => (string) $s->start_date,
                'hours' => $a && $b ? round(abs($b->diffInSeconds($a)) / 3600, 2) : null,
                'memo' => $s->memo_content ? mb_substr(trim((string) $s->memo_content), 0, 160) : null,
                'has_proof' => $hasProof ? !empty($s->proof_path) : null,
            ];
        }

        $lead = null;
        $svc = app(ManagerRatingService::class);
        if (in_array($u->employee_type, ['Manager', 'Executive'], true) && $svc->tableReady()) {
            $lead = $this->leadershipFor(collect([$u]), $to)[$userId] ?? null;
        }

        return [
            'id' => $userId,
            'daily' => $daily,
            'evaluations' => $evals,
            'leaves' => $leaveList,
            'manual_entries' => $manual,
            'leadership' => $lead,   // anonymous: only the score and weak areas, never who rated
        ];
    }

    /** Compact, anonymous facts for the AI helper: numbers and a few of the person's own words, no contact details. */
    public static function aiFacts(array $item, ?array $detail): array
    {
        $f = [
            'first_name' => explode(' ', trim($item['name']))[0],
            'team' => $item['team'],
            'role' => $item['employee_type'],
            'part_time' => $item['part_time'],
            'level' => $item['level'],
            'signals' => array_map(fn ($s) => ['issue' => $s['label'], 'severity' => $s['sev'], 'detail' => $s['text']], $item['signals']),
            'context' => array_values(array_filter([
                $item['context']['new_joiner'] ? 'joined within the last 30 days' : null,
                $item['context']['on_leave_now'] ? 'on approved leave now' : null,
                $item['context']['probation_end'] ? 'probation ends ' . $item['context']['probation_end'] : null,
                $item['context']['leaving'] ? 'last working day ' . $item['context']['leaving'] : null,
            ])),
            'tracked' => self::hm($item['metrics']['tracked_s']),
            'manual' => self::hm($item['metrics']['manual_s']),
            'expected' => self::hm($item['metrics']['required_s']),
            'weekly_tracked_hours' => $item['metrics']['weeks'],
        ];
        if ($detail) {
            $f['manual_entry_notes'] = array_values(array_filter(array_map(fn ($e) => $e['memo'] ? mb_substr($e['memo'], 0, 100) : null, array_slice($detail['manual_entries'] ?? [], 0, 6))));
            $f['rating_comments'] = array_values(array_filter(array_map(fn ($e) => $e['comment'] ? mb_substr($e['comment'], 0, 140) : null, array_slice($detail['evaluations'] ?? [], 0, 4))));
        }

        return $f;
    }

    private function parse(string $v): ?Carbon
    {
        try {
            return Carbon::parse($v);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
