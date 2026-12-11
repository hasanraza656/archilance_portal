<?php

namespace App\Services;

use App\Models\WorkSession;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything about correcting the start / end time of a work session:
 *  - the late-start guard used when the tracker starts a session,
 *  - the admin / Claude edit, with a history row for every change,
 *  - the list of sessions that look wrong.
 *
 * All of it is safe before the "session_time_edits" database update is applied (history is just skipped).
 */
class SessionTimeEdits
{
    /** A tracker "start" that reaches the server later than this after the time it claims is not trusted. */
    public const STALE_MINUTES = 30;

    /** No single session is longer than this when an admin edits it. */
    public const MAX_HOURS = 24;

    private static ?bool $ready = null;

    public static function tableReady(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Schema::hasTable('session_time_edits');
            } catch (\Throwable $e) {
                self::$ready = false;
            }
        }

        return self::$ready;
    }

    /** For tests: forget the cached "table exists" answer. */
    public static function forget(): void
    {
        self::$ready = null;
    }

    /**
     * The late-start guard. $claimed is the start the tracker says it had; $arrival is when the server really heard.
     * Returns the time to store as the start, and the claimed time when it was NOT trusted (else null).
     *
     * @return array{0:Carbon,1:?Carbon}
     */
    public static function guardStart(Carbon $claimed, Carbon $arrival): array
    {
        if ($claimed->lt($arrival->copy()->subMinutes(self::STALE_MINUTES))) {
            return [$arrival->copy(), $claimed->copy()];
        }

        return [$claimed, null];
    }

    /** Remember that the guard replaced a claimed start (so an admin can restore it if it was real offline work). */
    public static function logGuard(WorkSession $session, Carbon $claimed): void
    {
        self::write([
            'session_id' => $session->id,
            'user_id' => $session->user_id,
            'edited_by' => null,
            'source' => 'guard',
            'old_start' => $claimed,
            'new_start' => self::startOf($session),
            'claimed_start' => $claimed,
            'status' => 'pending',
            'reason' => 'The tracker reported a start time more than ' . self::STALE_MINUTES . ' minutes before the server heard about it, so the time the server heard was used instead.',
        ]);
    }

    /** The earliest proof the tracker was really working in this session (a screenshot or an activity row). */
    public static function firstEvidence(int $sessionId): ?Carbon
    {
        try {
            $shot = DB::table('screenshots')->where('session_id', $sessionId)->whereNull('deleted_at')->min('created_at');
            $act = DB::table('activity_logs')->where('session_id', $sessionId)->min('start_time');
        } catch (\Throwable $e) {
            return null;
        }
        $times = array_filter([$shot, $act]);
        if (!$times) {
            return null;
        }
        $first = min(array_map(fn ($t) => Carbon::parse($t, config('app.timezone'))->getTimestamp(), $times));

        return Carbon::createFromTimestamp($first, config('app.timezone'));
    }

    /**
     * A start the guard replaced was not always wrong: a laptop that was really offline for hours sends everything
     * at once, and its screenshots / activity carry their own times. When such proof exists, the claimed start is
     * given back, but only from 30 minutes before the first proof (time nobody can prove stays out).
     * Called when the session is stopped, by which time the queued screenshots have normally arrived.
     */
    public static function restoreIfProven(WorkSession $s): bool
    {
        if (!self::tableReady()) {
            return false;
        }
        $g = DB::table('session_time_edits')->where('session_id', $s->id)->where('source', 'guard')->where('status', 'pending')->orderByDesc('id')->first();
        if (!$g || !$g->claimed_start) {
            return false;
        }
        $first = self::firstEvidence((int) $s->id);
        $cur = self::startOf($s);
        if (!$first || !$cur) {
            return false;
        }
        $claimed = Carbon::parse($g->claimed_start, config('app.timezone'));
        $target = $first->copy()->subMinutes(30);
        if ($target->lt($claimed)) {
            $target = $claimed->copy();
        }
        if ($target->gte($cur)) {
            return false;
        }

        $s->start_date = $target->toDateString();
        $s->start_time = $target->format('H:i:s');
        $s->save();
        DB::table('session_time_edits')->where('id', $g->id)->update([
            'new_start' => $target->format('Y-m-d H:i:s'),
            'status' => 'restored',
            'reason' => 'Screenshots / activity prove the tracker was working while offline, so the earlier start was given back (from 30 minutes before the first proof).',
            'updated_at' => now(),
        ]);

        return true;
    }

    public static function startOf(WorkSession $s): ?Carbon
    {
        return self::join($s->start_date, $s->start_time);
    }

    public static function endOf(WorkSession $s): ?Carbon
    {
        if (empty($s->end_time)) {
            return null;
        }

        return self::join($s->end_date ?: $s->start_date, $s->end_time);
    }

    private static function join($date, $time): ?Carbon
    {
        if (empty($date) || empty($time)) {
            return null;
        }
        try {
            return Carbon::parse(substr((string) $date, 0, 10) . ' ' . substr((string) $time, -8), config('app.timezone'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Apply a new start and/or end to a session. Returns [session, error]. Nothing is changed on error.
     *
     * @param  array{start?:?string,end?:?string}  $new  full "Y-m-d H:i[:s]" strings; omit a key to leave that side alone
     */
    public static function apply(WorkSession $session, array $new, ?int $editedBy, string $source, string $reason, bool $force = false): array
    {
        $oldStart = self::startOf($session);
        $oldEnd = self::endOf($session);
        $start = array_key_exists('start', $new) && $new['start'] ? Carbon::parse($new['start'], config('app.timezone')) : $oldStart;
        $end = array_key_exists('end', $new) && $new['end'] ? Carbon::parse($new['end'], config('app.timezone')) : $oldEnd;

        if (!$start) {
            return [null, 'This session has no valid start time.'];
        }
        if ($end && $end->lte($start)) {
            return [null, 'The end time must be after the start time.'];
        }
        if ($start->gt(Carbon::now()->addMinutes(5)) || ($end && $end->gt(Carbon::now()->addMinutes(5)))) {
            return [null, 'A session cannot be in the future.'];
        }
        if ($end && $start->diffInHours($end, true) > self::MAX_HOURS) {
            return [null, 'A session cannot be longer than ' . self::MAX_HOURS . ' hours. Split it into two sessions or choose closer times.'];
        }

        if (!$force) {
            $clash = self::overlaps($session, $start, $end);
            if ($clash) {
                return [null, 'That overlaps another session of this employee (#' . $clash->id . ', ' . $clash->start_date . ' ' . $clash->start_time . ' to ' . ($clash->end_time ? ($clash->end_date ?: $clash->start_date) . ' ' . $clash->end_time : 'still running') . '). Change the times, or confirm the overlap on purpose.'];
            }
        }

        DB::transaction(function () use ($session, $start, $end, $oldStart, $oldEnd, $editedBy, $source, $reason) {
            $session->start_date = $start->toDateString();
            $session->start_time = $start->format('H:i:s');
            if ($end) {
                $session->end_date = $end->toDateString();
                $session->end_time = $end->format('H:i:s');
            }
            $session->save();

            self::write([
                'session_id' => $session->id,
                'user_id' => $session->user_id,
                'edited_by' => $editedBy,
                'source' => $source,
                'old_start' => $oldStart,
                'old_end' => $oldEnd,
                'new_start' => $start,
                'new_end' => $end,
                'reason' => mb_substr($reason, 0, 500),
            ]);

            // Whoever fixes a guard-corrected session has reviewed it.
            if (self::tableReady()) {
                DB::table('session_time_edits')->where('session_id', $session->id)->where('source', 'guard')->where('status', 'pending')
                    ->update(['status' => 'reviewed', 'updated_at' => now()]);
            }
        });

        return [$session->fresh(), null];
    }

    /** Another session of the same employee that overlaps [start, end] (a running one counts as open-ended). */
    public static function overlaps(WorkSession $session, Carbon $start, ?Carbon $end): ?WorkSession
    {
        $others = WorkSession::where('user_id', $session->user_id)
            ->where('id', '!=', $session->id)
            ->whereBetween('start_date', [$start->copy()->subDay()->toDateString(), ($end ?: Carbon::now())->copy()->addDay()->toDateString()])
            ->get();
        $myEnd = $end ?: Carbon::now();
        foreach ($others as $o) {
            $os = self::startOf($o);
            $oe = self::endOf($o) ?: Carbon::now();
            if ($os && $os->lt($myEnd) && $oe->gt($start)) {
                return $o;
            }
        }

        return null;
    }

    private static function write(array $row): void
    {
        if (!self::tableReady()) {
            \Log::info('session time change (history table not installed yet): ' . json_encode(array_map(fn ($v) => $v instanceof Carbon ? $v->toDateTimeString() : $v, $row)));

            return;
        }
        foreach (['old_start', 'old_end', 'new_start', 'new_end', 'claimed_start'] as $k) {
            if (isset($row[$k]) && $row[$k] instanceof Carbon) {
                $row[$k] = $row[$k]->format('Y-m-d H:i:s');
            }
        }
        $row['created_at'] = $row['updated_at'] = now();
        try {
            DB::table('session_time_edits')->insert($row);
        } catch (\Throwable $e) {
            \Log::warning('session_time_edits insert failed: ' . $e->getMessage());
        }
    }

    /** History of one session, newest first. */
    public static function history(int $sessionId): array
    {
        if (!self::tableReady()) {
            return [];
        }

        return DB::table('session_time_edits as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.edited_by')
            ->where('e.session_id', $sessionId)
            ->orderByDesc('e.id')
            ->get(['e.id', 'e.source', 'e.old_start', 'e.old_end', 'e.new_start', 'e.new_end', 'e.claimed_start', 'e.status', 'e.reason', 'e.created_at', 'u.name as edited_by_name'])
            ->map(fn ($r) => (array) $r)->all();
    }

    /**
     * Sessions that look wrong: a tracker session whose record was created long after the start time it claims.
     * Those with no screenshot and no activity are the clearest cases (nothing proves the time was worked).
     *
     * @return array<int,array<string,mixed>>
     */
    public static function suspects(int $days = 120, int $minLagMinutes = 120, int $limit = 200, ?int $userId = null): array
    {
        $since = Carbon::now()->subDays(max(1, min($days, 400)))->toDateString();
        $q = DB::table('work_sessions as w')
            ->join('users as u', 'u.id', '=', 'w.user_id')
            ->where('w.type', 'Auto')
            ->where('w.start_date', '>=', $since)
            ->whereNotNull('w.created_at')
            ->whereRaw('TIMESTAMPDIFF(MINUTE, TIMESTAMP(w.start_date, w.start_time), w.created_at) >= ?', [max(30, $minLagMinutes)]);
        if ($userId) {
            $q->where('w.user_id', $userId);
        }
        $rows = $q->orderByDesc('w.id')->limit(max(1, min($limit, 500)))->get([
            'w.id', 'w.user_id', 'u.name as employee', 'w.task_id', 'w.start_date', 'w.start_time', 'w.end_date', 'w.end_time', 'w.created_at',
            DB::raw('(select count(*) from screenshots s where s.session_id = w.id and s.deleted_at is null) as screenshots'),
            DB::raw('(select count(*) from activity_logs a where a.session_id = w.id) as activity'),
        ]);

        $out = [];
        foreach ($rows as $r) {
            $start = self::join($r->start_date, $r->start_time);
            $end = self::join($r->end_date ?: $r->start_date, $r->end_time);
            $arrived = Carbon::parse($r->created_at, config('app.timezone'));
            $out[] = [
                'id' => (int) $r->id,
                'user_id' => (int) $r->user_id,
                'employee' => $r->employee,
                'start' => $start?->format('Y-m-d H:i:s'),
                'end' => $end?->format('Y-m-d H:i:s'),
                'duration_minutes' => $start && $end ? (int) $start->diffInMinutes($end, true) : null,
                'server_heard_at' => $arrived->format('Y-m-d H:i:s'),
                'late_by_minutes' => $start ? (int) $start->diffInMinutes($arrived, true) : null,
                'screenshots' => (int) $r->screenshots,
                'activity_rows' => (int) $r->activity,
                'no_proof' => ((int) $r->screenshots === 0 && (int) $r->activity === 0),
                // The server-heard time is the best guess for the true start; never later than the end.
                'suggested_start' => ($end && $arrived->gte($end)) ? null : $arrived->format('Y-m-d H:i:s'),
            ];
        }

        return $out;
    }

    /** Sessions the guard already corrected that nobody has looked at yet. */
    public static function guardPending(int $limit = 100): array
    {
        if (!self::tableReady()) {
            return [];
        }

        return DB::table('session_time_edits as e')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.source', 'guard')->where('e.status', 'pending')
            ->orderByDesc('e.id')->limit($limit)
            ->get(['e.session_id', 'e.user_id', 'u.name as employee', 'e.claimed_start', 'e.new_start', 'e.created_at'])
            ->map(function ($r) {
                $row = (array) $r;
                $row['screenshots'] = (int) DB::table('screenshots')->where('session_id', $r->session_id)->whereNull('deleted_at')->count();
                $row['activity_rows'] = (int) DB::table('activity_logs')->where('session_id', $r->session_id)->count();
                $first = self::firstEvidence((int) $r->session_id);
                $claimed = $r->claimed_start ? Carbon::parse($r->claimed_start) : null;
                if ($first && $claimed) {
                    $t = $first->copy()->subMinutes(30);
                    $row['suggested_restore_start'] = ($t->lt($claimed) ? $claimed : $t)->format('Y-m-d H:i:s');
                }

                return $row;
            })->all();
    }
}
