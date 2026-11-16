<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\HiringCandidate;
use App\Models\User;
use App\Services\HiringInterviews as Iv;
use App\Services\HiringRoom;
use App\Services\LiveKit;
use App\Services\OneDriveService;
use App\Support\HiringAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The interview room, from the outside: the private links (no portal account needed), joining, the interviewer's
 * marking panel, finishing the meeting and the test-task upload. Candidate and interviewer links are separate secrets;
 * the candidate never gets anything that belongs to the interviewer's side.
 */
class HiringRoomController extends Controller
{
    private const CHUNK = 3276800; // 10 x 320 KiB: the size OneDrive wants for every part but the last

    private function unavailable()
    {
        if (!HiringRoom::ready()) {
            return response()->json(['message' => 'Video interviews are not available yet. Please contact the HR team.', 'ready' => false], 503);
        }

        return null;
    }

    private function notFound()
    {
        // one answer for a wrong, old or made-up link: nothing to learn from it
        return response()->json(['message' => 'This interview link is not valid.', 'state' => 'invalid'], 404);
    }

    private function candidate(object $iv): ?HiringCandidate
    {
        return HiringCandidate::withTrashed()->find($iv->candidate_id);
    }

    private function when(object $iv): array
    {
        $start = Carbon::parse($iv->starts_at, 'UTC');

        return [
            'date_text' => Iv::dateText($start, $iv->tz), 'time_text' => Iv::timeText($start, $iv->tz),
            'tz_label' => Iv::TIMEZONES[$iv->tz] ?? $iv->tz, 'duration_min' => (int) $iv->duration_min,
            'starts_at' => $start->toIso8601String(), 'ends_at' => $start->copy()->addMinutes((int) $iv->duration_min)->toIso8601String(),
        ];
    }

    private function interviewerName(object $iv): ?string
    {
        return $iv->interviewer_user_id ? User::find($iv->interviewer_user_id)?->name : $iv->ext_name;
    }

    /* ------------------------------------------------------------------ the link page */

    /** GET /api/hiring/join/{token} - what the join page needs to say. No login. */
    public function info($token)
    {
        if ($r = $this->unavailable()) {
            return $r;
        }
        $hit = HiringRoom::byToken((string) $token);
        if (!$hit) {
            return $this->notFound();
        }
        [$iv, $role] = $hit;
        $st = HiringRoom::state($iv, $role);
        $c = $this->candidate($iv);

        return response()->json([
            'role' => $role,
            'company' => 'Archilance',
            'level' => $iv->level,
            'state' => $st['state'], 'opens_in' => $st['opens_in'], 'can_join' => $st['can_join'], 'can_upload' => $st['can_upload'],
            'interviewer_kind' => $role === 'interviewer' ? ($iv->interviewer_user_id ? 'staff' : 'external') : null,
            'candidate_name' => $c->name ?? null, // the candidate's own name (prefill) / who the interviewer will meet
            'interviewer_name' => $role === 'candidate' ? $this->interviewerName($iv) : null,
            'position' => $c->position ?? null,
            'recording' => (bool) config('calls.record', true),
            'opens_before_min' => HiringRoom::OPEN_BEFORE_MIN,
        ] + $this->when($iv));
    }

    /** POST /api/hiring/join/{token}  { name?, email?, code? } (+ the portal login for a team member). */
    public function join(Request $request, $token)
    {
        if ($r = $this->unavailable()) {
            return $r;
        }
        $hit = HiringRoom::byToken((string) $token);
        if (!$hit) {
            return $this->notFound();
        }
        [$iv, $role] = $hit;
        $st = HiringRoom::state($iv, $role);
        $c = $this->candidate($iv);
        $user = $request->user('sanctum');

        if ($role === 'candidate') {
            $data = $request->validate(['name' => 'required|string|min:2|max:100', 'email' => 'required|email|max:190']);
            if (!$st['can_join']) {
                return $this->closed($st);
            }
            // A team member who opens a candidate's link while signed in is a watcher, not the candidate.
            $party = 'candidate';
            $identity = 'cand-' . $iv->id;
            $name = trim($data['name']);
            $lkRole = 'member';
            $moderator = false;
            $uid = null;
            $pass = 'candidate';
        } elseif ($iv->interviewer_user_id) {
            // the interviewer is a team member: they must be signed in as themselves (or be HR / an admin)
            if (!$user) {
                return response()->json(['message' => 'Please sign in to join as the interviewer.', 'needs_login' => true], 401);
            }
            $isInterviewer = (int) $user->id === (int) $iv->interviewer_user_id;
            if (!$isInterviewer && !HiringAccess::canManage($user)) {
                return response()->json(['message' => 'This link is for another team member.'], 403);
            }
            $lead = HiringAccess::isLead($user);
            if (!$st['can_join'] && !$lead) {
                return $this->closed($st);
            }
            [$party, $pass] = $isInterviewer ? ['interviewer', 'interviewer'] : ['observer', 'observer'];
            $identity = (string) $user->id;
            $name = $user->name;
            $lkRole = 'host';
            $moderator = true;
            $uid = (int) $user->id;
        } else {
            // an interviewer from outside: their email and the access code from the invitation
            $data = $request->validate(['email' => 'required|email|max:190', 'code' => 'required|string|max:20']);
            if (!$st['can_join']) {
                return $this->closed($st);
            }
            $key = 'hiring-join:' . sha1($token) . '|' . $request->ip();
            if (RateLimiter::tooManyAttempts($key, 8)) {
                return response()->json(['message' => 'Too many tries. Please wait a few minutes and try again.'], 429);
            }
            $code = Iv::extCode($iv);
            $ok = $code && hash_equals(mb_strtolower((string) $iv->ext_email), mb_strtolower(trim($data['email']))) && hash_equals(strtoupper($code), strtoupper(trim($data['code'])));
            if (!$ok) {
                RateLimiter::hit($key, 600);

                return response()->json(['message' => 'That email or access code is not right. Check the email we sent you.'], 403);
            }
            RateLimiter::clear($key);
            $party = 'interviewer';
            $identity = 'ext-' . $iv->id;
            $name = $iv->ext_name ?: 'Interviewer';
            $lkRole = 'host';
            $moderator = true;
            $uid = null;
            $pass = 'interviewer';
        }

        return $this->enter($iv, $c, $party, $pass, $identity, $name, $lkRole, $moderator, $uid, $user);
    }

    private function closed(array $st)
    {
        $msg = [
            'waiting' => 'The interview room opens ' . HiringRoom::OPEN_BEFORE_MIN . ' minutes before the start. Please come back then.',
            'finished' => 'This interview has finished. Thank you!',
            'cancelled' => 'This interview was cancelled.',
            'missed' => 'This interview is marked as missed. Please contact the HR team for a new time.',
            'expired' => 'This interview time has passed. Please contact the HR team for a new time.',
        ][$st['state']] ?? 'This interview cannot be joined right now.';

        return response()->json(['message' => $msg, 'state' => $st['state'], 'opens_in' => $st['opens_in']], 409);
    }

    private function enter(object $iv, ?HiringCandidate $c, string $party, string $pass, string $identity, string $name, string $lkRole, bool $moderator, ?int $uid, ?User $user)
    {
        $call = HiringRoom::ensureCall($iv);
        if ($call->isEnded() && $iv->status !== 'done') {
            $call->update(['status' => 'live', 'ended_at' => null]);
        }
        if ($party === 'observer') {
            $call = $call->fresh();
        } else {
            $call = HiringRoom::markJoined($iv, $call, $party);
        }
        $meta = ['role' => $lkRole, 'avatar' => $user->profile_pic ?? null, 'admin' => $user ? in_array((int) $user->user_role, [1, 2], true) : false];
        $lk = LiveKit::joinToken($call->roomName(), $identity, $name, $meta);

        return response()->json([
            'url' => LiveKit::url(),
            'token' => $lk,
            'call' => HiringRoom::callPresent($call),
            'me' => ['id' => $identity, 'name' => $name, 'role' => $lkRole, 'moderator' => $moderator, 'admin' => $meta['admin']],
            'role' => $pass,
            'room_token' => HiringRoom::issue((int) $iv->id, $pass, $identity, $name, $uid),
            'interview' => ['id' => (int) $iv->id, 'level' => $iv->level] + $this->when($iv),
            'candidate_name' => $c->name ?? null,
            'recording' => (bool) $call->record,
        ]);
    }

    /** POST /api/hiring/interviews/{id}/join - a signed-in team member (interviewer, HR, admin, executive) enters directly. */
    public function staffJoin($id)
    {
        if ($r = $this->unavailable()) {
            return $r;
        }
        $user = Auth::user();
        $iv = Iv::row((int) $id);
        if (!$iv) {
            return response()->json(['message' => 'Interview not found.'], 404);
        }
        $isInterviewer = $iv->interviewer_user_id && (int) $iv->interviewer_user_id === (int) $user->id;
        if (!$isInterviewer && !HiringAccess::canManage($user)) {
            return response()->json(['message' => 'Interview not found.'], 404);
        }
        $st = HiringRoom::state($iv, 'interviewer');
        if (!$st['can_join'] && !HiringAccess::isLead($user)) {
            return $this->closed($st);
        }
        if (in_array($iv->status, ['cancelled', 'no_show'], true) && !HiringAccess::isLead($user)) {
            return $this->closed($st);
        }

        return $this->enter($iv, $this->candidate($iv), $isInterviewer ? 'interviewer' : 'observer', $isInterviewer ? 'interviewer' : 'observer', (string) $user->id, $user->name, 'host', true, (int) $user->id, $user);
    }

    /* ------------------------------------------------------------------ the interviewer's side (signed pass) */

    /** @return array{0: object, 1: array}|\Illuminate\Http\JsonResponse */
    private function pass(Request $request, $id)
    {
        $p = HiringRoom::verify($request->header('X-Room-Token'));
        if (!$p || (int) $p['iv'] !== (int) $id || !in_array($p['role'], ['interviewer', 'observer'], true)) {
            return response()->json(['message' => 'Your session for this interview has ended. Open the interview link again.', 'state' => 'expired'], 401);
        }
        $iv = Iv::row((int) $id);
        if (!$iv) {
            return response()->json(['message' => 'Interview not found.'], 404);
        }

        return [$iv, $p];
    }

    private function key(array $p): string
    {
        return $p['uid'] ? 'u' . $p['uid'] : 'ext';
    }

    /** GET /api/hiring/room/{id}/panel */
    public function panel(Request $request, $id)
    {
        $x = $this->pass($request, $id);
        if ($x instanceof \Illuminate\Http\JsonResponse) {
            return $x;
        }
        [$iv, $p] = $x;

        return response()->json(HiringRoom::panel($iv, $this->key($p)));
    }

    /** PUT /api/hiring/room/{id}/grades  { criterion_id, score 1-5 (null clears), comment? } */
    public function grade(Request $request, $id)
    {
        $x = $this->pass($request, $id);
        if ($x instanceof \Illuminate\Http\JsonResponse) {
            return $x;
        }
        [$iv, $p] = $x;
        if (in_array($iv->status, ['cancelled', 'no_show'], true)) {
            return response()->json(['message' => 'This interview is closed.'], 422);
        }
        $data = $request->validate(['criterion_id' => 'required|integer|exists:hiring_criteria,id', 'score' => 'nullable|integer|min:1|max:5', 'comment' => 'nullable|string|max:500']);
        $by = $p['uid'] ?: 0;
        $q = DB::table('hiring_interview_grades')->where('interview_id', $iv->id)->where('criterion_id', $data['criterion_id'])->where('graded_by', $by);
        if (($data['score'] ?? null) === null) {
            $q->delete();
        } elseif ($q->exists()) {
            $q->update(['score' => $data['score'], 'comment' => $data['comment'] ?? null, 'graded_by_name' => $p['name'], 'updated_at' => now()]);
        } else {
            DB::table('hiring_interview_grades')->insert(['interview_id' => $iv->id, 'criterion_id' => $data['criterion_id'], 'graded_by' => $by, 'graded_by_name' => $p['name'], 'score' => $data['score'], 'comment' => $data['comment'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['ok' => true, 'score' => HiringRoom::gradeScore((int) $iv->id)]);
    }

    /** PUT /api/hiring/room/{id}/questions  { question_id, rating good|ok|weak|skipped|null, note? } */
    public function markQuestion(Request $request, $id)
    {
        $x = $this->pass($request, $id);
        if ($x instanceof \Illuminate\Http\JsonResponse) {
            return $x;
        }
        [$iv] = $x;
        $data = $request->validate(['question_id' => 'required|integer|exists:hiring_questions,id', 'rating' => 'nullable|in:good,ok,weak,skipped', 'note' => 'nullable|string|max:500']);
        $text = DB::table('hiring_questions')->where('id', $data['question_id'])->value('question');
        $row = DB::table('hiring_interview_questions')->where('interview_id', $iv->id)->where('question_id', $data['question_id']);
        if (($data['rating'] ?? null) === null && ($data['note'] ?? '') === '') {
            $row->delete();
        } elseif ($row->exists()) {
            $row->update(['rating' => $data['rating'] ?? null, 'note' => $data['note'] ?? null, 'updated_at' => now()]);
        } else {
            DB::table('hiring_interview_questions')->insert(['interview_id' => $iv->id, 'question_id' => $data['question_id'], 'question' => mb_substr((string) $text, 0, 2000), 'rating' => $data['rating'] ?? null, 'note' => $data['note'] ?? null, 'asked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }

    /** PUT /api/hiring/room/{id}/summary  { summary?, decision? } - the draft, saved as you type. */
    public function draft(Request $request, $id)
    {
        $x = $this->pass($request, $id);
        if ($x instanceof \Illuminate\Http\JsonResponse) {
            return $x;
        }
        [$iv] = $x;
        $data = $request->validate(['summary' => 'nullable|string|max:5000', 'decision' => 'nullable|in:pass,hold,reject']);
        DB::table('hiring_interviews')->where('id', $iv->id)->update(array_intersect_key($data, ['summary' => 1, 'decision' => 1]) + ['updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /** POST /api/hiring/room/{id}/end  { decision?, score?, summary? } - finishes the meeting for everyone. */
    public function end(Request $request, $id)
    {
        $x = $this->pass($request, $id);
        if ($x instanceof \Illuminate\Http\JsonResponse) {
            return $x;
        }
        [$iv, $p] = $x;
        if ($p['role'] === 'observer') {
            $u = $p['uid'] ? User::find($p['uid']) : null;
            if (!$u || !HiringAccess::canManage($u)) {
                return response()->json(['message' => 'Only the interviewer can finish the interview.'], 403);
            }
        }
        if (in_array($iv->status, ['cancelled', 'no_show'], true)) {
            return response()->json(['message' => 'This interview is closed.'], 422);
        }
        $data = $request->validate(['decision' => 'nullable|in:pass,hold,reject', 'score' => 'nullable|numeric|min:0|max:5', 'summary' => 'nullable|string|max:5000']);
        $already = $iv->status === 'done';
        $data['score'] = $data['score'] ?? HiringRoom::gradeScore((int) $iv->id);
        $fresh = Iv::complete($iv, $data, $p['uid']);
        HiringRoom::end($fresh);
        if (!$already) {
            Iv::announceDone($fresh, $p['uid']);
        }

        return response()->json(['ok' => true, 'score' => $fresh->score !== null ? (float) $fresh->score : null]);
    }

    /* ------------------------------------------------------------------ test task upload (candidate, large files) */

    /** @return array{0: object, 1: array}|\Illuminate\Http\JsonResponse */
    private function uploader($token)
    {
        if ($r = $this->unavailable()) {
            return $r;
        }
        $hit = HiringRoom::byToken((string) $token);
        if (!$hit || $hit[1] !== 'candidate') {
            return $this->notFound();
        }
        $st = HiringRoom::state($hit[0], 'candidate');
        if (!$st['can_upload']) {
            return response()->json(['message' => 'You can send your files while the interview is on and for ' . HiringRoom::UPLOAD_DAYS . ' days after it.', 'state' => $st['state']], 409);
        }

        return [$hit[0], $st];
    }

    /** POST /api/hiring/join/{token}/files/start  { name, size, mime? } */
    public function uploadStart(Request $request, $token)
    {
        $x = $this->uploader($token);
        if ($x instanceof \Illuminate\Http\JsonResponse) {
            return $x;
        }
        [$iv] = $x;
        $data = $request->validate(['name' => 'required|string|max:250', 'size' => 'required|integer|min:1|max:' . HiringRoom::MAX_UPLOAD_BYTES, 'mime' => 'nullable|string|max:120']);
        $safe = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $data['name']) ?: 'file';
        $path = 'hiring/' . $iv->candidate_id . '/' . uniqid() . '_' . $safe;
        try {
            $url = app(OneDriveService::class)->createUploadSession($path);
        } catch (\Throwable $e) {
            \Log::warning('Hiring upload session failed: ' . $e->getMessage());

            return response()->json(['message' => 'The file could not be started right now. Please try again in a moment.'], 502);
        }
        $id = Str::random(32);
        Cache::put('hiring.up.' . $id, ['url' => Crypt::encryptString($url), 'path' => $path, 'size' => (int) $data['size'], 'name' => $data['name'], 'mime' => $data['mime'] ?? null, 'iv' => (int) $iv->id, 'next' => 0], now()->addHours(12));

        return response()->json(['upload_id' => $id, 'chunk_size' => self::CHUNK]);
    }

    /** PUT /api/hiring/join/{token}/files/chunk  headers: X-Upload-Id, Content-Range: bytes a-b/total ; body = the bytes */
    public function uploadChunk(Request $request, $token)
    {
        $x = $this->uploader($token);
        if ($x instanceof \Illuminate\Http\JsonResponse) {
            return $x;
        }
        [$iv] = $x;
        $key = 'hiring.up.' . (string) $request->header('X-Upload-Id');
        $up = Cache::get($key);
        if (!$up || (int) $up['iv'] !== (int) $iv->id) {
            return response()->json(['message' => 'This upload expired. Please start the file again.'], 410);
        }
        if (!preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', (string) $request->header('Content-Range'), $m)) {
            return response()->json(['message' => 'Bad upload part.'], 422);
        }
        [$start, $end, $total] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        $body = $request->getContent();
        if ($total !== (int) $up['size'] || $end < $start || strlen($body) !== $end - $start + 1 || $end >= $total) {
            return response()->json(['message' => 'The upload part does not match the file.'], 422);
        }
        if ($start !== (int) $up['next']) {
            // a repeated part (the answer was lost on the way) is fine; a gap is not
            if ($start < (int) $up['next']) {
                return response()->json(['done' => false, 'next' => (int) $up['next']]);
            }

            return response()->json(['message' => 'An upload part is missing. Please start the file again.', 'next' => (int) $up['next']], 409);
        }
        try {
            $res = Http::withHeaders(['Content-Range' => "bytes {$start}-{$end}/{$total}"])->withBody($body, 'application/octet-stream')->timeout(180)->put(Crypt::decryptString($up['url']));
        } catch (\Throwable $e) {
            \Log::warning('Hiring upload part failed: ' . $e->getMessage());

            return response()->json(['message' => 'The connection to the file store was interrupted. Please try again.'], 502);
        }
        if (!in_array($res->status(), [200, 201, 202], true)) {
            \Log::warning('Hiring upload part refused: ' . $res->status() . ' ' . mb_substr((string) $res->body(), 0, 200));

            return response()->json(['message' => 'The file store did not accept this part. Please try again.'], 502);
        }
        $up['next'] = $end + 1;
        if ($end + 1 < $total) {
            Cache::put($key, $up, now()->addHours(12));

            return response()->json(['done' => false, 'next' => $up['next']]);
        }

        Cache::forget($key);
        $c = $this->candidate($iv);
        $fid = DB::table('hiring_candidate_files')->insertGetId([
            'candidate_id' => $iv->candidate_id, 'kind' => 'test', 'name' => mb_substr($up['name'], 0, 250), 'path' => $up['path'],
            'mime' => mb_substr((string) $up['mime'], 0, 120), 'size' => $total, 'uploaded_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($c) {
            Iv::testSubmitted($c, $iv, $up['name']);
        }

        return response()->json(['done' => true, 'file' => ['id' => $fid, 'name' => $up['name'], 'size' => $total]]);
    }

    /* ------------------------------------------------------------------ the recording, for HR */

    /** GET /api/hiring/interviews/{id}/recording */
    public function recording($id)
    {
        $user = Auth::user();
        if (!HiringAccess::canManage($user)) {
            return response()->json(['message' => 'Recording not found.'], 404);
        }
        $iv = Iv::row((int) $id);
        $call = $iv && $iv->call_id ? Call::find($iv->call_id) : null;
        if (!$call) {
            return response()->json(['message' => 'This interview has no recording.'], 404);
        }
        if ($call->recording_state !== 'ready' || !$call->recording_path) {
            return response()->json(['state' => $call->recording_state, 'message' => $call->recording_state === 'processing' ? 'The recording is still being prepared. Try again in a few minutes.' : 'There is no recording for this interview.'], 409);
        }
        try {
            $url = app(OneDriveService::class)->getDirectFileUrl($call->recording_path);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'The recording could not be opened right now. Try again in a moment.'], 502);
        }

        return response()->json(['url' => $url, 'size' => $call->recording_size, 'seconds' => $call->recording_seconds]);
    }
}
