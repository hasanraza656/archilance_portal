<?php

namespace App\Services\Mcp\Tools;

use App\Models\ProjectTask;
use App\Models\User;
use App\Services\Mcp\Present;
use App\Services\Mcp\S;
use App\Services\Mcp\Tool;
use App\Services\Mcp\ToolContext;
use App\Services\Mcp\ToolError;
use Carbon\Carbon;

/**
 * Work diaries, hours and company-wide reports.
 * Hours always come from the portal's own calculations (idle time removed, overlaps merged) - never recomputed here.
 */
final class TimeTools
{
    private const SECTIONS = ['totals', 'employee_hours', 'customer_hours', 'project_hours', 'workload', 'idle_ratio', 'leave_summary', 'task_status', 'project_health', 'tracking_health', 'leave_availability', 'employee_activity', 'previous_totals', 'previous_leave_summary'];

    /** @return Tool[] */
    public static function all(): array
    {
        return [self::workDiary(), self::summaryReport(), self::averageHours(), self::addManualTime(), self::suspectSessions(), self::editSessionTimes()];
    }

    private static function workDiary(): Tool
    {
        return new Tool(
            'work_diary',
            'Work diary of an employee',
            'One employee\'s tracked time between two dates (default today): total worked, idle time, totals per day and per task, and optionally every session. Worked time already has idle time removed, exactly like the portal\'s Work Diary. Screenshots are not returned (only a count).',
            [
                'employee_id' => S::int('Employee user id (use find_people to look it up).', 1),
                'start_date' => S::date('From (default today)'),
                'end_date' => S::date('To (default = start_date)'),
                'task_id' => S::int('Only this task (and its sub-tasks).'),
                'project_id' => S::int('Only this project.'),
                'include_sessions' => S::bool('Also list every session (default false).'),
            ],
            ['employee_id'],
            Tool::READ,
            function (array $a, ToolContext $c) {
                $emp = User::withTrashed()->find($a['employee_id']);
                if (!$emp) {
                    throw new ToolError('Employee not found.');
                }
                $start = $a['start_date'] ?? $c->today();
                $end = $a['end_date'] ?? $start;
                if ($end < $start) {
                    throw new ToolError('end_date is before start_date.');
                }

                $r = $c->api->must($c->api->get('admin/work-session', array_filter([
                    'employee_id' => $emp->id,
                    'start_date' => $start,
                    'end_date' => $end,
                    'task_id' => $a['task_id'] ?? null,
                    'project_id' => $a['project_id'] ?? null,
                ])));

                $byDay = [];
                $byTask = [];
                $sessions = [];
                $idleTotal = 0;
                $netTotal = 0;
                $shots = 0;
                $running = 0;
                foreach ((array) ($r['data'] ?? []) as $s) {
                    $net = (int) ($s['raw_calculation']['net_seconds'] ?? 0);
                    $idle = (int) ($s['idle_seconds'] ?? 0);
                    $idleTotal += $idle;
                    $netTotal += $net;
                    $shots += count((array) ($s['screenshots'] ?? []));
                    $day = (string) ($s['start_date'] ?? '');
                    $byDay[$day] = ($byDay[$day] ?? ['seconds' => 0, 'sessions' => 0]);
                    $byDay[$day]['seconds'] += $net;
                    $byDay[$day]['sessions']++;
                    $tid = (int) ($s['task_id'] ?? 0);
                    $title = $s['task_detail']['task_title'] ?? null;
                    $byTask[$tid] = $byTask[$tid] ?? ['task_id' => $tid, 'title' => $title, 'seconds' => 0, 'sessions' => 0];
                    $byTask[$tid]['seconds'] += $net;
                    $byTask[$tid]['sessions']++;
                    if (($s['total_time'] ?? '') === 'Running') {
                        $running++;
                    }
                    $sessions[] = Present::clean([
                        'start' => trim(($s['start_date'] ?? '') . ' ' . ($s['start_time'] ?? '')),
                        'end' => !empty($s['end_time']) ? trim(($s['end_date'] ?? $s['start_date'] ?? '') . ' ' . $s['end_time']) : 'running',
                        'task' => $title,
                        'worked' => Present::hm($net),
                        'idle' => Present::hm($idle),
                        'type' => $s['type'] ?? null,
                        'memo' => $s['memo_content'] ?? null,
                    ]);
                }
                ksort($byDay);
                uasort($byTask, fn ($x, $y) => $y['seconds'] <=> $x['seconds']);

                $days = [];
                foreach ($byDay as $d => $v) {
                    $days[] = ['date' => $d, 'worked' => Present::hm($v['seconds']), 'sessions' => $v['sessions']];
                }
                $tasks = [];
                foreach ($byTask as $v) {
                    $tasks[] = Present::clean(['task_id' => $v['task_id'], 'title' => $v['title'], 'worked' => Present::hm($v['seconds']), 'sessions' => $v['sessions']]);
                }

                $out = [
                    'employee' => ['id' => (int) $emp->id, 'name' => $emp->name],
                    'range' => ['from' => $start, 'to' => $end],
                    'total_worked' => Present::hm($netTotal),
                    'total_idle_removed' => Present::hm($idleTotal),
                    'sessions' => count($sessions),
                    'timer_running_now' => $running > 0 ? true : null,
                    'screenshots_taken' => $shots,
                    'by_day' => $days,
                    'by_task' => array_slice($tasks, 0, 40),
                ];
                if (!empty($a['include_sessions'])) {
                    $out['session_list'] = array_slice($sessions, 0, 150);
                }
                if (count($r['data'] ?? []) >= 800) {
                    $out['_note'] = 'The portal caps one diary query at 800 sessions - narrow the date range for exact totals.';
                }

                return Present::clean($out);
            }
        );
    }

    private static function summaryReport(): Tool
    {
        return new Tool(
            'summary_report',
            'Company summary report',
            'The portal\'s Summary page as data: hours worked, idle ratio, manual time, per-employee and per-project hours, workload, task status snapshot, project health, tracking health, leave counts and availability for a date range (default: this week so far), with the previous period for comparison. Pick sections to keep it short. Values with "seconds" in their name also come with a readable "hm" twin.',
            [
                'start_date' => S::date('From (default Monday of this week)'),
                'end_date' => S::date('To (default today)'),
                'sections' => ['type' => 'array', 'description' => 'Which parts to return. Default: totals, employee_hours, project_hours, task_status, leave_summary. Options: ' . implode(', ', self::SECTIONS) . '.', 'items' => ['type' => 'string', 'enum' => self::SECTIONS]],
                'limit' => S::limit(25, 100),
            ],
            [],
            Tool::READ,
            function (array $a, ToolContext $c) {
                if (($a['start_date'] ?? null) && ($a['end_date'] ?? null) && $a['end_date'] < $a['start_date']) {
                    throw new ToolError('end_date is before start_date.');
                }
                $q = [];
                if (!empty($a['start_date']) && !empty($a['end_date'])) {
                    $q = ['start_date' => $a['start_date'], 'end_date' => $a['end_date']];
                } elseif (!empty($a['start_date']) || !empty($a['end_date'])) {
                    throw new ToolError('Pass both start_date and end_date, or neither.');
                }
                $r = $c->api->must($c->api->get('admin/summary', $q));

                $want = $a['sections'] ?? ['totals', 'employee_hours', 'project_hours', 'task_status', 'leave_summary'];
                $limit = $c->limit($a, 25, 100);
                $out = ['range' => $r['range'] ?? null, 'previous_range' => in_array('previous_totals', $want, true) || in_array('previous_leave_summary', $want, true) ? ($r['previous_range'] ?? null) : null];
                foreach ($want as $key) {
                    if (!array_key_exists($key, $r)) {
                        continue;
                    }
                    $v = $r[$key];
                    if (is_array($v) && array_is_list($v) && count($v) > $limit) {
                        $out[$key] = ['total' => count($v), 'shown' => $limit, 'items' => array_slice($v, 0, $limit)];
                    } else {
                        $out[$key] = $v;
                    }
                }

                return Present::durations(Present::clean($out));
            }
        );
    }

    private static function averageHours(): Tool
    {
        return new Tool(
            'employee_average_hours',
            'Average hours per day',
            'Average hours per working day for one employee over a range (default this week), excluding approved leave and (when the range includes today) today\'s unfinished day.',
            [
                'employee_id' => S::int('Employee user id.', 1),
                'start_date' => S::date('From'),
                'end_date' => S::date('To'),
            ],
            ['employee_id'],
            Tool::READ,
            function (array $a, ToolContext $c) {
                if (!empty($a['start_date']) xor !empty($a['end_date'])) {
                    throw new ToolError('Pass both start_date and end_date, or neither.');
                }
                $r = $c->api->must($c->api->get('admin/summary/employee/' . $a['employee_id'] . '/average', array_filter(['start_date' => $a['start_date'] ?? null, 'end_date' => $a['end_date'] ?? null])));
                $emp = User::withTrashed()->find($a['employee_id']);

                return Present::durations(Present::clean(['employee' => $emp ? ['id' => (int) $emp->id, 'name' => $emp->name] : null] + $r));
            }
        );
    }

    private static function addManualTime(): Tool
    {
        return new Tool(
            'add_manual_time',
            'Add manual time for an employee',
            'Record a block of manual work time for an EMPLOYEE on a task (like an employee\'s own manual entry; it counts toward hours and payroll). Needs confirm=true.',
            [
                'employee_id' => S::int('Employee user id.', 1),
                'task_id' => S::int('Task id the time belongs to.', 1),
                'start_date' => S::date('Start date'),
                'start_time' => S::str('Start time HH:MM (24-hour).', 8),
                'end_date' => S::date('End date'),
                'end_time' => S::str('End time HH:MM (24-hour).', 8),
                'memo' => S::str('Note shown in the diary.', 2000),
            ],
            ['employee_id', 'task_id', 'start_date', 'start_time', 'end_date', 'end_time'],
            Tool::DANGER,
            function (array $a, ToolContext $c) {
                self::checkTimes($a);
                $r = $c->api->must($c->api->post('admin/other-manual-time', array_filter([
                    'user_id' => $a['employee_id'],
                    'task_id' => $a['task_id'],
                    'start_date' => $a['start_date'],
                    'start_time' => $a['start_time'],
                    'end_date' => $a['end_date'],
                    'end_time' => $a['end_time'],
                    'memo_content' => $a['memo'] ?? null,
                ], fn ($v) => $v !== null)));

                return ['added' => true, 'session_id' => $r['work_session']['id'] ?? null];
            },
            function (array $a, ToolContext $c) {
                self::checkTimes($a);
                $emp = User::find($a['employee_id']);
                $task = ProjectTask::find($a['task_id']);
                $mins = (int) Carbon::parse($a['start_date'] . ' ' . $a['start_time'])->diffInMinutes(Carbon::parse($a['end_date'] . ' ' . $a['end_time']), false);

                return 'Add ' . Present::hm($mins * 60) . ' of MANUAL time for ' . ($emp->name ?? "user #{$a['employee_id']}") . ' on task "' . ($task->task_title ?? "#{$a['task_id']}") . "\" from {$a['start_date']} {$a['start_time']} to {$a['end_date']} {$a['end_time']}. This counts toward their worked hours and payroll.";
            }
        );
    }

    private static function suspectSessions(): Tool
    {
        return new Tool(
            'find_suspect_sessions',
            'Find work sessions with a wrong start time',
            'Lists tracker sessions whose record reached the server hours after the start time they claim (the tracker held the "start" while offline or crashing, so the whole gap counts as worked). Shows for each: employee, claimed start/end, when the server really heard, how late, screenshots and activity rows (none = nothing proves the time), and a suggested corrected start. Also lists sessions the automatic late-start guard already corrected. Use edit_session_times to fix one.',
            [
                'employee_id' => S::int('Only this employee.', 1),
                'days' => S::int('Look back this many days (default 120).', 1, 400),
                'min_lag_minutes' => S::int('Only sessions that were at least this late (default 120).', 30, 2000),
                'limit' => S::limit(50, 200),
            ],
            [],
            Tool::READ,
            function (array $a, ToolContext $c) {
                $r = $c->api->must($c->api->get('admin/work-session-review', array_filter([
                    'employee_id' => $a['employee_id'] ?? null,
                    'days' => $a['days'] ?? null,
                    'min_lag_minutes' => $a['min_lag_minutes'] ?? null,
                    'limit' => $a['limit'] ?? 50,
                ], fn ($v) => $v !== null)));

                return Present::clean([
                    'suspect_sessions' => $r['suspects'] ?? [],
                    'auto_corrected_waiting_for_review' => $r['auto_corrected'] ?? [],
                    '_note' => 'Times are Pakistan time. "suggested_start" is the moment the server heard about the session; confirm with the person if unsure.',
                ]);
            }
        );
    }

    private static function editSessionTimes(): Tool
    {
        return new Tool(
            'edit_session_times',
            'Change the start and/or end time of a work session',
            'Correct a tracker session\'s start and/or end time (for example a session that wrongly shows 14 hours). Old and new times, the reason and who did it are kept in the session\'s history. Refuses end-before-start, sessions over 24 hours, future times, and overlaps with the employee\'s other sessions unless allow_overlap=true. Needs confirm=true.',
            [
                'session_id' => S::int('Work session id (from work_diary with include_sessions, or find_suspect_sessions).', 1),
                'start_date' => S::date('New start date (give together with start_time).'),
                'start_time' => S::str('New start time HH:MM (24-hour, Pakistan time).', 8),
                'end_date' => S::date('New end date (give together with end_time).'),
                'end_time' => S::str('New end time HH:MM (24-hour, Pakistan time).', 8),
                'reason' => S::str('Why (shown in the session history).', 500),
                'allow_overlap' => S::bool('Allow overlapping another session of the same employee.'),
            ],
            ['session_id', 'reason'],
            Tool::DANGER,
            function (array $a, ToolContext $c) {
                self::checkEdit($a);
                $r = $c->api->must($c->api->put('admin/work-session/' . (int) $a['session_id'] . '/times', array_filter([
                    'start_date' => $a['start_date'] ?? null,
                    'start_time' => $a['start_time'] ?? null,
                    'end_date' => $a['end_date'] ?? null,
                    'end_time' => $a['end_time'] ?? null,
                    'reason' => $a['reason'],
                    'force' => !empty($a['allow_overlap']) ? true : null,
                    'source' => 'mcp',
                ], fn ($v) => $v !== null)));
                $s = $r['work_session'] ?? [];

                return Present::clean([
                    'updated' => true,
                    'session_id' => (int) $a['session_id'],
                    'start' => trim(($s['start_date'] ?? '') . ' ' . ($s['start_time'] ?? '')),
                    'end' => !empty($s['end_time']) ? trim(($s['end_date'] ?? '') . ' ' . $s['end_time']) : 'running',
                ]);
            },
            function (array $a, ToolContext $c) {
                self::checkEdit($a);
                $s = \App\Models\WorkSession::find($a['session_id']);
                if (!$s) {
                    throw new ToolError('Session not found.');
                }
                $emp = User::withTrashed()->find($s->user_id);
                $from = $s->start_date . ' ' . $s->start_time . ' to ' . ($s->end_time ? ($s->end_date ?: $s->start_date) . ' ' . $s->end_time : 'still running');
                $changes = [];
                if (!empty($a['start_date'])) {
                    $changes[] = "start becomes {$a['start_date']} {$a['start_time']}";
                }
                if (!empty($a['end_date'])) {
                    $changes[] = "end becomes {$a['end_date']} {$a['end_time']}";
                }

                return 'Change session #' . $s->id . ' of ' . ($emp->name ?? "user #{$s->user_id}") . " (now {$from}): " . implode(' and ', $changes) . '. This changes their worked hours and payroll. Reason: ' . $a['reason'];
            }
        );
    }

    private static function checkEdit(array $a): void
    {
        $hasStart = !empty($a['start_date']) || !empty($a['start_time']);
        $hasEnd = !empty($a['end_date']) || !empty($a['end_time']);
        if (!$hasStart && !$hasEnd) {
            throw new ToolError('Give a new start (start_date + start_time), a new end (end_date + end_time), or both.');
        }
        foreach ([['start_date', 'start_time'], ['end_date', 'end_time']] as [$d, $t]) {
            if ((!empty($a[$d])) !== (!empty($a[$t]))) {
                throw new ToolError("'{$d}' and '{$t}' must be given together.");
            }
            if (!empty($a[$t]) && !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $a[$t])) {
                throw new ToolError("'{$t}' must be a 24-hour time like 09:30.");
            }
        }
    }

    private static function checkTimes(array $a): void
    {
        foreach (['start_time', 'end_time'] as $k) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $a[$k])) {
                throw new ToolError("'{$k}' must be a 24-hour time like 09:30.");
            }
        }
        if (Carbon::parse($a['end_date'] . ' ' . $a['end_time'])->lte(Carbon::parse($a['start_date'] . ' ' . $a['start_time']))) {
            throw new ToolError('The end must be after the start.');
        }
    }
}
