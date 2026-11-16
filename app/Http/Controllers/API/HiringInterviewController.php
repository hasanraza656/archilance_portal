<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\HiringCandidate;
use App\Models\User;
use App\Services\HiringInterviews as Iv;
use App\Services\HiringSetup;
use App\Support\HiringAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Planning and running interviews from the hiring board. HR / admins / executives plan and change them; the person
 * taking an interview may open it and finish it. Candidate and outside-interviewer access comes in with the
 * interview room (private links), not through these routes.
 */
class HiringInterviewController extends Controller
{
    private function me(): User
    {
        return Auth::user();
    }

    private function unavailable(bool $needHr = true)
    {
        if (!HiringSetup::ready() || !Iv::ready()) {
            return response()->json(['ready' => false, 'message' => 'Interviews are not set up yet. An admin needs to press "Update database" in System Settings.'], 503);
        }
        if ($needHr && !HiringAccess::canManage($this->me())) {
            return response()->json(['message' => 'You do not have access to Hiring.'], 403);
        }

        return null;
    }

    private function people(iterable $rows): array
    {
        $ids = collect($rows)->pluck('interviewer_user_id')->filter()->unique()->values();

        return $ids->isEmpty() ? [] : User::whereIn('id', $ids)->get()->mapWithKeys(fn ($u) => [(int) $u->id => ['id' => (int) $u->id, 'name' => $u->name, 'pic' => $u->profile_pic ?: null]])->all();
    }

    private function cand(?HiringCandidate $c): ?array
    {
        return $c ? ['id' => (int) $c->id, 'name' => $c->name, 'position' => $c->position, 'email' => $c->email, 'phone' => $c->phone, 'stage' => $c->stage, 'category_id' => $c->category_id ? (int) $c->category_id : null] : null;
    }

    private function full(object $iv, bool $links = true): array
    {
        Iv::primeCalls([$iv]);
        $c = HiringCandidate::withTrashed()->find($iv->candidate_id);

        return Iv::present($iv, $this->people([$iv]), $this->cand($c), $links);
    }

    /** May this person open / finish this interview? HR and leads always; the staff interviewer for theirs. */
    private function canAct(object $iv): bool
    {
        $u = $this->me();

        return HiringAccess::canManage($u) || ($iv->interviewer_user_id && (int) $iv->interviewer_user_id === (int) $u->id);
    }

    private function rules(bool $creating): array
    {
        $r = $creating ? 'required' : 'sometimes|required';

        return [
            'date' => $r . '|date_format:Y-m-d',
            'time' => $r . '|date_format:H:i',
            'tz' => 'sometimes|string|max:60',
            'duration_min' => 'sometimes|integer|min:10|max:240',
            'level' => 'nullable|string|max:60',
            'interviewer_user_id' => 'nullable|integer|exists:users,id',
            'ext_name' => 'nullable|string|max:150',
            'ext_email' => 'nullable|email|max:190',
            'notify_ids' => 'nullable|array|max:30',
            'notify_ids.*' => 'integer|exists:users,id',
            'note' => 'nullable|string|max:2000',
            'allow_conflict' => 'nullable|boolean',
            'allow_existing' => 'nullable|boolean',
        ];
    }

    /** The interviewer must be a staff member, or an outside person with a name and an email. */
    private function checkInterviewer(array $data, bool $required)
    {
        $hasStaff = !empty($data['interviewer_user_id']);
        $hasExt = !empty($data['ext_email']) || !empty($data['ext_name']);
        if (!$hasStaff && !$hasExt) {
            return $required ? response()->json(['message' => 'Choose who will take this interview.', 'errors' => ['interviewer_user_id' => ['Choose who will take this interview.']]], 422) : null;
        }
        if ($hasStaff) {
            $u = User::find($data['interviewer_user_id']);
            if (!$u || !in_array((int) $u->user_role, [1, 2, 3], true)) {
                return response()->json(['message' => 'The interviewer must be a team member.', 'errors' => ['interviewer_user_id' => ['The interviewer must be a team member.']]], 422);
            }

            return null;
        }
        if (empty($data['ext_name']) || empty($data['ext_email'])) {
            return response()->json(['message' => 'For someone outside the team, enter their name and email.', 'errors' => ['ext_email' => ['For someone outside the team, enter their name and email.']]], 422);
        }

        return null;
    }

    /* ------------------------------------------------------------------ plan / change */

    /** POST /api/hiring/candidates/{id}/interviews */
    public function store(Request $request, $id)
    {
        if ($r = $this->unavailable()) {
            return $r;
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $data = $request->validate($this->rules(true));
        if ($bad = $this->checkInterviewer($data, true)) {
            return $bad;
        }
        $tz = $data['tz'] ?? (string) HiringSetup::get('default_tz', 'Asia/Karachi');
        $starts = Iv::startsFrom($data['date'], $data['time'], $tz);
        if (!$starts) {
            return response()->json(['message' => 'That date or time does not look right.', 'errors' => ['date' => ['That date or time does not look right.']]], 422);
        }
        if ($starts->lt(Carbon::now('UTC')->subMinutes(5))) {
            return response()->json(['message' => 'That time has already passed. Pick a time in the future.', 'errors' => ['time' => ['That time has already passed.']]], 422);
        }
        $minutes = (int) ($data['duration_min'] ?? HiringSetup::get('default_duration', 45));

        if (!$request->boolean('allow_existing')) {
            $open = DB::table('hiring_interviews')->where('candidate_id', $c->id)->whereIn('status', ['scheduled', 'live'])->orderBy('starts_at')->first();
            if ($open) {
                return response()->json([
                    'message' => $c->name . ' already has an interview planned for ' . Iv::dateText(Carbon::parse($open->starts_at, 'UTC'), $open->tz) . ' at ' . Iv::timeText(Carbon::parse($open->starts_at, 'UTC'), $open->tz) . '.',
                    'existing' => ['id' => (int) $open->id],
                ], 409);
            }
        }
        if (!$request->boolean('allow_conflict') && ($clash = Iv::conflictFor($data['interviewer_user_id'] ?? null, $starts, $minutes))) {
            return response()->json(['message' => 'This interviewer is already busy then: ' . $clash['candidate'] . ' at ' . $clash['at'] . '.', 'conflict' => $clash], 409);
        }

        $iv = DB::transaction(fn () => Iv::create($c, [
            'starts' => $starts, 'tz' => $tz, 'duration_min' => $minutes, 'level' => $data['level'] ?? null,
            'interviewer_user_id' => $data['interviewer_user_id'] ?? null, 'ext_name' => $data['ext_name'] ?? null, 'ext_email' => $data['ext_email'] ?? null,
            'notify_ids' => $data['notify_ids'] ?? [], 'note' => $data['note'] ?? null,
        ], $this->me()->id));

        // the people ticked here are ticked again the next time this person plans an interview
        if (array_key_exists('notify_ids', $data)) {
            HiringSetup::rememberNotify((int) $this->me()->id, $data['notify_ids'] ?? []);
        }
        $warnings = Iv::announce($iv, 'new', $this->me()->id);
        \App\Services\CalendarSync::interview((int) $iv->id);

        return response()->json($this->full($iv) + ['warnings' => $warnings, 'invite_text' => Iv::inviteText($iv, $c->fresh())], 201);
    }

    /** PUT /api/hiring/interviews/{id} */
    public function update(Request $request, $id)
    {
        if ($r = $this->unavailable()) {
            return $r;
        }
        $iv = Iv::row((int) $id);
        if (!$iv) {
            return response()->json(['message' => 'Interview not found.'], 404);
        }
        if (!in_array($iv->status, ['scheduled', 'live'], true)) {
            return response()->json(['message' => 'This interview is already ' . str_replace('_', ' ', $iv->status) . ' and cannot be changed.'], 422);
        }
        $data = $request->validate($this->rules(false));
        $tz = $data['tz'] ?? $iv->tz;
        $local = Iv::local(Carbon::parse($iv->starts_at, 'UTC'), $iv->tz);
        $date = $data['date'] ?? $local->format('Y-m-d');
        $time = $data['time'] ?? $local->format('H:i');
        $starts = Iv::startsFrom($date, $time, $tz);
        if (!$starts) {
            return response()->json(['message' => 'That date or time does not look right.', 'errors' => ['date' => ['That date or time does not look right.']]], 422);
        }
        $timeChanged = $starts->format('Y-m-d H:i') !== Carbon::parse($iv->starts_at, 'UTC')->format('Y-m-d H:i');
        if ($timeChanged && $starts->lt(Carbon::now('UTC')->subMinutes(5))) {
            return response()->json(['message' => 'That time has already passed. Pick a time in the future.', 'errors' => ['time' => ['That time has already passed.']]], 422);
        }
        if (array_key_exists('interviewer_user_id', $data) || array_key_exists('ext_email', $data)) {
            if ($bad = $this->checkInterviewer($data, true)) {
                return $bad;
            }
        }
        $minutes = (int) ($data['duration_min'] ?? $iv->duration_min);
        $interviewerId = array_key_exists('interviewer_user_id', $data) ? ($data['interviewer_user_id'] ?? null) : $iv->interviewer_user_id;
        if (!$request->boolean('allow_conflict') && ($timeChanged || array_key_exists('interviewer_user_id', $data)) && ($clash = Iv::conflictFor($interviewerId ? (int) $interviewerId : null, $starts, $minutes, (int) $iv->id))) {
            return response()->json(['message' => 'This interviewer is already busy then: ' . $clash['candidate'] . ' at ' . $clash['at'] . '.', 'conflict' => $clash], 409);
        }

        $payload = ['starts' => $starts, 'tz' => $tz, 'duration_min' => $minutes];
        foreach (['level', 'note', 'notify_ids'] as $k) {
            if (array_key_exists($k, $data)) {
                $payload[$k] = $data[$k];
            }
        }
        if (array_key_exists('interviewer_user_id', $data) || array_key_exists('ext_email', $data)) {
            $payload['interviewer_user_id'] = $data['interviewer_user_id'] ?? null;
            $payload['ext_name'] = $data['ext_name'] ?? null;
            $payload['ext_email'] = $data['ext_email'] ?? null;
        }
        [$fresh, $moved, $personChanged] = Iv::update($iv, $payload, $this->me()->id);
        $warnings = ($moved || $personChanged) ? Iv::announce($fresh, 'changed', $this->me()->id, $personChanged ? $iv : null) : [];
        if ($moved || $personChanged || array_key_exists('notify_ids', $payload)) {
            \App\Services\CalendarSync::interview((int) $fresh->id);
            if ($personChanged && $iv->interviewer_user_id) {
                // the person who was taken off it loses the event too
                \App\Services\CalendarSync::forget((int) $iv->id, [(int) $iv->interviewer_user_id]);
            }
        }
        $c = HiringCandidate::find($fresh->candidate_id);

        return response()->json($this->full($fresh) + ['warnings' => $warnings, 'invite_text' => $c ? Iv::inviteText($fresh, $c) : null]);
    }

    /** POST /api/hiring/interviews/{id}/cancel  { reason? } */
    public function cancel(Request $request, $id)
    {
        if ($r = $this->unavailable()) {
            return $r;
        }
        $iv = Iv::row((int) $id);
        if (!$iv) {
            return response()->json(['message' => 'Interview not found.'], 404);
        }
        if (!in_array($iv->status, ['scheduled', 'live'], true)) {
            return response()->json(['message' => 'This interview is already ' . str_replace('_', ' ', $iv->status) . '.'], 422);
        }
        $data = $request->validate(['reason' => 'nullable|string|max:300']);
        $fresh = Iv::cancel($iv, $data['reason'] ?? null, $this->me()->id);
        Iv::announceCancelled($fresh, $this->me()->id);
        \App\Services\CalendarSync::interview((int) $fresh->id);

        return response()->json($this->full($fresh));
    }

    /** POST /api/hiring/interviews/{id}/no-show */
    public function noShow($id)
    {
        if ($r = $this->unavailable()) {
            return $r;
        }
        $iv = Iv::row((int) $id);
        if (!$iv) {
            return response()->json(['message' => 'Interview not found.'], 404);
        }
        if (!in_array($iv->status, ['scheduled', 'live'], true)) {
            return response()->json(['message' => 'This interview is already ' . str_replace('_', ' ', $iv->status) . '.'], 422);
        }
        $fresh = Iv::noShow($iv, $this->me()->id);
        Iv::announceNoShow($fresh, $this->me()->id);
        \App\Services\CalendarSync::interview((int) $fresh->id);

        return response()->json($this->full($fresh));
    }

    /** POST /api/hiring/interviews/{id}/complete  { decision?, score?, summary? } - HR or the interviewer. */
    public function complete(Request $request, $id)
    {
        if ($r = $this->unavailable(false)) {
            return $r;
        }
        $iv = Iv::row((int) $id);
        if (!$iv || !$this->canAct($iv)) {
            return response()->json(['message' => 'Interview not found.'], 404);
        }
        if (in_array($iv->status, ['cancelled', 'no_show'], true)) {
            return response()->json(['message' => 'This interview was ' . str_replace('_', ' ', $iv->status) . ' and cannot be finished.'], 422);
        }
        $data = $request->validate(['decision' => 'nullable|in:pass,hold,reject', 'score' => 'nullable|numeric|min:0|max:5', 'summary' => 'nullable|string|max:5000']);
        $already = $iv->status === 'done';
        $fresh = Iv::complete($iv, $data, $this->me()->id);
        if (!$already) {
            Iv::announceDone($fresh, $this->me()->id);
        }

        return response()->json($this->full($fresh, HiringAccess::canManage($this->me())));
    }

    /* ------------------------------------------------------------------ read */

    /** GET /api/hiring/interviews?scope=upcoming|past|all&interviewer_id=&candidate_id= */
    public function index(Request $request)
    {
        if ($r = $this->unavailable()) {
            return $r;
        }
        $q = DB::table('hiring_interviews');
        $scope = $request->query('scope', 'upcoming');
        $now = Carbon::now('UTC')->format('Y-m-d H:i:s');
        if ($scope === 'upcoming') {
            $q->whereIn('status', ['scheduled', 'live'])->orderBy('starts_at');
        } elseif ($scope === 'past') {
            $q->where(fn ($w) => $w->whereIn('status', ['done', 'cancelled', 'no_show'])->orWhere(fn ($x) => $x->whereIn('status', ['scheduled', 'live'])->where('starts_at', '<', Carbon::now('UTC')->subMinutes(30)->format('Y-m-d H:i:s'))))->orderByDesc('starts_at');
        } else {
            $q->orderByDesc('starts_at');
        }
        if ($request->filled('interviewer_id')) {
            $q->where('interviewer_user_id', (int) $request->query('interviewer_id'));
        }
        if ($request->filled('candidate_id')) {
            $q->where('candidate_id', (int) $request->query('candidate_id'));
        }
        $rows = $q->limit(300)->get();
        Iv::primeCalls($rows);
        $people = $this->people($rows);
        $cands = HiringCandidate::withTrashed()->whereIn('id', $rows->pluck('candidate_id')->unique())->get()->keyBy('id');

        return response()->json(['interviews' => $rows->map(fn ($iv) => Iv::present($iv, $people, $this->cand($cands[$iv->candidate_id] ?? null)))->values(), 'now' => $now]);
    }

    /** GET /api/hiring/interviews/{id} */
    public function show($id)
    {
        if ($r = $this->unavailable(false)) {
            return $r;
        }
        $iv = Iv::row((int) $id);
        if (!$iv || !$this->canAct($iv)) {
            return response()->json(['message' => 'Interview not found.'], 404);
        }
        $c = HiringCandidate::withTrashed()->find($iv->candidate_id);

        $hr = HiringAccess::canManage($this->me());

        return response()->json($this->full($iv, $hr) + ['invite_text' => $hr && $c ? Iv::inviteText($iv, $c) : null] + Iv::reviewDetails($iv));
    }

    /** GET /api/hiring/my-interviews - for any team member: the interviews they take. */
    public function mine()
    {
        if ($r = $this->unavailable(false)) {
            return $r;
        }
        $rows = DB::table('hiring_interviews')->where('interviewer_user_id', $this->me()->id)
            ->where(fn ($w) => $w->whereIn('status', ['scheduled', 'live'])->orWhere('starts_at', '>=', Carbon::now('UTC')->subDays(30)->format('Y-m-d H:i:s')))
            ->orderBy('starts_at')->limit(100)->get();
        Iv::primeCalls($rows);
        $cands = HiringCandidate::withTrashed()->whereIn('id', $rows->pluck('candidate_id')->unique())->get()->keyBy('id');

        return response()->json(['interviews' => $rows->map(fn ($iv) => Iv::present($iv, [], $this->cand($cands[$iv->candidate_id] ?? null)))->values()]);
    }
}
