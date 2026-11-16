<?php

namespace App\Services;

use App\Models\LeaveRequest;
use App\Models\Project;
use App\Models\ProjectTask;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Puts the things a person cares about into their own Google / Outlook calendar, and keeps them up to date:
 * interviews (the interviewer, the person who planned it and the hiring team), job and task due dates, approved leave.
 * Each event is remembered (calendar_events) so a change updates it and a cancellation removes it: never duplicates.
 * A calendar problem never breaks the portal action that caused it.
 */
class CalendarSync
{
    /** @return array<int, array{key:string,label:string,hint:string,default:bool}> */
    public static function options(): array
    {
        return [
            ['key' => 'interviews', 'label' => 'Interviews', 'hint' => 'Interviews you take or that the hiring team plans, with a reminder.', 'default' => true],
            ['key' => 'project_due', 'label' => 'Job due dates', 'hint' => 'The due date of every job you are assigned to.', 'default' => true],
            ['key' => 'task_due', 'label' => 'Task due dates', 'hint' => 'The due date of tasks assigned to you (can be a lot).', 'default' => false],
            ['key' => 'leave', 'label' => 'My approved leave', 'hint' => 'Your approved leave days.', 'default' => false],
        ];
    }

    public static function defaultPrefs(): array
    {
        return collect(self::options())->mapWithKeys(fn ($o) => [$o['key'] => $o['default']])->all();
    }

    public static function prefs(object $conn): array
    {
        $saved = json_decode((string) $conn->prefs, true);

        return array_merge(self::defaultPrefs(), is_array($saved) ? array_intersect_key($saved, self::defaultPrefs()) : []);
    }

    public static function ready(): bool
    {
        try {
            return (bool) config('calendars.enabled') && Schema::hasTable('calendar_connections') && Schema::hasTable('calendar_events');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Is anyone connected? (a cheap check so portal actions cost nothing when nobody uses calendars) */
    public static function anyConnected(): bool
    {
        return self::ready() && DB::table('calendar_connections')->where('status', '!=', 'revoked')->exists();
    }

    /* ------------------------------------------------------------------ one event */

    private static function normalise(array $e): array
    {
        foreach (['start', 'end'] as $k) {
            if (isset($e[$k]) && $e[$k] instanceof Carbon) {
                $e[$k . '_iso'] = $e[$k]->copy()->utc()->toIso8601String();
            }
        }

        return $e;
    }

    /**
     * Create / change / remove one event in one calendar. $event = null removes it.
     * @return string created | updated | same | deleted | none | failed
     */
    public static function put(object $conn, string $source, int $sourceId, ?array $event, ?string &$token): string
    {
        $row = DB::table('calendar_events')->where('connection_id', $conn->id)->where('source', $source)->where('source_id', $sourceId)->first();
        if ($event === null) {
            if (!$row) {
                return 'none';
            }
            $token = $token ?: CalendarProviders::accessToken($conn);
            if (!$token) {
                return 'failed';
            }
            if (!CalendarProviders::delete($conn, $token, $row->remote_id)) {
                return 'failed';
            }
            DB::table('calendar_events')->where('id', $row->id)->delete();

            return 'deleted';
        }

        $hash = sha1(json_encode(self::normalise($event)));
        if ($row && $row->hash === $hash) {
            return 'same';
        }
        $token = $token ?: CalendarProviders::accessToken($conn);
        if (!$token) {
            return 'failed';
        }
        if ($row) {
            $r = CalendarProviders::update($conn, $token, $row->remote_id, $event);
            if ($r === 'ok') {
                DB::table('calendar_events')->where('id', $row->id)->update(['hash' => $hash, 'updated_at' => now()]);

                return 'updated';
            }
            if ($r !== 'gone') {
                return 'failed';
            }
            DB::table('calendar_events')->where('id', $row->id)->delete(); // they removed it from their calendar: make it again
        }
        $remote = CalendarProviders::create($conn, $token, $event);
        if (!$remote) {
            return 'failed';
        }
        DB::table('calendar_events')->insert(['connection_id' => $conn->id, 'source' => $source, 'source_id' => $sourceId, 'remote_id' => $remote, 'hash' => $hash, 'created_at' => now(), 'updated_at' => now()]);

        return 'created';
    }

    /* ------------------------------------------------------------------ interviews */

    public static function interviewEvent(object $iv, bool $forInterviewer): ?array
    {
        if (!in_array($iv->status, ['scheduled', 'live', 'done'], true)) {
            return null;
        }
        $cand = \App\Models\HiringCandidate::withTrashed()->find($iv->candidate_id);
        $start = Carbon::parse($iv->starts_at, 'UTC');
        $who = $iv->interviewer_user_id ? \App\Models\User::find($iv->interviewer_user_id)?->name : $iv->ext_name;

        return [
            'title' => 'Interview: ' . ($cand->name ?? 'candidate') . ($cand && $cand->position ? ' (' . $cand->position . ')' : ''),
            'description' => ($iv->level ?: 'Interview') . ' - round ' . $iv->round_no . ($who ? "\nInterviewer: " . $who : '') . ($iv->note && $forInterviewer ? "\nNote: " . $iv->note : ''),
            'url' => $forInterviewer ? HiringInterviews::joinUrl($iv->interviewer_token) : HiringInterviews::boardUrl((int) $iv->candidate_id),
            'location' => 'Online interview',
            'start' => $start,
            'end' => $start->copy()->addMinutes((int) $iv->duration_min),
            'reminder' => 15,
        ];
    }

    /** People whose calendar an interview belongs in. */
    private static function interviewPeople(object $iv): array
    {
        return array_values(array_unique(array_filter(array_merge(
            [(int) $iv->interviewer_user_id, (int) $iv->created_by],
            HiringInterviews::teamIds($iv)
        ))));
    }

    /** An interview was planned, changed, cancelled or finished: update everybody's calendar. Never throws. */
    public static function interview(int $interviewId): void
    {
        try {
            if (!self::anyConnected() || !HiringInterviews::ready()) {
                return;
            }
            $iv = HiringInterviews::row($interviewId);
            if (!$iv) {
                return;
            }
            $conns = DB::table('calendar_connections')->whereIn('user_id', self::interviewPeople($iv))->where('status', '!=', 'revoked')->get();
            foreach ($conns as $conn) {
                if (!(self::prefs($conn)['interviews'] ?? false)) {
                    continue;
                }
                $token = null;
                self::put($conn, 'interview', (int) $iv->id, self::interviewEvent($iv, (int) $iv->interviewer_user_id === (int) $conn->user_id), $token);
            }
        } catch (\Throwable $e) {
            \Log::info('Calendar sync (interview) failed: ' . $e->getMessage());
        }
    }

    /** Take an interview out of specific people's calendars (they were removed from it). Never throws. */
    public static function forget(int $interviewId, array $userIds): void
    {
        try {
            if (!self::anyConnected() || !$userIds) {
                return;
            }
            foreach (DB::table('calendar_connections')->whereIn('user_id', array_filter($userIds))->where('status', '!=', 'revoked')->get() as $conn) {
                $token = null;
                self::put($conn, 'interview', $interviewId, null, $token);
            }
        } catch (\Throwable $e) {
            \Log::info('Calendar sync (forget) failed: ' . $e->getMessage());
        }
    }

    /* ------------------------------------------------------------------ everything for one connection */

    /**
     * Bring one calendar fully up to date. $budget = the most remote changes to make in this run (the rest follows on
     * the next run), so connecting never makes anyone wait.
     * @return array{created:int, updated:int, deleted:int, failed:int, left:int}
     */
    public static function syncConnection(object $conn, int $budget = 80): array
    {
        $out = ['created' => 0, 'updated' => 0, 'deleted' => 0, 'failed' => 0, 'left' => 0];
        $prefs = self::prefs($conn);
        $token = null;
        $uid = (int) $conn->user_id;

        $apply = function (string $source, int $id, ?array $event) use ($conn, &$token, &$out, &$budget) {
            if ($budget <= 0) {
                $out['left']++;

                return;
            }
            $r = self::put($conn, $source, $id, $event, $token);
            if (in_array($r, ['created', 'updated', 'deleted'], true)) {
                $out[$r]++;
                $budget--;
            } elseif ($r === 'failed') {
                $out['failed']++;
                $budget--;
            }
        };

        // interviews: those in the last week and the future that involve this person
        if ($prefs['interviews'] && HiringInterviews::ready()) {
            $rows = DB::table('hiring_interviews')->where('starts_at', '>=', now()->subDays(7))->orderBy('starts_at')->limit(300)->get();
            foreach ($rows as $iv) {
                if (in_array($uid, self::interviewPeople($iv), true)) {
                    $apply('interview', (int) $iv->id, self::interviewEvent($iv, (int) $iv->interviewer_user_id === $uid));
                }
            }
        }

        // due dates and leave are pruned: what no longer qualifies (done, moved, switched off) is removed
        $wanted = ['project' => [], 'task' => [], 'leave' => []];
        if ($prefs['project_due']) {
            $projects = Project::query()->whereIn('id', DB::table('project_assignees')->where('employee_id', $uid)->select('project_id'))
                ->whereNotNull('due_date')->whereDate('due_date', '>=', now()->subDays(1)->toDateString())->whereDate('due_date', '<=', now()->addDays(365)->toDateString())
                ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['Completed']))->orderBy('due_date')->limit(300)->get();
            foreach ($projects as $p) {
                $wanted['project'][(int) $p->id] = ['title' => 'Job due: ' . $p->project_name, 'description' => 'Due date of the job "' . $p->project_name . '"', 'url' => rtrim((string) config('calls.portal_url'), '/') . '/jobs/' . $p->id, 'date' => Carbon::parse($p->due_date)->format('Y-m-d')];
            }
        }
        if ($prefs['task_due']) {
            $tasks = ProjectTask::query()->whereIn('id', DB::table('task_assignees')->where('employee_id', $uid)->select('task_id'))
                ->whereNotNull('due_date')->whereDate('due_date', '>=', now()->subDays(1)->toDateString())->whereDate('due_date', '<=', now()->addDays(180)->toDateString())
                ->where(fn ($q) => $q->whereNull('task_status')->orWhereNotIn('task_status', ['Completed']))->orderBy('due_date')->limit(300)->get();
            foreach ($tasks as $t) {
                $wanted['task'][(int) $t->id] = ['title' => 'Task due: ' . $t->task_title, 'description' => 'Due date of the task "' . $t->task_title . '"', 'url' => rtrim((string) config('calls.portal_url'), '/') . '/jobs/task/' . $t->id, 'date' => Carbon::parse($t->due_date)->format('Y-m-d')];
            }
        }
        if ($prefs['leave']) {
            $leaves = LeaveRequest::query()->where('user_id', $uid)->where('status', 'Approved')->whereDate('end_date', '>=', now()->toDateString())->limit(100)->get();
            foreach ($leaves as $l) {
                $wanted['leave'][(int) $l->id] = ['title' => 'On leave', 'description' => ucfirst((string) $l->leave_type) . ' leave (approved)', 'date' => Carbon::parse($l->start_date)->format('Y-m-d'), 'end_date' => Carbon::parse($l->end_date)->format('Y-m-d')];
            }
        }
        foreach ($wanted as $source => $events) {
            foreach ($events as $id => $event) {
                $apply($source, $id, $event);
            }
            $old = DB::table('calendar_events')->where('connection_id', $conn->id)->where('source', $source)->pluck('source_id');
            foreach ($old as $id) {
                if (!isset($events[(int) $id])) {
                    $apply($source, (int) $id, null);
                }
            }
        }

        // turning "interviews" off removes the ones we added
        if (!$prefs['interviews']) {
            foreach (DB::table('calendar_events')->where('connection_id', $conn->id)->where('source', 'interview')->pluck('source_id') as $id) {
                $apply('interview', (int) $id, null);
            }
        }

        $fresh = ['last_synced_at' => now(), 'updated_at' => now()];
        if ($out['failed'] === 0) {
            $fresh += ['status' => 'active', 'last_error' => null];
        }
        DB::table('calendar_connections')->where('id', $conn->id)->where('status', '!=', 'revoked')->update($fresh);

        return $out;
    }

    /** Remove everything we added to this calendar (used when disconnecting). Best effort. */
    public static function removeAll(object $conn): int
    {
        $n = 0;
        $token = CalendarProviders::accessToken($conn);
        if (!$token) {
            return 0;
        }
        foreach (DB::table('calendar_events')->where('connection_id', $conn->id)->get() as $row) {
            if (CalendarProviders::delete($conn, $token, $row->remote_id)) {
                $n++;
            }
        }

        return $n;
    }
}
