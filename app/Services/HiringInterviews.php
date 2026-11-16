<?php

namespace App\Services;

use App\Models\HiringCandidate;
use App\Models\User;
use App\Support\HiringIcs;
use App\Support\HiringStages;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Everything about an interview: planning it, changing it, cancelling it, finishing it, and telling the right people
 * (candidate, interviewer, HR team) by email and in the portal. The controller only checks who may do what.
 */
class HiringInterviews
{
    public const LEVELS = ['HR screening', 'Technical interview', 'Manager interview', 'Final interview', 'Task review'];

    /** id => label. Pakistan first (the team), then where clients and candidates usually are. */
    public const TIMEZONES = [
        'Asia/Karachi' => 'Pakistan (PKT)',
        'Asia/Dubai' => 'Dubai (GST)',
        'Asia/Riyadh' => 'Saudi Arabia (AST)',
        'Asia/Kolkata' => 'India (IST)',
        'Europe/London' => 'United Kingdom',
        'Europe/Berlin' => 'Central Europe',
        'America/New_York' => 'US Eastern',
        'America/Chicago' => 'US Central',
        'America/Denver' => 'US Mountain',
        'America/Los_Angeles' => 'US Pacific',
        'Australia/Sydney' => 'Sydney',
        'UTC' => 'UTC',
    ];

    public static function ready(): bool
    {
        try {
            return Schema::hasTable('hiring_interviews');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /* ------------------------------------------------------------------ small helpers */

    public static function joinUrl(string $token): string
    {
        return rtrim((string) config('calls.portal_url'), '/') . '/interview/' . $token;
    }

    public static function boardUrl(int $candidateId): string
    {
        return rtrim((string) config('calls.portal_url'), '/') . '/hiring?candidate=' . $candidateId;
    }

    /** The planned moment, from a date + time written in a time zone, as UTC. Null when it makes no sense. */
    public static function startsFrom(string $date, string $time, string $tz): ?Carbon
    {
        if (!isset(self::TIMEZONES[$tz]) && !in_array($tz, timezone_identifiers_list(), true)) {
            return null;
        }
        try {
            $c = Carbon::createFromFormat('Y-m-d H:i', trim($date) . ' ' . trim($time), $tz);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$c || $c->format('Y-m-d H:i') !== trim($date) . ' ' . trim($time)) {
            return null;
        }

        return $c->utc();
    }

    public static function local(Carbon $utc, string $tz): Carbon
    {
        return $utc->copy()->setTimezone($tz);
    }

    /** "Tue 3 Nov 2026" */
    public static function dateText(Carbon $utc, string $tz): string
    {
        return self::local($utc, $tz)->format('D j M Y');
    }

    /** "3:00 PM PKT" */
    public static function timeText(Carbon $utc, string $tz): string
    {
        $l = self::local($utc, $tz);

        return $l->format('g:i A') . ' ' . $l->format('T');
    }

    private static function newToken(string $column): string
    {
        do {
            $t = Str::random(40);
        } while (DB::table('hiring_interviews')->where($column, $t)->exists());

        return $t;
    }

    private static function newRoomCode(): string
    {
        do {
            $c = 'iv-' . strtolower(Str::random(10));
        } while (DB::table('hiring_interviews')->where('room_code', $c)->exists());

        return $c;
    }

    /** Easy to read out loud: no 0/O or 1/I/L. */
    private static function newCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    public static function extCode(object $iv): ?string
    {
        if (empty($iv->ext_code)) {
            return null;
        }
        try {
            return Crypt::decryptString($iv->ext_code);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function row(int $id): ?object
    {
        return DB::table('hiring_interviews')->where('id', $id)->first();
    }

    public static function notifyIds(object $iv): array
    {
        $v = json_decode((string) $iv->notify_ids, true);

        return is_array($v) ? array_values(array_unique(array_map('intval', $v))) : [];
    }

    /** The people told about an interview besides the interviewer and the candidate (settings + this interview's extras). */
    public static function teamIds(object $iv): array
    {
        $ids = array_merge(HiringSetup::notifyUsers(), self::notifyIds($iv));
        if ($iv->interviewer_user_id) {
            $ids = array_diff($ids, [(int) $iv->interviewer_user_id]);
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private static function log(int $candidateId, ?int $userId, string $type, string $message, array $meta = []): void
    {
        DB::table('hiring_activity')->insert([
            'candidate_id' => $candidateId, 'user_id' => $userId, 'type' => $type, 'message' => mb_substr($message, 0, 500),
            'meta' => $meta ? json_encode($meta) : null, 'created_at' => now(),
        ]);
    }

    /** Put a candidate in a column (top of it), the same way dragging does. */
    public static function moveCandidate(HiringCandidate $c, string $to, ?int $userId, string $why): void
    {
        if (!HiringStages::valid($to) || $c->stage === $to) {
            return;
        }
        $from = $c->stage;
        $fields = ['stage' => $to, 'stage_changed_at' => now(), 'archived_at' => null, 'stage_order' => HiringCandidate::topOrder($to)];
        if ($from === 'rejected') {
            $fields['reject_reason'] = null;
        }
        if ($from === 'talent_pool') {
            $fields['revisit_on'] = null;
        }
        $c->update($fields);
        self::log($c->id, $userId, 'moved', 'Moved from "' . HiringStages::label($from) . '" to "' . HiringStages::label($to) . '" ' . $why, ['from' => $from, 'to' => $to]);
    }

    private static function interviewerName(object $iv, ?array $people = null): ?string
    {
        if ($iv->interviewer_user_id) {
            $u = $people[(int) $iv->interviewer_user_id] ?? User::find($iv->interviewer_user_id);

            return is_array($u) ? ($u['name'] ?? null) : ($u->name ?? null);
        }

        return $iv->ext_name ?: null;
    }

    /* ------------------------------------------------------------------ presenting */

    /** @var array<int, object|null> call id => call row, filled by primeCalls() so lists need one query, not one per row */
    private static array $callCache = [];

    public static function primeCalls(iterable $rows): void
    {
        // always start fresh, so a long-running worker can never show an old recording state
        self::$callCache = [];
        $ids = collect($rows)->pluck('call_id')->filter()->unique()->values();
        if ($ids->isEmpty() || !Schema::hasTable('calls')) {
            return;
        }
        foreach (DB::table('calls')->whereIn('id', $ids)->get(['id', 'recording_state', 'recording_seconds', 'status']) as $c) {
            self::$callCache[(int) $c->id] = $c;
        }
    }

    private static function callOf(object $iv): ?object
    {
        if (!$iv->call_id) {
            return null;
        }
        if (!array_key_exists((int) $iv->call_id, self::$callCache)) {
            self::$callCache[(int) $iv->call_id] = Schema::hasTable('calls') ? DB::table('calls')->where('id', $iv->call_id)->first(['id', 'recording_state', 'recording_seconds', 'status']) : null;
        }

        return self::$callCache[(int) $iv->call_id] ?? null;
    }

    /** @param array<int,array> $people id => ['id','name','pic'] */
    public static function present(object $iv, array $people = [], ?array $candidate = null, bool $links = true): array
    {
        $call = self::callOf($iv);
        $start = Carbon::parse($iv->starts_at, 'UTC');
        $end = $start->copy()->addMinutes((int) $iv->duration_min);
        $tz = $iv->tz ?: 'Asia/Karachi';
        $local = self::local($start, $tz);
        $open = in_array($iv->status, ['scheduled', 'live'], true);

        return [
            'id' => (int) $iv->id,
            'candidate_id' => (int) $iv->candidate_id,
            'candidate' => $candidate,
            'round_no' => (int) $iv->round_no,
            'level' => $iv->level,
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $end->toIso8601String(),
            'tz' => $tz,
            'tz_label' => self::TIMEZONES[$tz] ?? $tz,
            'date' => $local->format('Y-m-d'),
            'time' => $local->format('H:i'),
            'date_text' => $local->format('D j M Y'),
            'time_text' => $local->format('g:i A') . ' ' . $local->format('T'),
            'duration_min' => (int) $iv->duration_min,
            'status' => $iv->status,
            'overdue' => $open && $end->lt(now()->subMinutes(15)),
            'interviewer' => $iv->interviewer_user_id ? ($people[(int) $iv->interviewer_user_id] ?? ['id' => (int) $iv->interviewer_user_id, 'name' => 'Unknown', 'pic' => null]) : null,
            'external' => $iv->interviewer_user_id ? null : ['name' => $iv->ext_name, 'email' => $iv->ext_email],
            'notify_ids' => self::notifyIds($iv),
            'note' => $iv->note,
            'decision' => $iv->decision,
            'score' => $iv->score !== null ? (float) $iv->score : null,
            'summary' => $iv->summary,
            'done_at' => $iv->done_at,
            'cancel_reason' => $iv->cancel_reason,
            'candidate_joined' => (bool) $iv->candidate_joined_at,
            'recording_state' => $call->recording_state ?? 'none',
            'recording_seconds' => $call->recording_seconds ?? null,
            'links' => $links ? [
                'candidate' => self::joinUrl($iv->candidate_token),
                'interviewer' => self::joinUrl($iv->interviewer_token),
            ] : null,
            'external_code' => $links && !$iv->interviewer_user_id ? self::extCode($iv) : null,
            // ready-to-paste WhatsApp message for the candidate (only while the interview is still ahead)
            'invite_text' => $links && $open && !empty($candidate['name']) ? self::inviteFor($iv, (string) $candidate['name']) : null,
        ];
    }

    /** What was marked during the interview, for HR's review: per criterion (with who gave what) and the questions asked. */
    public static function reviewDetails(object $iv): array
    {
        $rows = DB::table('hiring_interview_grades as g')->join('hiring_criteria as c', 'c.id', '=', 'g.criterion_id')
            ->where('g.interview_id', $iv->id)->orderBy('c.sort_order')->orderBy('c.id')
            ->get(['g.criterion_id', 'c.name', 'c.weight', 'g.score', 'g.comment', 'g.graded_by_name']);
        $grades = $rows->groupBy('criterion_id')->map(fn ($list) => [
            'name' => $list->first()->name, 'weight' => (int) $list->first()->weight, 'average' => round((float) $list->avg('score'), 2),
            'marks' => $list->map(fn ($m) => ['by' => $m->graded_by_name ?: 'Interviewer', 'score' => (int) $m->score, 'comment' => $m->comment])->values(),
        ])->values();
        $asked = DB::table('hiring_interview_questions')->where('interview_id', $iv->id)->orderBy('id')->get(['question', 'rating', 'note'])
            ->map(fn ($q) => ['question' => $q->question, 'rating' => $q->rating, 'note' => $q->note])->values();

        return ['grades' => $grades, 'asked' => $asked];
    }

    /** A candidate sent a test task: note it, move them to "Test task", tell the team (one email per ten minutes at most). */
    public static function testSubmitted(HiringCandidate $c, object $iv, string $fileName): void
    {
        self::log((int) $c->id, null, 'file', 'The candidate sent a test task file: ' . $fileName, ['interview_id' => (int) $iv->id]);
        if (in_array($c->stage, ['to_contact', 'contacted', 'interview_scheduled', 'interview_done'], true)) {
            self::moveCandidate($c, 'test_task', null, '(test task received)');
        }
        $ids = self::teamIds($iv);
        $mail = \Illuminate\Support\Facades\Cache::add('hiring.testmail.' . $c->id, 1, 600);
        foreach ($mail && $ids ? User::whereIn('id', $ids)->get() : [] as $u) {
            sendNotificationEmail($u, 'Test task received: ' . $c->name, [
                'emoji' => '📎', 'heading' => 'A test task was submitted',
                'intro' => '<strong>' . e($c->name) . '</strong>' . ($c->position ? ' (' . e($c->position) . ')' : '') . ' sent <strong>' . e($fileName) . '</strong>. It is saved on their card, which was moved to "Test task".',
                'cta' => ['text' => 'Open on the hiring board', 'url' => self::boardUrl((int) $c->id)],
            ]);
        }
        self::inApp($ids, null, 'Test task received from ' . $c->name . ': ' . $fileName, (int) $c->id);
    }

    /** Light version for the cards on the board. */
    public static function nextFor(array $candidateIds): array
    {
        if (!$candidateIds || !self::ready()) {
            return [];
        }
        $rows = DB::table('hiring_interviews')->whereIn('candidate_id', $candidateIds)->whereIn('status', ['scheduled', 'live'])
            ->orderBy('starts_at')->get();
        $people = User::whereIn('id', $rows->pluck('interviewer_user_id')->filter()->unique())->pluck('name', 'id');
        $out = [];
        foreach ($rows as $iv) {
            if (isset($out[$iv->candidate_id])) {
                continue;
            }
            $out[$iv->candidate_id] = [
                'id' => (int) $iv->id,
                'starts_at' => Carbon::parse($iv->starts_at, 'UTC')->toIso8601String(),
                'date_text' => self::dateText(Carbon::parse($iv->starts_at, 'UTC'), $iv->tz),
                'time_text' => self::timeText(Carbon::parse($iv->starts_at, 'UTC'), $iv->tz),
                'level' => $iv->level,
                'round_no' => (int) $iv->round_no,
                'status' => $iv->status,
                'interviewer' => $iv->interviewer_user_id ? ($people[$iv->interviewer_user_id] ?? null) : $iv->ext_name,
            ];
        }

        return $out;
    }

    /* ------------------------------------------------------------------ changes */

    /** Another interview of this person (staff interviewer) that overlaps this time. */
    public static function conflictFor(?int $interviewerId, Carbon $startUtc, int $minutes, ?int $ignoreId = null): ?array
    {
        if (!$interviewerId) {
            return null;
        }
        $end = $startUtc->copy()->addMinutes($minutes);
        $rows = DB::table('hiring_interviews')->where('interviewer_user_id', $interviewerId)->whereIn('status', ['scheduled', 'live'])
            // an interview left behind by a deleted candidate does not keep the interviewer busy
            ->whereIn('candidate_id', HiringCandidate::query()->select('id'))
            ->whereBetween('starts_at', [$startUtc->copy()->subDay(), $end->copy()->addDay()])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->get();
        foreach ($rows as $r) {
            $s = Carbon::parse($r->starts_at, 'UTC');
            $e = $s->copy()->addMinutes((int) $r->duration_min);
            if ($s->lt($end) && $e->gt($startUtc)) {
                $cand = HiringCandidate::find($r->candidate_id);

                return ['interview_id' => (int) $r->id, 'candidate' => $cand->name ?? 'another candidate', 'at' => self::timeText($s, $r->tz) . ', ' . self::dateText($s, $r->tz)];
            }
        }

        return null;
    }

    /**
     * Plan an interview. $data: starts (Carbon UTC), tz, duration_min, level, interviewer_user_id | ext_name + ext_email,
     * notify_ids[], note. Returns the new row. Does not email: the controller calls announce() afterwards.
     */
    public static function create(HiringCandidate $c, array $data, ?int $byId): object
    {
        $external = empty($data['interviewer_user_id']);
        $round = (int) (DB::table('hiring_interviews')->where('candidate_id', $c->id)->whereNotIn('status', ['cancelled'])->max('round_no') ?: 0) + 1;

        $id = DB::table('hiring_interviews')->insertGetId([
            'candidate_id' => $c->id,
            'round_no' => min(20, $round),
            'level' => $data['level'] ?? null,
            'starts_at' => $data['starts']->copy()->utc()->format('Y-m-d H:i:s'),
            'tz' => $data['tz'],
            'duration_min' => (int) $data['duration_min'],
            'status' => 'scheduled',
            'interviewer_user_id' => $external ? null : (int) $data['interviewer_user_id'],
            'ext_name' => $external ? $data['ext_name'] : null,
            'ext_email' => $external ? mb_strtolower((string) $data['ext_email']) : null,
            'ext_code' => $external ? Crypt::encryptString(self::newCode()) : null,
            'candidate_token' => self::newToken('candidate_token'),
            'interviewer_token' => self::newToken('interviewer_token'),
            'room_code' => self::newRoomCode(),
            'notify_ids' => json_encode(array_values(array_unique(array_map('intval', $data['notify_ids'] ?? [])))),
            'note' => $data['note'] ?? null,
            'created_by' => $byId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $iv = self::row($id);
        self::log($c->id, $byId, 'interview', 'Interview planned: ' . ($iv->level ?: 'Interview') . ' on ' . self::dateText(Carbon::parse($iv->starts_at, 'UTC'), $iv->tz) . ' at ' . self::timeText(Carbon::parse($iv->starts_at, 'UTC'), $iv->tz) . ' with ' . (self::interviewerName($iv) ?: 'an interviewer'), ['interview_id' => $id]);

        if (!in_array($c->stage, ['offer_sent', 'hired'], true)) {
            self::moveCandidate($c, 'interview_scheduled', $byId, '(interview planned)');
        }

        return $iv;
    }

    /** Change time / person / details. Returns the fresh row and whether the time or person changed (so people are told). */
    public static function update(object $iv, array $data, ?int $byId): array
    {
        $fields = ['updated_at' => now()];
        $moved = false;
        if (isset($data['starts'])) {
            $new = $data['starts']->copy()->utc()->format('Y-m-d H:i:s');
            $moved = $new !== Carbon::parse($iv->starts_at, 'UTC')->format('Y-m-d H:i:s') || ($data['tz'] ?? $iv->tz) !== $iv->tz;
            $fields['starts_at'] = $new;
            $fields['tz'] = $data['tz'] ?? $iv->tz;
        }
        foreach (['duration_min', 'level', 'note'] as $k) {
            if (array_key_exists($k, $data)) {
                $fields[$k] = $data[$k];
            }
        }
        if (array_key_exists('notify_ids', $data)) {
            $fields['notify_ids'] = json_encode(array_values(array_unique(array_map('intval', $data['notify_ids'] ?? []))));
        }
        $personChanged = false;
        if (array_key_exists('interviewer_user_id', $data) || array_key_exists('ext_email', $data)) {
            $external = empty($data['interviewer_user_id']);
            $newIsSame = $external
                ? (!$iv->interviewer_user_id && mb_strtolower((string) ($data['ext_email'] ?? '')) === mb_strtolower((string) $iv->ext_email))
                : ((int) $iv->interviewer_user_id === (int) $data['interviewer_user_id']);
            if (!$newIsSame) {
                $personChanged = true;
                $fields['interviewer_user_id'] = $external ? null : (int) $data['interviewer_user_id'];
                $fields['ext_name'] = $external ? $data['ext_name'] : null;
                $fields['ext_email'] = $external ? mb_strtolower((string) $data['ext_email']) : null;
                $fields['ext_code'] = $external ? Crypt::encryptString(self::newCode()) : null;
                // the old interviewer's link must stop working
                $fields['interviewer_token'] = self::newToken('interviewer_token');
            } elseif ($external && !empty($data['ext_name'])) {
                $fields['ext_name'] = $data['ext_name'];
            }
        }
        if ($moved) {
            $fields['reminded_at'] = null;
        }
        DB::table('hiring_interviews')->where('id', $iv->id)->update($fields);
        $fresh = self::row($iv->id);
        if ($moved || $personChanged) {
            self::log((int) $iv->candidate_id, $byId, 'interview', 'Interview changed: now ' . self::dateText(Carbon::parse($fresh->starts_at, 'UTC'), $fresh->tz) . ' at ' . self::timeText(Carbon::parse($fresh->starts_at, 'UTC'), $fresh->tz) . ' with ' . (self::interviewerName($fresh) ?: 'an interviewer'), ['interview_id' => (int) $iv->id]);
        }

        return [$fresh, $moved, $personChanged];
    }

    /** Where a candidate goes back to when their only open interview is called off. */
    private static function fallbackStage(int $candidateId): string
    {
        return DB::table('hiring_interviews')->where('candidate_id', $candidateId)->where('status', 'done')->exists() ? 'interview_done' : 'contacted';
    }

    private static function stillHasOpen(int $candidateId, int $exceptId): bool
    {
        return DB::table('hiring_interviews')->where('candidate_id', $candidateId)->where('id', '!=', $exceptId)->whereIn('status', ['scheduled', 'live'])->exists();
    }

    public static function cancel(object $iv, ?string $reason, ?int $byId): object
    {
        DB::table('hiring_interviews')->where('id', $iv->id)->update(['status' => 'cancelled', 'cancel_reason' => $reason ? mb_substr($reason, 0, 300) : null, 'updated_at' => now()]);
        self::log((int) $iv->candidate_id, $byId, 'interview', 'Interview cancelled' . ($reason ? ': ' . $reason : ''), ['interview_id' => (int) $iv->id]);
        $c = HiringCandidate::find($iv->candidate_id);
        if ($c && $c->stage === 'interview_scheduled' && !self::stillHasOpen((int) $c->id, (int) $iv->id)) {
            self::moveCandidate($c, self::fallbackStage((int) $c->id), $byId, '(interview cancelled)');
        }

        return self::row($iv->id);
    }

    public static function noShow(object $iv, ?int $byId): object
    {
        DB::table('hiring_interviews')->where('id', $iv->id)->update(['status' => 'no_show', 'updated_at' => now()]);
        self::log((int) $iv->candidate_id, $byId, 'interview', 'Did not show up for the interview', ['interview_id' => (int) $iv->id]);
        $c = HiringCandidate::find($iv->candidate_id);
        if ($c && $c->stage === 'interview_scheduled' && !self::stillHasOpen((int) $c->id, (int) $iv->id)) {
            self::moveCandidate($c, self::fallbackStage((int) $c->id), $byId, '(missed interview)');
        }

        return self::row($iv->id);
    }

    /** Finish: save the result, move the candidate to "Interview done", refresh their average score. */
    public static function complete(object $iv, array $data, ?int $byId): object
    {
        $fields = ['status' => 'done', 'done_at' => $iv->done_at ?: now(), 'updated_at' => now()];
        foreach (['decision', 'summary'] as $k) {
            if (array_key_exists($k, $data)) {
                $fields[$k] = $data[$k] ?: null;
            }
        }
        if (array_key_exists('score', $data)) {
            $fields['score'] = $data['score'];
        }
        DB::table('hiring_interviews')->where('id', $iv->id)->update($fields);
        $fresh = self::row($iv->id);

        $c = HiringCandidate::find($iv->candidate_id);
        if ($c) {
            self::log((int) $c->id, $byId, 'interview', 'Interview finished' . (!empty($fresh->decision) ? ' - recommendation: ' . $fresh->decision : ''), ['interview_id' => (int) $iv->id]);
            if (in_array($c->stage, ['to_contact', 'contacted', 'interview_scheduled'], true) && !self::stillHasOpen((int) $c->id, (int) $iv->id)) {
                self::moveCandidate($c, 'interview_done', $byId, '(interview finished)');
            }
            self::refreshScore($c);
        }

        return $fresh;
    }

    /** The candidate's score is the average of their finished interviews that have a score. */
    public static function refreshScore(HiringCandidate $c): void
    {
        $avg = DB::table('hiring_interviews')->where('candidate_id', $c->id)->where('status', 'done')->whereNotNull('score')->avg('score');
        $c->update(['score' => $avg !== null ? round((float) $avg, 2) : null]);
    }

    /* ------------------------------------------------------------------ emails + in-app */

    private static function inApp(array $userIds, ?int $fromId, string $message, int $candidateId): void
    {
        foreach (array_unique($userIds) as $uid) {
            if ((int) $uid === (int) $fromId || !$uid) {
                continue;
            }
            try {
                insertNotificationWithNature((int) $uid, (int) $fromId, 'hiring_interview', $message, 'info', $candidateId);
            } catch (\Throwable $e) {
                \Log::warning('Hiring in-app notification failed: ' . $e->getMessage());
            }
        }
    }

    private static function details(object $iv, HiringCandidate $c, bool $withCandidate = true, ?string $interviewerName = null): array
    {
        $start = Carbon::parse($iv->starts_at, 'UTC');
        $rows = [];
        if ($withCandidate) {
            $rows[] = ['label' => 'Candidate', 'value' => $c->name];
        }
        if ($c->position) {
            $rows[] = ['label' => 'Role', 'value' => $c->position];
        }
        $rows[] = ['label' => 'Interview', 'value' => ($iv->level ?: 'Interview') . ' (round ' . $iv->round_no . ')'];
        $rows[] = ['label' => 'Date', 'value' => self::dateText($start, $iv->tz)];
        $rows[] = ['label' => 'Time', 'value' => self::timeText($start, $iv->tz)];
        $rows[] = ['label' => 'Length', 'value' => $iv->duration_min . ' minutes'];
        if ($interviewerName) {
            $rows[] = ['label' => 'Interviewer', 'value' => $interviewerName];
        }

        return $rows;
    }

    private static function icsFor(object $iv, HiringCandidate $c, string $method, string $url, ?string $interviewer = null): string
    {
        $title = 'Interview: ' . $c->name . ($c->position ? ' (' . $c->position . ')' : '');
        $desc = 'Archilance ' . ($iv->level ?: 'interview') . ' - round ' . $iv->round_no . ($interviewer ? "\nInterviewer: " . $interviewer : '') . "\nJoin: " . $url;

        return HiringIcs::make((int) $iv->id, Carbon::parse($iv->starts_at, 'UTC'), (int) $iv->duration_min, $title, $desc, $url, $method, (int) Carbon::parse($iv->updated_at ?: $iv->created_at)->timestamp % 100000, 'info@archilance.net');
    }

    /**
     * Tell everybody about a new or changed interview.
     * $kind = new | changed | person (the interviewer was replaced; the new one gets a "new" mail, the old one a cancel).
     * Returns warnings for the screen (e.g. the candidate has no email).
     */
    public static function announce(object $iv, string $kind, ?int $byId, ?object $previous = null): array
    {
        $c = HiringCandidate::find($iv->candidate_id);
        if (!$c) {
            return [];
        }
        $warnings = [];
        $changed = $kind !== 'new';
        $start = Carbon::parse($iv->starts_at, 'UTC');
        $when = self::dateText($start, $iv->tz) . ' at ' . self::timeText($start, $iv->tz);
        $interviewer = self::interviewerName($iv);
        $first = explode(' ', trim($c->name))[0];

        // 1) the candidate
        $candUrl = self::joinUrl($iv->candidate_token);
        if ($c->email) {
            $ok = HiringMail::send($c->email, $c->name,
                ($changed ? 'Interview time updated' : 'Your interview with Archilance') . ' - ' . self::dateText($start, $iv->tz),
                [
                    'emoji' => '🗓️',
                    'heading' => $changed ? 'Your interview has been rescheduled' : 'You are invited to an interview',
                    'intro' => 'Thank you for your interest in working with Archilance. ' . ($changed ? 'Your interview is now planned for' : 'We would like to meet you on') . ' <strong>' . e($when) . '</strong>. It is an online video meeting, so you can join from your laptop or phone.',
                    'details' => self::details($iv, $c, false, $interviewer),
                    'cta' => ['text' => 'Join the interview', 'url' => $candUrl],
                    'signoff' => 'Please open the link a few minutes early and check that your camera and microphone work. If you cannot make this time, just reply to this email and we will find another one. The calendar file attached adds the interview to your calendar.',
                ],
                self::icsFor($iv, $c, 'REQUEST', $candUrl, $interviewer));
            if (!$ok) {
                $warnings[] = 'The invitation email to ' . $c->name . ' (' . $c->email . ') could not be sent' . (HiringMail::$lastError ? ': ' . HiringMail::$lastError : '') . '. Copy the invitation message and send it on WhatsApp.';
            }
        } else {
            $warnings[] = $c->name . ' has no email address, so no invitation was emailed. Copy the invitation message and send it on WhatsApp.';
        }

        // 2) the interviewer
        $url = self::joinUrl($iv->interviewer_token);
        // a person who has just been put on an existing interview hears it as a new one
        $newForThem = !$changed || $previous !== null;
        $interviewerData = [
            'emoji' => '🎙️',
            'heading' => $newForThem ? 'You will take an interview' : 'An interview you take has changed',
            'intro' => ($newForThem ? 'You have been chosen to interview ' : 'The interview with ') . '<strong>' . e($c->name) . '</strong>' . ($c->position ? ' for <strong>' . e($c->position) . '</strong>' : '') . ' on <strong>' . e($when) . '</strong>.' . ($iv->note ? '<br><br>Note from HR: ' . e($iv->note) : ''),
            'details' => self::details($iv, $c, true),
            'cta' => ['text' => 'Open the interview room', 'url' => $url],
            'signoff' => 'In the room you will see interview questions for this job, with a guide to good answers, and a quick grading panel to mark as you go.',
        ];
        if ($iv->interviewer_user_id) {
            $u = User::find($iv->interviewer_user_id);
            if ($u) {
                // one email: the details and the room button, with the calendar file attached
                // (sent again without the file if the mail server refuses it)
                $interviewerData['signoff'] .= ' The attached calendar file adds the interview to your calendar.';
                HiringMail::send($u->email, $u->name, ($newForThem ? 'You will interview' : 'Interview updated') . ': ' . $c->name . ' - ' . self::dateText($start, $iv->tz), $interviewerData, self::icsFor($iv, $c, 'REQUEST', $url, $interviewer));
                self::inApp([(int) $u->id], $byId, ($newForThem ? 'You will interview ' : 'Interview changed: ') . $c->name . ' on ' . $when, (int) $c->id);
            }
        } elseif ($iv->ext_email) {
            $code = self::extCode($iv);
            $data = $interviewerData;
            $data['details'][] = ['label' => 'Your access code', 'value' => $code ?: '-'];
            $data['intro'] .= '<br><br>You do not need an Archilance account. Open the link, choose <strong>"I am the interviewer"</strong> and enter this email address with your access code <strong>' . e((string) $code) . '</strong>.';
            if (!HiringMail::send($iv->ext_email, $iv->ext_name, ($newForThem ? 'You will interview' : 'Interview updated') . ': ' . $c->name . ' - ' . self::dateText($start, $iv->tz), $data, self::icsFor($iv, $c, 'REQUEST', $url, $interviewer))) {
                $warnings[] = 'The email to ' . $iv->ext_name . ' could not be sent. Their link and access code are shown on the interview.';
            }
        }
        if ($previous && $previous->interviewer_user_id && (int) $previous->interviewer_user_id !== (int) $iv->interviewer_user_id) {
            self::tellInterviewerCancelled($previous, $c, 'You are no longer taking this interview.');
        } elseif ($previous && !$previous->interviewer_user_id && $previous->ext_email && $previous->ext_email !== $iv->ext_email) {
            self::tellInterviewerCancelled($previous, $c, 'You are no longer taking this interview.');
        }

        // 3) HR + everyone who asked to be told
        $ids = self::teamIds($iv);
        $people = $ids ? User::whereIn('id', $ids)->get() : collect();
        foreach ($people as $u) {
            sendNotificationEmail($u, ($changed ? 'Interview rescheduled' : 'Interview scheduled') . ': ' . $c->name . ' - ' . self::dateText($start, $iv->tz), [
                'emoji' => '🗓️',
                'heading' => $changed ? 'Interview rescheduled' : 'New interview scheduled',
                'intro' => '<strong>' . e($c->name) . '</strong>' . ($c->position ? ' (' . e($c->position) . ')' : '') . ' will be interviewed by <strong>' . e((string) ($interviewer ?: 'an outside interviewer')) . '</strong> on <strong>' . e($when) . '</strong>.',
                'details' => self::details($iv, $c, true, $interviewer),
                'cta' => ['text' => 'Open on the hiring board', 'url' => self::boardUrl((int) $c->id)],
            ]);
        }
        self::inApp($ids, $byId, ($changed ? 'Interview rescheduled: ' : 'Interview scheduled: ') . $c->name . ' on ' . $when . ($interviewer ? ' with ' . $interviewer : ''), (int) $c->id);

        return $warnings;
    }

    private static function tellInterviewerCancelled(object $iv, HiringCandidate $c, string $line): void
    {
        $start = Carbon::parse($iv->starts_at, 'UTC');
        $data = [
            'emoji' => '❌', 'heading' => 'Interview cancelled for you',
            'intro' => e($line) . ' The interview with <strong>' . e($c->name) . '</strong> on ' . e(self::dateText($start, $iv->tz) . ' at ' . self::timeText($start, $iv->tz)) . ' is not yours any more.',
        ];
        $ics = self::icsFor($iv, $c, 'CANCEL', self::joinUrl($iv->interviewer_token));
        if ($iv->interviewer_user_id) {
            $u = User::find($iv->interviewer_user_id);
            if ($u) {
                // one email, with the calendar cancellation attached so the event leaves their calendar
                HiringMail::send($u->email, $u->name, 'Interview cancelled: ' . $c->name, $data, $ics, 'CANCEL');
            }
        } elseif ($iv->ext_email) {
            HiringMail::send($iv->ext_email, $iv->ext_name, 'Interview cancelled: ' . $c->name, $data, $ics, 'CANCEL');
        }
    }

    /** Called after cancel(): candidate, interviewer and the team are told. */
    public static function announceCancelled(object $iv, ?int $byId): void
    {
        $c = HiringCandidate::find($iv->candidate_id);
        if (!$c) {
            return;
        }
        $start = Carbon::parse($iv->starts_at, 'UTC');
        $when = self::dateText($start, $iv->tz) . ' at ' . self::timeText($start, $iv->tz);
        $data = fn ($intro) => ['emoji' => '❌', 'heading' => 'Interview cancelled', 'intro' => $intro, 'details' => self::details($iv, $c, true, self::interviewerName($iv))];

        if ($c->email) {
            HiringMail::send($c->email, $c->name, 'Interview cancelled - ' . self::dateText($start, $iv->tz), [
                'emoji' => '🗓️', 'heading' => 'Your interview has been cancelled',
                'intro' => 'We are sorry, but your interview planned for <strong>' . e($when) . '</strong> has been cancelled.' . ($iv->cancel_reason ? ' ' . e($iv->cancel_reason) : '') . ' We will contact you soon with a new time.',
                'details' => self::details($iv, $c, false),
            ], self::icsFor($iv, $c, 'CANCEL', self::joinUrl($iv->candidate_token)), 'CANCEL');
        }
        self::tellInterviewerCancelled($iv, $c, 'This interview was cancelled.' . ($iv->cancel_reason ? ' Reason: ' . $iv->cancel_reason . '.' : ''));
        $ids = self::teamIds($iv);
        foreach ($ids ? User::whereIn('id', $ids)->get() : [] as $u) {
            sendNotificationEmail($u, 'Interview cancelled: ' . $c->name, $data('The interview with <strong>' . e($c->name) . '</strong> on ' . e($when) . ' was cancelled.' . ($iv->cancel_reason ? ' Reason: ' . e($iv->cancel_reason) : '')) + ['cta' => ['text' => 'Open on the hiring board', 'url' => self::boardUrl((int) $c->id)]]);
        }
        self::inApp(array_merge($ids, $iv->interviewer_user_id ? [(int) $iv->interviewer_user_id] : []), $byId, 'Interview cancelled: ' . $c->name . ' (' . $when . ')', (int) $c->id);
    }

    /** The report after an interview: to the team (settings + this interview's extras), not the candidate, not the interviewer. */
    public static function announceDone(object $iv, ?int $byId): void
    {
        $c = HiringCandidate::find($iv->candidate_id);
        if (!$c) {
            return;
        }
        $grades = DB::table('hiring_interview_grades')->where('interview_id', $iv->id)->get();
        $crit = $grades->isEmpty() ? collect() : DB::table('hiring_criteria')->whereIn('id', $grades->pluck('criterion_id'))->pluck('name', 'id');
        $items = [];
        foreach ($grades->groupBy('criterion_id') as $cid => $list) {
            $items[] = ['title' => $crit[$cid] ?? 'Mark', 'meta' => 'Average of ' . $list->count() . ' mark' . ($list->count() === 1 ? '' : 's'), 'badge' => ['text' => number_format((float) $list->avg('score'), 1) . ' / 5', 'kind' => 'status']];
        }
        $decisionText = ['pass' => 'Recommends moving forward', 'hold' => 'Keep for later', 'reject' => 'Does not recommend'][$iv->decision] ?? null;
        $details = self::details($iv, $c, true, self::interviewerName($iv));
        if ($iv->score !== null) {
            $details[] = ['label' => 'Overall score', 'value' => number_format((float) $iv->score, 1) . ' / 5'];
        }
        if ($decisionText) {
            $details[] = ['label' => 'Interviewer says', 'value' => $decisionText];
        }
        $call = self::callOf($iv);
        $hasRecording = $call && $call->recording_state !== 'none';
        $data = [
            'emoji' => '📝', 'heading' => 'Interview finished: ' . $c->name,
            'intro' => 'The ' . e($iv->level ?: 'interview') . ' with <strong>' . e($c->name) . '</strong>' . ($c->position ? ' (' . e($c->position) . ')' : '') . ' is finished. Here is the summary.',
            'details' => $details,
            'cta' => ['text' => 'Review and decide on the board', 'url' => self::boardUrl((int) $c->id)],
            'signoff' => $hasRecording ? 'The meeting was recorded. The recording appears on the candidate card on the hiring board a few minutes after the meeting ends.' : null,
        ];
        if ($iv->summary) {
            $data['quote'] = $iv->summary;
            $data['quoteAuthor'] = 'Interviewer notes';
        }
        if ($items) {
            $data['items'] = $items;
        }
        $ids = self::teamIds($iv);
        foreach ($ids ? User::whereIn('id', $ids)->get() : [] as $u) {
            sendNotificationEmail($u, 'Interview report: ' . $c->name . ($iv->score !== null ? ' (' . number_format((float) $iv->score, 1) . '/5)' : ''), $data);
        }
        self::inApp($ids, $byId, 'Interview finished: ' . $c->name . ($iv->score !== null ? ' - ' . number_format((float) $iv->score, 1) . '/5' : ''), (int) $c->id);
    }

    /** "No show" report for the team. */
    public static function announceNoShow(object $iv, ?int $byId): void
    {
        $c = HiringCandidate::find($iv->candidate_id);
        if (!$c) {
            return;
        }
        $ids = self::teamIds($iv);
        foreach ($ids ? User::whereIn('id', $ids)->get() : [] as $u) {
            sendNotificationEmail($u, 'Candidate did not join: ' . $c->name, [
                'emoji' => '⚠️', 'heading' => 'The candidate did not show up',
                'intro' => '<strong>' . e($c->name) . '</strong> did not join the interview planned for ' . e(self::dateText(Carbon::parse($iv->starts_at, 'UTC'), $iv->tz) . ' at ' . self::timeText(Carbon::parse($iv->starts_at, 'UTC'), $iv->tz)) . '. You can plan a new time from the board.',
                'cta' => ['text' => 'Open on the hiring board', 'url' => self::boardUrl((int) $c->id)],
            ]);
        }
        self::inApp($ids, $byId, 'Did not show up: ' . $c->name, (int) $c->id);
    }

    /** Reminders for interviews starting within the reminder window. Safe to call often. Returns how many were sent. */
    public static function remindDue(): int
    {
        if (!self::ready()) {
            return 0;
        }
        $minutes = HiringSetup::reminderMinutes();
        $now = Carbon::now('UTC');
        $rows = DB::table('hiring_interviews')->where('status', 'scheduled')->whereNull('reminded_at')
            ->where('starts_at', '>', $now->format('Y-m-d H:i:s'))
            ->where('starts_at', '<=', $now->copy()->addMinutes($minutes)->format('Y-m-d H:i:s'))->get();
        $sent = 0;
        foreach ($rows as $iv) {
            // claim it first, so two overlapping runs never send twice
            $claimed = DB::table('hiring_interviews')->where('id', $iv->id)->whereNull('reminded_at')->update(['reminded_at' => now()]);
            if (!$claimed) {
                continue;
            }
            // planned so close to the start that the invitation itself was the reminder
            if (Carbon::parse($iv->created_at, 'UTC')->gte(Carbon::parse($iv->starts_at, 'UTC')->subMinutes($minutes))) {
                continue;
            }
            self::sendReminder($iv, $minutes);
            $sent++;
        }

        return $sent;
    }

    private static function sendReminder(object $iv, int $minutes): void
    {
        $c = HiringCandidate::find($iv->candidate_id);
        if (!$c) {
            return;
        }
        $start = Carbon::parse($iv->starts_at, 'UTC');
        $time = self::timeText($start, $iv->tz);
        $interviewer = self::interviewerName($iv);
        $subject = 'Starting soon: interview with ' . $c->name . ' at ' . $time;
        $base = fn ($url, $cta, $intro) => [
            'emoji' => '⏰', 'heading' => 'Interview starts in about ' . $minutes . ' minutes',
            'intro' => $intro, 'details' => self::details($iv, $c, true, $interviewer), 'cta' => ['text' => $cta, 'url' => $url],
        ];

        if ($c->email) {
            HiringMail::send($c->email, $c->name, 'Your interview starts soon - ' . $time, [
                'emoji' => '⏰', 'heading' => 'Your interview starts soon',
                'intro' => 'A friendly reminder: your interview with Archilance starts at <strong>' . e($time) . '</strong> (in about ' . $minutes . ' minutes). Please join a minute or two early.',
                'details' => self::details($iv, $c, false, $interviewer),
                'cta' => ['text' => 'Join the interview', 'url' => self::joinUrl($iv->candidate_token)],
            ]);
        }
        $ivUrl = self::joinUrl($iv->interviewer_token);
        if ($iv->interviewer_user_id) {
            $u = User::find($iv->interviewer_user_id);
            if ($u) {
                sendNotificationEmail($u, $subject, $base($ivUrl, 'Open the interview room', 'You will interview <strong>' . e($c->name) . '</strong> at <strong>' . e($time) . '</strong>.'));
                self::inApp([(int) $u->id], null, 'Interview with ' . $c->name . ' starts at ' . $time, (int) $c->id);
            }
        } elseif ($iv->ext_email) {
            $d = $base($ivUrl, 'Open the interview room', 'You will interview <strong>' . e($c->name) . '</strong> at <strong>' . e($time) . '</strong>. Use your access code <strong>' . e((string) self::extCode($iv)) . '</strong> with the email address this message came to.');
            HiringMail::send($iv->ext_email, $iv->ext_name, $subject, $d);
        }
        $ids = self::teamIds($iv);
        foreach ($ids ? User::whereIn('id', $ids)->get() : [] as $u) {
            sendNotificationEmail($u, $subject, $base(self::boardUrl((int) $c->id), 'Open on the hiring board', '<strong>' . e($c->name) . '</strong> will be interviewed by <strong>' . e((string) $interviewer) . '</strong> at <strong>' . e($time) . '</strong>.'));
        }
        self::inApp($ids, null, 'Starting soon: ' . $c->name . ' at ' . $time, (int) $c->id);
    }

    /** A ready-to-paste WhatsApp / SMS invitation for the candidate. */
    public static function inviteText(object $iv, HiringCandidate $c): string
    {
        return self::inviteFor($iv, (string) $c->name);
    }

    public static function inviteFor(object $iv, string $name): string
    {
        $start = Carbon::parse($iv->starts_at, 'UTC');
        $first = explode(' ', trim($name))[0];

        return "Hi {$first}, your interview with Archilance is planned for " . self::dateText($start, $iv->tz) . ' at ' . self::timeText($start, $iv->tz)
            . " ({$iv->duration_min} minutes). It is a video meeting. Join here: " . self::joinUrl($iv->candidate_token)
            . "\nPlease open the link a few minutes early and check your camera and microphone. Reply here if you need a different time.";
    }
}
