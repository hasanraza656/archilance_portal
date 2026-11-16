<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\HiringCandidate;
use App\Models\User;
use App\Services\HiringInterviews;
use App\Services\HiringSetup;
use App\Services\OneDriveService;
use App\Support\HiringAccess;
use App\Support\HiringStages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The hiring board: candidates, their notes / files / timeline, and the module's settings, categories, question
 * bank and grading criteria. For admins, executives and the HR team (see HiringAccess).
 *
 * Nothing is hard-deleted: removing a candidate archives it (and a deleted one is only soft-deleted).
 */
class HiringController extends Controller
{
    private const SOURCES = ['LinkedIn', 'Referral', 'Website', 'Indeed', 'Facebook', 'Instagram', 'WhatsApp', 'Walk-in', 'Other'];
    private const LEVELS = ['basic', 'medium', 'advanced'];

    /* ------------------------------------------------------------------ guards */

    private function me(): User
    {
        return Auth::user();
    }

    /** Returns an error response when hiring is unavailable or the person may not use it. */
    private function deny(bool $leadOnly = false)
    {
        $u = $this->me();
        if (!HiringSetup::ready()) {
            return response()->json(['ready' => false, 'message' => 'Hiring is not set up yet. An admin needs to press "Update database" in System Settings.'], 503);
        }
        $ok = $leadOnly ? HiringAccess::isLead($u) : HiringAccess::canManage($u);
        if (!$ok) {
            return response()->json(['message' => 'You do not have access to Hiring.'], 403);
        }
        HiringSetup::ensureSeeded();
        // The hosting cron is the main sender of interview reminders; this makes sure none is missed while HR is working.
        try {
            if (HiringInterviews::ready() && Cache::add('hiring.remind.lazy', 1, 60)) {
                HiringInterviews::remindDue();
            }
        } catch (\Throwable $e) {
            \Log::warning('Lazy interview reminders failed: ' . $e->getMessage());
        }

        return null;
    }

    private function log(int $candidateId, string $type, string $message, array $meta = []): void
    {
        DB::table('hiring_activity')->insert([
            'candidate_id' => $candidateId,
            'user_id' => $this->me()->id,
            'type' => $type,
            'message' => mb_substr($message, 0, 500),
            'meta' => $meta ? json_encode($meta) : null,
            'created_at' => now(),
        ]);
    }

    /** The stored picture path as it is; the portal turns it into the right address (it knows both storage hosts). */
    private function pic(?string $path): ?string
    {
        return $path ?: null;
    }

    private function person(?User $u): ?array
    {
        return $u ? ['id' => (int) $u->id, 'name' => $u->name, 'pic' => $this->pic($u->profile_pic)] : null;
    }

    /** @param \Illuminate\Support\Collection|array $ids @return array<int, array> */
    private function people($ids): array
    {
        $ids = collect($ids)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return User::whereIn('id', $ids)->get()->mapWithKeys(fn ($u) => [(int) $u->id => $this->person($u)])->all();
    }

    private function present(HiringCandidate $c, array $people, array $cats, array $counts = []): array
    {
        $changed = $c->stage_changed_at ?: $c->created_at;

        return [
            'id' => (int) $c->id,
            'name' => $c->name,
            'email' => $c->email,
            'phone' => $c->phone,
            'city' => $c->city,
            'category_id' => $c->category_id ? (int) $c->category_id : null,
            'category' => $c->category_id ? ($cats[(int) $c->category_id] ?? null) : null,
            'position' => $c->position,
            'source' => $c->source,
            'linkedin_url' => $c->linkedin_url,
            'portfolio_url' => $c->portfolio_url,
            'experience_years' => $c->experience_years,
            'current_salary' => $c->current_salary,
            'expected_salary' => $c->expected_salary,
            'notice_period' => $c->notice_period,
            'employee_type' => $c->employee_type ?? null,
            'gender' => $c->gender ?? null,
            'reports_to' => ($c->reports_to ?? null) ? (int) $c->reports_to : null,
            'stage' => $c->stage,
            'days_in_stage' => $changed ? (int) $changed->diffInDays(now()) : 0,
            'stage_changed_at' => optional($c->stage_changed_at)->toIso8601String(),
            'owner_id' => $c->owner_id ? (int) $c->owner_id : null,
            'owner' => $c->owner_id ? ($people[(int) $c->owner_id] ?? null) : null,
            'score' => $c->score,
            'decision' => $c->decision,
            'summary' => $c->summary,
            'reject_reason' => $c->reject_reason,
            'revisit_on' => optional($c->revisit_on)->format('Y-m-d'),
            'offer_salary' => $c->offer_salary,
            'offer_status' => $c->offer_status,
            'offer_sent_on' => optional($c->offer_sent_on)->format('Y-m-d'),
            'joining_date' => optional($c->joining_date)->format('Y-m-d'),
            'hired_user_id' => $c->hired_user_id ? (int) $c->hired_user_id : null,
            'onboarded' => (bool) $c->onboarded_at,
            'can_onboard' => $c->stage === 'hired' && !$c->hired_user_id,
            'archived' => (bool) $c->archived_at,
            'created_at' => optional($c->created_at)->toIso8601String(),
            'next_interview' => $counts['next'][$c->id] ?? null,
            'notes_count' => (int) ($counts['notes'][$c->id] ?? 0),
            'files_count' => (int) ($counts['files'][$c->id] ?? 0),
        ];
    }

    private function categoryMap(): array
    {
        return DB::table('hiring_categories')->get()->mapWithKeys(fn ($r) => [(int) $r->id => ['id' => (int) $r->id, 'name' => $r->name]])->all();
    }

    private function counts(array $ids): array
    {
        if (!$ids) {
            return ['notes' => [], 'files' => [], 'next' => []];
        }

        return [
            'notes' => DB::table('hiring_candidate_notes')->whereIn('candidate_id', $ids)->select('candidate_id', DB::raw('count(*) c'))->groupBy('candidate_id')->pluck('c', 'candidate_id')->all(),
            'files' => DB::table('hiring_candidate_files')->whereIn('candidate_id', $ids)->select('candidate_id', DB::raw('count(*) c'))->groupBy('candidate_id')->pluck('c', 'candidate_id')->all(),
            'next' => HiringInterviews::nextFor($ids),
        ];
    }

    /* ------------------------------------------------------------------ bootstrap / board */

    /** GET /api/hiring/bootstrap - everything the screen needs before showing the board. */
    public function bootstrap()
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $me = $this->me();
        $team = HiringSetup::hrTeam();
        $staff = User::whereIn('user_role', [1, 2, 3])->orderBy('name')->get(['id', 'name', 'email', 'profile_pic', 'employee_type']);

        return response()->json([
            'ready' => true,
            'stages' => HiringStages::all(),
            'sources' => self::SOURCES,
            'categories' => DB::table('hiring_categories')->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'slug', 'active']),
            'hr_team' => array_values(array_filter(array_map(fn ($id) => $this->people([$id])[$id] ?? null, $team))),
            'staff' => $staff->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->name, 'email' => $u->email, 'pic' => $this->pic($u->profile_pic), 'type' => $u->employee_type])->values(),
            'me' => ['id' => (int) $me->id, 'is_lead' => HiringAccess::isLead($me), 'is_hr' => HiringAccess::isHr($me)],
            'notify_users' => HiringSetup::notifyUsers(),
            // who this person told about their last interview: ticked again next time (still changeable)
            'last_notify_ids' => HiringSetup::lastNotify((int) $me->id, $staff->pluck('id')->map(fn ($i) => (int) $i)->all()),
            'reminder_minutes' => HiringSetup::reminderMinutes(),
            'interviews_ready' => HiringInterviews::ready(),
            'timezones' => collect(HiringInterviews::TIMEZONES)->map(fn ($label, $id) => ['id' => $id, 'label' => $label])->values(),
            'levels' => HiringInterviews::LEVELS,
            'default_tz' => (string) HiringSetup::get('default_tz', 'Asia/Karachi'),
            'default_duration' => (int) HiringSetup::get('default_duration', 45),
        ]);
    }

    /** GET /api/hiring/board?search=&category_id=&owner_id=&archived=0|1 - every candidate, light. */
    public function board(Request $request)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $q = HiringCandidate::query();
        $archived = $request->boolean('archived');
        $archived ? $q->whereNotNull('archived_at') : $q->whereNull('archived_at');

        if ($s = trim((string) $request->query('search', ''))) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $s) . '%';
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('position', 'like', $like));
        }
        if ($request->filled('category_id')) {
            $q->where('category_id', (int) $request->query('category_id'));
        }
        if ($request->filled('owner_id')) {
            $q->where('owner_id', (int) $request->query('owner_id'));
        }

        $rows = $q->orderBy('stage_order')->orderByDesc('id')->limit(2000)->get();
        $people = $this->people($rows->pluck('owner_id'));
        $cats = $this->categoryMap();
        $counts = $this->counts($rows->pluck('id')->all());

        $out = array_fill_keys(HiringStages::keys(), []);
        foreach ($rows as $c) {
            $out[$c->stage][] = $this->present($c, $people, $cats, $counts);
        }

        return response()->json(['columns' => $out, 'total' => $rows->count()]);
    }

    /* ------------------------------------------------------------------ candidates */

    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes|required';

        $profile = [];
        if (self::hasProfileColumns()) {
            // chosen when adding the candidate, carried into the account when they are added to the team
            $profile = [
                'employee_type' => 'nullable|in:Employee,Manager,Supervisor,Executive,Outsource,Internee',
                'gender' => 'nullable|in:male,female',
                'reports_to' => 'nullable|integer|exists:users,id',
            ];
        }

        return $profile + [
            'name' => "$req|string|max:150",
            'email' => 'nullable|email|max:190',
            'phone' => 'nullable|string|max:40',
            'city' => 'nullable|string|max:120',
            'category_id' => 'nullable|integer|exists:hiring_categories,id',
            'position' => 'nullable|string|max:160',
            'source' => 'nullable|string|max:60',
            'linkedin_url' => 'nullable|string|max:300',
            'portfolio_url' => 'nullable|string|max:300',
            'experience_years' => 'nullable|numeric|min:0|max:80',
            'current_salary' => 'nullable|string|max:60',
            'expected_salary' => 'nullable|string|max:60',
            'notice_period' => 'nullable|string|max:60',
            'owner_id' => 'nullable|integer|exists:users,id',
            'summary' => 'nullable|string|max:5000',
            'decision' => 'nullable|in:pass,hold,reject',
            'offer_salary' => 'nullable|string|max:60',
            'joining_date' => 'nullable|date',
        ];
    }

    /** The three profile columns exist only after the "hiring_candidate_profile" database update has been applied. */
    private static function hasProfileColumns(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = \Illuminate\Support\Facades\Schema::hasColumn('hiring_candidates', 'reports_to');
            } catch (\Throwable $e) {
                $has = false;
            }
        }

        return $has;
    }

    private function digits(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?? '';
    }

    /** Someone already on the board with the same email or phone (so HR does not add the same person twice). */
    private function findDuplicate(?string $email, ?string $phone, ?int $ignoreId = null): ?HiringCandidate
    {
        $email = $email ? mb_strtolower(trim($email)) : null;
        $d = $this->digits($phone);
        if (!$email && strlen($d) < 7) {
            return null;
        }
        $q = HiringCandidate::query()->where(function ($w) use ($email, $d) {
            if ($email) {
                $w->whereRaw('LOWER(email) = ?', [$email]);
            }
            if (strlen($d) >= 7) {
                $w->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+',''),'(','') LIKE ?", ['%' . substr($d, -9)]);
            }
        });
        if ($ignoreId) {
            $q->where('id', '!=', $ignoreId);
        }

        return $q->first();
    }

    /** POST /api/hiring/candidates */
    public function store(Request $request)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $data = $request->validate($this->rules(true) + ['stage' => 'nullable|string', 'allow_duplicate' => 'nullable|boolean']);
        $stage = $data['stage'] ?? 'to_contact';
        if (!HiringStages::valid($stage)) {
            return response()->json(['message' => 'Unknown column.'], 422);
        }
        if (!($data['allow_duplicate'] ?? false) && ($dup = $this->findDuplicate($data['email'] ?? null, $data['phone'] ?? null))) {
            return response()->json([
                'message' => $dup->name . ' is already on the board (' . HiringStages::label($dup->stage) . ').',
                'duplicate' => ['id' => (int) $dup->id, 'name' => $dup->name, 'stage' => $dup->stage, 'archived' => (bool) $dup->archived_at],
            ], 409);
        }
        unset($data['allow_duplicate'], $data['stage']);
        if (!empty($data['email'])) {
            $data['email'] = mb_strtolower(trim($data['email']));
        }
        $data['owner_id'] = $data['owner_id'] ?? $this->me()->id;

        $c = DB::transaction(function () use ($data, $stage) {
            $c = HiringCandidate::create($data + [
                'stage' => $stage,
                'stage_order' => HiringCandidate::topOrder($stage),
                'stage_changed_at' => now(),
                'created_by' => $this->me()->id,
            ]);
            $this->log($c->id, 'created', 'Added to the board in "' . HiringStages::label($stage) . '"');

            return $c;
        });

        return response()->json($this->one($c->fresh()), 201);
    }

    private function one(HiringCandidate $c): array
    {
        return $this->present($c, $this->people([$c->owner_id]), $this->categoryMap(), $this->counts([$c->id]));
    }

    /** GET /api/hiring/candidates/{id} - one person with notes, files and timeline. */
    public function show($id)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $notes = DB::table('hiring_candidate_notes')->where('candidate_id', $c->id)->orderByDesc('id')->get();
        $files = DB::table('hiring_candidate_files')->where('candidate_id', $c->id)->orderByDesc('id')->get();
        $activity = DB::table('hiring_activity')->where('candidate_id', $c->id)->orderByDesc('id')->limit(200)->get();
        $interviews = HiringInterviews::ready() ? DB::table('hiring_interviews')->where('candidate_id', $c->id)->orderByDesc('starts_at')->get() : collect();
        HiringInterviews::primeCalls($interviews);
        $people = $this->people(collect([$c->owner_id])->merge($notes->pluck('user_id'))->merge($files->pluck('uploaded_by'))->merge($activity->pluck('user_id'))->merge($interviews->pluck('interviewer_user_id')));

        return response()->json($this->present($c, $people, $this->categoryMap(), $this->counts([$c->id])) + [
            'notes' => $notes->map(fn ($n) => ['id' => (int) $n->id, 'body' => $n->body, 'user' => $people[(int) $n->user_id] ?? null, 'created_at' => $n->created_at])->values(),
            'files' => $files->map(fn ($f) => ['id' => (int) $f->id, 'kind' => $f->kind, 'name' => $f->name, 'mime' => $f->mime, 'size' => $f->size ? (int) $f->size : null, 'by' => $f->uploaded_by ? ($people[(int) $f->uploaded_by] ?? null) : null, 'by_candidate' => !$f->uploaded_by, 'created_at' => $f->created_at])->values(),
            'interviews' => $interviews->map(fn ($iv) => HiringInterviews::present($iv, $people, ['name' => $c->name]))->values(),
            'activity' => $activity->map(fn ($a) => ['id' => (int) $a->id, 'type' => $a->type, 'message' => $a->message, 'user' => $people[(int) $a->user_id] ?? null, 'created_at' => $a->created_at])->values(),
        ]);
    }

    /** PUT /api/hiring/candidates/{id} */
    public function update(Request $request, $id)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $data = $request->validate($this->rules(false));
        if (array_key_exists('email', $data) && $data['email']) {
            $data['email'] = mb_strtolower(trim($data['email']));
        }
        if (isset($data['email']) && !$request->boolean('allow_duplicate') && ($dup = $this->findDuplicate($data['email'], null, $c->id))) {
            return response()->json(['message' => $dup->name . ' already uses this email.', 'duplicate' => ['id' => (int) $dup->id, 'name' => $dup->name, 'stage' => $dup->stage]], 409);
        }
        $before = $c->only(array_keys($data));
        $c->update($data);
        $changed = array_keys(array_filter($data, fn ($v, $k) => (string) ($before[$k] ?? '') !== (string) ($v ?? ''), ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            $this->log($c->id, 'edited', 'Details updated: ' . implode(', ', array_map(fn ($k) => str_replace('_', ' ', $k), $changed)));
        }

        return response()->json($this->one($c->fresh()));
    }

    /**
     * POST /api/hiring/candidates/{id}/move  { stage, ordered_ids?, reason?, revisit_on?, offer_salary? }
     * ordered_ids = the ids of the destination column in the order shown, so a drag between two cards sticks.
     */
    public function move(Request $request, $id)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $data = $request->validate([
            'stage' => 'required|string',
            'ordered_ids' => 'nullable|array|max:2000',
            'ordered_ids.*' => 'integer',
            'reason' => 'nullable|string|max:300',
            'revisit_on' => 'nullable|date',
            'offer_salary' => 'nullable|string|max:60',
            'joining_date' => 'nullable|date',
        ]);
        if (!HiringStages::valid($data['stage'])) {
            return response()->json(['message' => 'Unknown column.'], 422);
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $from = $c->stage;
        $to = $data['stage'];

        DB::transaction(function () use ($c, $from, $to, $data) {
            $fields = [];
            if ($from !== $to) {
                $fields = ['stage' => $to, 'stage_changed_at' => now(), 'archived_at' => null];
                if ($from === 'rejected') {
                    $fields['reject_reason'] = null;
                }
                if ($from === 'talent_pool') {
                    $fields['revisit_on'] = null;
                }
                if ($to === 'rejected') {
                    $fields['reject_reason'] = $data['reason'] ?? null;
                    $fields['decision'] = 'reject';
                }
                if ($to === 'talent_pool') {
                    $fields['revisit_on'] = $data['revisit_on'] ?? null;
                    $fields['decision'] = 'hold';
                }
                if ($to === 'passed') {
                    $fields['decision'] = 'pass';
                }
                if ($to === 'offer_sent') {
                    $fields['offer_status'] = 'sent';
                    $fields['offer_sent_on'] = $c->offer_sent_on ?: now()->toDateString();
                    if (!empty($data['offer_salary'])) {
                        $fields['offer_salary'] = $data['offer_salary'];
                    }
                    if (!empty($data['joining_date'])) {
                        $fields['joining_date'] = $data['joining_date'];
                    }
                }
                if ($to === 'hired' && $c->offer_status === 'sent') {
                    $fields['offer_status'] = 'accepted';
                }
            }
            $order = $data['ordered_ids'] ?? null;
            if ($order) {
                $order = array_values(array_unique(array_map('intval', $order)));
                if (!in_array((int) $c->id, $order, true)) {
                    $order[] = (int) $c->id;
                }
                foreach ($order as $i => $cid) {
                    if ($cid === (int) $c->id) {
                        $fields['stage_order'] = $i;
                    } else {
                        HiringCandidate::where('id', $cid)->where('stage', $to)->update(['stage_order' => $i]);
                    }
                }
            } elseif ($from !== $to) {
                $fields['stage_order'] = HiringCandidate::topOrder($to);
            }
            if ($fields) {
                $c->update($fields);
            }
            if ($from !== $to) {
                $msg = 'Moved from "' . HiringStages::label($from) . '" to "' . HiringStages::label($to) . '"';
                if ($to === 'rejected' && !empty($data['reason'])) {
                    $msg .= ' - ' . $data['reason'];
                }
                $this->log($c->id, 'moved', $msg, ['from' => $from, 'to' => $to]);
            }
        });

        return response()->json($this->one($c->fresh()));
    }

    /** POST /api/hiring/candidates/{id}/archive  and  /restore */
    public function archive($id)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $c->update(['archived_at' => now()]);
        $this->log($c->id, 'archived', 'Archived');

        return response()->json($this->one($c->fresh()));
    }

    public function restore($id)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $c->update(['archived_at' => null]);
        $this->log($c->id, 'restored', 'Brought back from the archive');

        return response()->json($this->one($c->fresh()));
    }

    /** DELETE /api/hiring/candidates/{id} - admin/executive only, and only a soft delete. */
    public function destroy($id)
    {
        if ($r = $this->deny(true)) {
            return $r;
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $this->log($c->id, 'deleted', 'Deleted');
        // interviews still ahead are closed quietly (no emails): nobody is left to interview, and the interviewer is free again
        if (HiringInterviews::ready()) {
            $open = DB::table('hiring_interviews')->where('candidate_id', $c->id)->whereIn('status', ['scheduled', 'live'])->pluck('id');
            if ($open->isNotEmpty()) {
                DB::table('hiring_interviews')->whereIn('id', $open)->update(['status' => 'cancelled', 'cancel_reason' => 'The candidate was deleted', 'updated_at' => now()]);
                foreach ($open as $ivId) {
                    \App\Services\CalendarSync::interview((int) $ivId);
                }
            }
        }
        $c->delete();

        return response()->json(['ok' => true]);
    }

    /* ------------------------------------------------------------------ notes */

    public function addNote(Request $request, $id)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $data = $request->validate(['body' => 'required|string|max:5000']);
        $nid = DB::table('hiring_candidate_notes')->insertGetId(['candidate_id' => $c->id, 'user_id' => $this->me()->id, 'body' => trim($data['body']), 'created_at' => now(), 'updated_at' => now()]);
        $this->log($c->id, 'note', 'Added a note');

        return response()->json(['id' => $nid, 'body' => trim($data['body']), 'user' => $this->person($this->me()), 'created_at' => now()->toDateTimeString()], 201);
    }

    public function deleteNote($id, $noteId)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $n = DB::table('hiring_candidate_notes')->where('id', $noteId)->where('candidate_id', $id)->first();
        if (!$n) {
            return response()->json(['message' => 'Note not found.'], 404);
        }
        if ((int) $n->user_id !== (int) $this->me()->id && !HiringAccess::isLead($this->me())) {
            return response()->json(['message' => 'You can only remove your own notes.'], 403);
        }
        DB::table('hiring_candidate_notes')->where('id', $noteId)->delete();

        return response()->json(['ok' => true]);
    }

    /* ------------------------------------------------------------------ files */

    /** POST /api/hiring/candidates/{id}/files  (multipart: file, kind=cv|test|other) */
    public function uploadFile(Request $request, $id)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        $request->validate(['file' => 'required|file', 'kind' => 'nullable|in:cv,test,other']);
        $file = $request->file('file');
        $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $file->getClientOriginalName()) ?: 'file';
        $path = 'hiring/' . $c->id . '/' . uniqid() . '_' . $name;
        try {
            app(OneDriveService::class)->upload($path, file_get_contents($file->getRealPath()));
        } catch (\Throwable $e) {
            \Log::warning('Hiring file upload failed: ' . $e->getMessage());

            return response()->json(['message' => 'The file could not be saved right now. Please try again.'], 502);
        }
        $kind = $request->input('kind', 'other');
        $fid = DB::table('hiring_candidate_files')->insertGetId([
            'candidate_id' => $c->id, 'kind' => $kind, 'name' => mb_substr($file->getClientOriginalName(), 0, 250), 'path' => $path,
            'mime' => mb_substr((string) $file->getClientMimeType(), 0, 120), 'size' => (int) $file->getSize(),
            'uploaded_by' => $this->me()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($c->id, 'file', 'Added ' . ($kind === 'cv' ? 'a CV' : ($kind === 'test' ? 'a test task file' : 'a file')) . ': ' . $file->getClientOriginalName());

        return response()->json(['id' => $fid, 'kind' => $kind, 'name' => $file->getClientOriginalName(), 'mime' => $file->getClientMimeType(), 'size' => (int) $file->getSize(), 'by' => $this->person($this->me()), 'by_candidate' => false, 'created_at' => now()->toDateTimeString()], 201);
    }

    public function downloadFile($id, $fileId)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $f = DB::table('hiring_candidate_files')->where('id', $fileId)->where('candidate_id', $id)->first();
        if (!$f) {
            return response()->json(['message' => 'File not found.'], 404);
        }
        try {
            $contents = app(OneDriveService::class)->streamFile($f->path);
        } catch (\Throwable $e) {
            \Log::warning('Hiring file download failed: ' . $e->getMessage());

            return response()->json(['message' => 'The file could not be fetched right now. Please try again.'], 502);
        }

        return response($contents, 200, [
            'Content-Type' => $f->mime ?: 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . str_replace(['"', "\r", "\n"], '', $f->name) . '"; filename*=UTF-8\'\'' . rawurlencode($f->name),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function deleteFile($id, $fileId)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $f = DB::table('hiring_candidate_files')->where('id', $fileId)->where('candidate_id', $id)->first();
        if (!$f) {
            return response()->json(['message' => 'File not found.'], 404);
        }
        if ((int) $f->uploaded_by !== (int) $this->me()->id && !HiringAccess::isLead($this->me())) {
            return response()->json(['message' => 'You can only remove files you added.'], 403);
        }
        try {
            app(OneDriveService::class)->delete($f->path);
        } catch (\Throwable $e) {
            \Log::warning('Hiring file delete failed: ' . $e->getMessage());
        }
        DB::table('hiring_candidate_files')->where('id', $fileId)->delete();
        $this->log((int) $id, 'file', 'Removed a file: ' . $f->name);

        return response()->json(['ok' => true]);
    }

    /* ------------------------------------------------------------------ settings */

    /** PUT /api/hiring/settings  (admin / executive) */
    public function saveSettings(Request $request)
    {
        if ($r = $this->deny(true)) {
            return $r;
        }
        $data = $request->validate([
            'hr_team' => 'sometimes|array|max:50',
            'hr_team.*' => 'integer|exists:users,id',
            'notify_users' => 'sometimes|array|max:50',
            'notify_users.*' => 'integer|exists:users,id',
            'reminder_minutes' => 'sometimes|integer|min:5|max:1440',
            'default_tz' => 'sometimes|string|in:' . implode(',', array_keys(HiringInterviews::TIMEZONES)),
            'default_duration' => 'sometimes|integer|min:10|max:240',
        ]);
        foreach (['hr_team', 'notify_users', 'reminder_minutes', 'default_tz', 'default_duration'] as $k) {
            if (array_key_exists($k, $data)) {
                HiringSetup::put($k, $data[$k]);
            }
        }

        return $this->bootstrap();
    }

    /* ------------------------------------------------------------------ categories */

    public function saveCategory(Request $request, $id = null)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $data = $request->validate(['name' => 'required|string|max:120', 'active' => 'nullable|boolean']);
        $slug = \Illuminate\Support\Str::slug($data['name']) ?: 'category';
        if ($id) {
            $row = DB::table('hiring_categories')->where('id', $id)->first();
            if (!$row) {
                return response()->json(['message' => 'Category not found.'], 404);
            }
            DB::table('hiring_categories')->where('id', $id)->update(['name' => $data['name'], 'active' => array_key_exists('active', $data) ? (int) $data['active'] : $row->active, 'updated_at' => now()]);
        } else {
            $base = $slug;
            $n = 1;
            while (DB::table('hiring_categories')->where('slug', $slug)->exists()) {
                $slug = $base . '-' . (++$n);
            }
            $id = DB::table('hiring_categories')->insertGetId(['name' => $data['name'], 'slug' => $slug, 'active' => 1, 'sort_order' => (int) DB::table('hiring_categories')->max('sort_order') + 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(DB::table('hiring_categories')->where('id', $id)->first(['id', 'name', 'slug', 'active']));
    }

    /* ------------------------------------------------------------------ question bank + criteria */

    /** GET /api/hiring/questions?category_id= - includes the questions asked for every job. */
    public function questions(Request $request)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $q = DB::table('hiring_questions')->orderBy('sort_order')->orderBy('id');
        if ($request->filled('category_id')) {
            $cid = (int) $request->query('category_id');
            $q->where(fn ($w) => $w->where('category_id', $cid)->orWhereNull('category_id'));
        }

        return response()->json(['questions' => $q->get()->map(fn ($x) => [
            'id' => (int) $x->id, 'category_id' => $x->category_id ? (int) $x->category_id : null, 'topic' => $x->topic,
            'question' => $x->question, 'answer' => $x->answer, 'level' => $x->level, 'active' => (bool) $x->active,
        ])->values()]);
    }

    public function saveQuestion(Request $request, $id = null)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $data = $request->validate([
            'category_id' => 'nullable|integer|exists:hiring_categories,id',
            'topic' => 'nullable|string|max:80',
            'question' => 'required|string|max:2000',
            'answer' => 'nullable|string|max:4000',
            'level' => 'nullable|in:' . implode(',', self::LEVELS),
            'active' => 'nullable|boolean',
        ]);
        $row = ['category_id' => $data['category_id'] ?? null, 'topic' => $data['topic'] ?? null, 'question' => trim($data['question']), 'answer' => $data['answer'] ?? null, 'level' => $data['level'] ?? 'basic', 'updated_at' => now()];
        if (array_key_exists('active', $data)) {
            $row['active'] = (int) $data['active'];
        }
        if ($id) {
            if (!DB::table('hiring_questions')->where('id', $id)->exists()) {
                return response()->json(['message' => 'Question not found.'], 404);
            }
            DB::table('hiring_questions')->where('id', $id)->update($row);
        } else {
            $id = DB::table('hiring_questions')->insertGetId($row + ['active' => 1, 'sort_order' => (int) DB::table('hiring_questions')->max('sort_order') + 1, 'created_by' => $this->me()->id, 'created_at' => now()]);
        }

        return response()->json(['id' => (int) $id]);
    }

    public function deleteQuestion($id)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        DB::table('hiring_questions')->where('id', $id)->delete();

        return response()->json(['ok' => true]);
    }

    public function criteria(Request $request)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $q = DB::table('hiring_criteria')->orderBy('sort_order')->orderBy('id');
        if ($request->filled('category_id')) {
            $cid = (int) $request->query('category_id');
            $q->where(fn ($w) => $w->where('category_id', $cid)->orWhereNull('category_id'));
        }

        return response()->json(['criteria' => $q->get()->map(fn ($x) => [
            'id' => (int) $x->id, 'category_id' => $x->category_id ? (int) $x->category_id : null, 'name' => $x->name,
            'hint' => $x->hint, 'weight' => (int) $x->weight, 'active' => (bool) $x->active,
        ])->values()]);
    }

    public function saveCriterion(Request $request, $id = null)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $data = $request->validate([
            'category_id' => 'nullable|integer|exists:hiring_categories,id',
            'name' => 'required|string|max:80',
            'hint' => 'nullable|string|max:200',
            'weight' => 'nullable|integer|min:1|max:5',
            'active' => 'nullable|boolean',
        ]);
        $row = ['category_id' => $data['category_id'] ?? null, 'name' => trim($data['name']), 'hint' => $data['hint'] ?? null, 'weight' => $data['weight'] ?? 1, 'updated_at' => now()];
        if (array_key_exists('active', $data)) {
            $row['active'] = (int) $data['active'];
        }
        if ($id) {
            if (!DB::table('hiring_criteria')->where('id', $id)->exists()) {
                return response()->json(['message' => 'Criterion not found.'], 404);
            }
            DB::table('hiring_criteria')->where('id', $id)->update($row);
        } else {
            $id = DB::table('hiring_criteria')->insertGetId($row + ['active' => 1, 'sort_order' => (int) DB::table('hiring_criteria')->max('sort_order') + 1, 'created_at' => now()]);
        }

        return response()->json(['id' => (int) $id]);
    }
}
