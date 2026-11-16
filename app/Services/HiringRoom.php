<?php

namespace App\Services;

use App\Models\Call;
use App\Models\HiringCandidate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The live interview room: who may enter and when, the video call behind it (it reuses the portal's call system, so
 * recording and storage work as for any call), the signed pass that lets an interviewer without a login grade during
 * the meeting, and the marks. The candidate never sees anything from the interviewer's side.
 */
class HiringRoom
{
    public const OPEN_BEFORE_MIN = 15;
    public const CLOSE_AFTER_MIN = 120;
    public const UPLOAD_DAYS = 14;
    /** Practically no limit for test tasks (the owner asked for none); this only stops absurd values. */
    public const MAX_UPLOAD_BYTES = 50 * 1024 * 1024 * 1024;

    public static function ready(): bool
    {
        try {
            return HiringInterviews::ready() && config('calls.enabled') && LiveKit::configured() && Schema::hasTable('calls');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /* ------------------------------------------------------------------ passes */

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'));
    }

    /** A signed pass for the room: tells later requests who this is, without a login. */
    public static function issue(int $interviewId, string $role, string $identity, string $name, ?int $userId, int $ttl = 8 * 3600): string
    {
        $payload = self::b64(json_encode(['iv' => $interviewId, 'role' => $role, 'sub' => $identity, 'name' => $name, 'uid' => $userId, 'exp' => time() + $ttl]));

        return $payload . '.' . hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    /** @return array{iv:int,role:string,sub:string,name:string,uid:?int,exp:int}|null */
    public static function verify(?string $pass): ?array
    {
        if (!$pass || substr_count($pass, '.') !== 1) {
            return null;
        }
        [$payload, $sig] = explode('.', $pass);
        if (!hash_equals(hash_hmac('sha256', $payload, (string) config('app.key')), $sig)) {
            return null;
        }
        $d = json_decode(self::unb64($payload), true);
        if (!is_array($d) || ($d['exp'] ?? 0) < time() || !isset($d['iv'], $d['role'], $d['sub'])) {
            return null;
        }

        return $d;
    }

    /** @return array{0: object, 1: string}|null the interview and the role the link gives (candidate | interviewer) */
    public static function byToken(string $token): ?array
    {
        if (!HiringInterviews::ready() || !preg_match('/^[A-Za-z0-9]{20,48}$/', $token)) {
            return null;
        }
        $iv = DB::table('hiring_interviews')->where('candidate_token', $token)->first();
        if ($iv) {
            return [$iv, 'candidate'];
        }
        $iv = DB::table('hiring_interviews')->where('interviewer_token', $token)->first();

        return $iv ? [$iv, 'interviewer'] : null;
    }

    /* ------------------------------------------------------------------ when */

    /**
     * Where this interview stands for someone holding a link.
     * @return array{state:string, opens_in:int, can_join:bool, can_upload:bool}
     */
    public static function state(object $iv, string $role): array
    {
        $now = Carbon::now('UTC');
        $start = Carbon::parse($iv->starts_at, 'UTC');
        $end = $start->copy()->addMinutes((int) $iv->duration_min);
        $opens = $start->copy()->subMinutes(self::OPEN_BEFORE_MIN);
        $closes = $end->copy()->addMinutes(self::CLOSE_AFTER_MIN);
        $doneRecently = $iv->done_at && Carbon::parse($iv->done_at, 'UTC')->gt($now->copy()->subDays(self::UPLOAD_DAYS));

        if ($iv->status === 'cancelled') {
            return ['state' => 'cancelled', 'opens_in' => 0, 'can_join' => false, 'can_upload' => false];
        }
        if ($iv->status === 'no_show') {
            return ['state' => 'missed', 'opens_in' => 0, 'can_join' => false, 'can_upload' => false];
        }
        if ($iv->status === 'done') {
            return ['state' => 'finished', 'opens_in' => 0, 'can_join' => false, 'can_upload' => $role === 'candidate' && $doneRecently];
        }
        if ($now->lt($opens)) {
            return ['state' => 'waiting', 'opens_in' => (int) $now->diffInSeconds($opens), 'can_join' => false, 'can_upload' => false];
        }
        if ($now->gt($closes)) {
            return ['state' => 'expired', 'opens_in' => 0, 'can_join' => false, 'can_upload' => false];
        }

        return ['state' => 'open', 'opens_in' => 0, 'can_join' => true, 'can_upload' => $role === 'candidate'];
    }

    /* ------------------------------------------------------------------ the call behind the room */

    public static function ensureCall(object $iv): Call
    {
        if ($iv->call_id && ($call = Call::find($iv->call_id))) {
            return $call;
        }
        $cand = HiringCandidate::withTrashed()->find($iv->candidate_id);
        $host = $iv->interviewer_user_id ?: $iv->created_by ?: User::whereIn('user_role', [1, 2])->value('id');
        $call = Call::create([
            'code' => $iv->room_code,
            'kind' => 'interview',
            'title' => 'Interview: ' . ($cand->name ?? 'candidate') . ($iv->level ? ' (' . $iv->level . ')' : ''),
            'host_id' => (int) $host,
            'status' => 'ringing',
            'record' => (bool) config('calls.record', true),
            'recording_state' => 'none',
        ]);
        DB::table('hiring_interviews')->where('id', $iv->id)->update(['call_id' => $call->id]);
        try {
            LiveKit::createRoom($call->roomName(), 8);
        } catch (\Throwable $e) {
            \Log::info('Interview room create: ' . $e->getMessage());
        }

        return $call;
    }

    /** Remember who arrived; the meeting is "live" once the interviewer is in, and recorded once both sides are. */
    public static function markJoined(object $iv, Call $call, string $party): Call
    {
        $col = $party === 'candidate' ? 'candidate_joined_at' : ($party === 'interviewer' ? 'interviewer_joined_at' : null);
        $fields = ['updated_at' => now()];
        if ($col && !$iv->{$col}) {
            $fields[$col] = now();
        }
        if ($party === 'interviewer' && $iv->status === 'scheduled') {
            $fields['status'] = 'live';
        }
        DB::table('hiring_interviews')->where('id', $iv->id)->update($fields);
        $fresh = HiringInterviews::row((int) $iv->id);

        $updates = [];
        if ($call->status !== 'live') {
            $updates = ['status' => 'live', 'started_at' => $call->started_at ?: now()];
        }
        if ($call->record && $call->recording_state === 'none' && $fresh->candidate_joined_at && $fresh->interviewer_joined_at) {
            $updates['recording_state'] = 'recording';
        }
        if ($updates) {
            $call->update($updates);
        }
        if ($party === 'candidate' && empty($iv->candidate_joined_at)) {
            DB::table('hiring_activity')->insert(['candidate_id' => $iv->candidate_id, 'user_id' => null, 'type' => 'interview', 'message' => 'Joined the interview room', 'meta' => json_encode(['interview_id' => (int) $iv->id]), 'created_at' => now()]);
        }

        return $call->fresh();
    }

    /** Close the room and hand a running recording over to the recorder. */
    public static function end(object $iv): void
    {
        if (!$iv->call_id || !($call = Call::find($iv->call_id)) || $call->isEnded()) {
            return;
        }
        $updates = ['status' => 'ended', 'ended_at' => now()];
        if ($call->recording_state === 'recording') {
            $updates['recording_state'] = 'processing';
        }
        $call->update($updates);
        try {
            LiveKit::deleteRoom($call->roomName());
        } catch (\Throwable $e) {
            \Log::info('Interview room close: ' . $e->getMessage());
        }
    }

    public static function callPresent(Call $call): array
    {
        return [
            'code' => $call->code, 'kind' => $call->kind, 'title' => $call->title, 'status' => $call->status, 'host_id' => (int) $call->host_id,
            'record' => (bool) $call->record, 'recording_state' => $call->recording_state, 'participants' => [],
            'max_participants' => 8,
        ];
    }

    /* ------------------------------------------------------------------ marks */

    /** Criteria that apply to this candidate's job (everyone's + their category's). */
    public static function criteriaFor(?HiringCandidate $c)
    {
        $cat = $c->category_id ?? null;

        return DB::table('hiring_criteria')->where('active', 1)->where(fn ($w) => $w->whereNull('category_id')->when($cat, fn ($q) => $q->orWhere('category_id', $cat)))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    public static function questionsFor(?HiringCandidate $c)
    {
        $cat = $c->category_id ?? null;

        return DB::table('hiring_questions')->where('active', 1)->where(fn ($w) => $w->whereNull('category_id')->when($cat, fn ($q) => $q->orWhere('category_id', $cat)))
            ->orderByRaw('category_id is null')->orderBy('sort_order')->orderBy('id')->get();
    }

    /** Weighted 0-5 average over the criteria that were graded (each criterion = average of everyone's marks). */
    public static function gradeScore(int $interviewId): ?float
    {
        $rows = DB::table('hiring_interview_grades as g')->join('hiring_criteria as c', 'c.id', '=', 'g.criterion_id')
            ->where('g.interview_id', $interviewId)->get(['g.criterion_id', 'g.score', 'c.weight']);
        if ($rows->isEmpty()) {
            return null;
        }
        $num = 0;
        $den = 0;
        foreach ($rows->groupBy('criterion_id') as $list) {
            $w = max(1, (int) $list->first()->weight);
            $num += $list->avg('score') * $w;
            $den += $w;
        }

        return $den ? round($num / $den, 2) : null;
    }

    /** Everything the interviewer's side panel shows. */
    public static function panel(object $iv, string $gradedKey): array
    {
        $c = HiringCandidate::withTrashed()->find($iv->candidate_id);
        $crit = self::criteriaFor($c);
        $mine = DB::table('hiring_interview_grades')->where('interview_id', $iv->id)->get()->filter(fn ($g) => self::graderKey($g) === $gradedKey)->keyBy('criterion_id');
        $marks = DB::table('hiring_interview_questions')->where('interview_id', $iv->id)->get()->keyBy('question_id');
        $notes = DB::table('hiring_candidate_notes')->where('candidate_id', $iv->candidate_id)->orderByDesc('id')->limit(5)->get(['body', 'created_at']);

        return [
            'candidate' => $c ? [
                'name' => $c->name, 'position' => $c->position, 'city' => $c->city, 'experience_years' => $c->experience_years,
                'current_salary' => $c->current_salary, 'expected_salary' => $c->expected_salary, 'notice_period' => $c->notice_period,
                'summary' => $c->summary, 'linkedin_url' => $c->linkedin_url, 'portfolio_url' => $c->portfolio_url,
                'category_id' => $c->category_id ? (int) $c->category_id : null,
            ] : null,
            'hr_notes' => $notes,
            'note_for_you' => $iv->note,
            'criteria' => $crit->map(fn ($x) => ['id' => (int) $x->id, 'name' => $x->name, 'hint' => $x->hint, 'weight' => (int) $x->weight, 'score' => isset($mine[$x->id]) ? (int) $mine[$x->id]->score : null, 'comment' => $mine[$x->id]->comment ?? null])->values(),
            'questions' => self::questionsFor($c)->map(fn ($q) => ['id' => (int) $q->id, 'topic' => $q->topic, 'question' => $q->question, 'answer' => $q->answer, 'level' => $q->level, 'general' => $q->category_id === null, 'rating' => $marks[$q->id]->rating ?? null, 'note' => $marks[$q->id]->note ?? null])->values(),
            'summary' => $iv->summary,
            'decision' => $iv->decision,
            'starts_at' => Carbon::parse($iv->starts_at, 'UTC')->toIso8601String(),
            'duration_min' => (int) $iv->duration_min,
            'status' => $iv->status,
        ];
    }

    /** Who gave a mark: a team member by id, an outside interviewer as "ext". */
    public static function graderKey(object $g): string
    {
        return ((int) $g->graded_by) > 0 ? 'u' . $g->graded_by : 'ext';
    }
}
