<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\HrFollowup;
use App\Models\User;
use App\Services\HrAttention;
use App\Services\HrAttentionAi;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * "People who need attention" for the HR team (and admins).
 *
 *  GET  /api/hr-attention              the flagged people for a date range, worst first (+ overview, rules)
 *  GET  /api/hr-attention/{id}         one person in depth (daily bars, who rated what, leaves, manual entries)
 *  POST /api/hr-attention/{id}/followup  log "contacted" / a note / snooze
 *  POST /api/hr-attention/{id}/ai      optional AI summary of one person (your own model server)
 *  POST /api/hr-attention/ai-overview  optional AI paragraph for the whole list
 *
 * Read-only apart from the follow-up log. Only admins and the HR Team can open it; everyone else gets a 403 from here, so
 * hiding the menu item is never the only protection.
 */
class HrAttentionController extends Controller
{
    private function allowed($user): bool
    {
        if (!$user) {
            return false;
        }
        if (in_array((int) $user->user_role, [1, 2], true)) {
            return true;
        }

        return strtolower(trim((string) $user->employee_team)) === 'hr team';
    }

    private function deny()
    {
        return response()->json(['message' => 'The People Watch page is only available to the HR team and admins.'], 403);
    }

    private function range(Request $r): array
    {
        return HrAttention::resolveRange($r->query('range', $r->input('range')), $r->query('from', $r->input('from')), $r->query('to', $r->input('to')));
    }

    private function followupsReady(): bool
    {
        try {
            return Schema::hasTable('hr_followups');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Adds what HR already did (fresh on every request, never cached). */
    private function overlay(array $items): array
    {
        if (!$this->followupsReady() || !$items) {
            foreach ($items as &$i) {
                $i['followup'] = null;
            }

            return $items;
        }
        $rows = HrFollowup::with('author:id,name')->whereIn('user_id', array_column($items, 'id'))->orderByDesc('id')->get()->groupBy('user_id');
        $today = Carbon::today();
        foreach ($items as &$i) {
            $list = $rows->get($i['id'], collect());
            $contacted = $list->firstWhere('kind', 'contacted');
            $note = $list->firstWhere('kind', 'note');
            $snooze = $list->first(fn ($f) => $f->kind === 'snooze' && $f->snooze_until && $f->snooze_until->gte($today));
            $i['followup'] = $list->isEmpty() ? null : [
                'contacted_at' => $contacted?->created_at?->toIso8601String(),
                'contacted_by' => $contacted?->author?->name,
                'contacted_note' => $contacted?->note,
                'note' => $note?->note,
                'note_by' => $note?->author?->name,
                'note_at' => $note?->created_at?->toIso8601String(),
                'snoozed_until' => $snooze?->snooze_until?->toDateString(),
                'count' => $list->count(),
            ];
        }

        return $items;
    }

    public function index(Request $request)
    {
        if (!$this->allowed(Auth::user())) {
            return $this->deny();
        }
        try {
            [$from, $to, $label, $key] = $this->range($request);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $data = app(HrAttention::class)->overview($from, $to, $request->boolean('fresh'));
        $items = $this->overlay($data['items']);
        $manual = $this->overlay($data['manual'] ?? []);

        $by = [];
        foreach ($items as $i) {
            foreach ($i['signals'] as $s) {
                $by[$s['key']] = ($by[$s['key']] ?? 0) + 1;
            }
        }
        $levels = array_count_values(array_column($items, 'level'));
        $todayStr = Carbon::today()->toDateString();

        return response()->json([
            'range' => $data['range'] + ['key' => $key, 'label' => $label],
            'generated_at' => $data['generated_at'],
            'cached' => $data['cached'],
            'people' => $data['people'],
            'healthy' => $data['healthy'],
            'totals' => [
                'flagged' => count($items),
                'talk' => ($levels['high'] ?? 0) + ($levels['medium'] ?? 0),   // may need a conversation
                'watch' => $levels['low'] ?? 0,                                // worth keeping an eye on
                'high' => $levels['high'] ?? 0,
                'medium' => $levels['medium'] ?? 0,
                'low' => $levels['low'] ?? 0,
                'by_signal' => $by,
                'manual' => count($manual),
                'snoozed' => count(array_filter($items, fn ($i) => !empty($i['followup']['snoozed_until']) && $i['followup']['snoozed_until'] >= $todayStr)),
                'contacted' => count(array_filter($items, fn ($i) => !empty($i['followup']['contacted_at']))),
            ],
            'overview' => $data['overview'],
            'items' => $items,
            'manual' => $manual,
            'rules' => $data['rules'],
            'signals' => collect(HrAttention::SIGNALS)->map(fn ($s, $k) => ['key' => $k, 'label' => $s['label'], 'icon' => $s['icon']])->values(),
            'ai' => ['available' => HrAttentionAi::available()],
            'supports' => ['followups' => $this->followupsReady()],
        ]);
    }

    public function show(Request $request, int $id)
    {
        if (!$this->allowed(Auth::user())) {
            return $this->deny();
        }
        try {
            [$from, $to] = $this->range($request);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $detail = app(HrAttention::class)->detail($id, $from, $to);
        if (!$detail) {
            return response()->json(['message' => 'Person not found.'], 404);
        }
        $history = [];
        if ($this->followupsReady()) {
            $history = HrFollowup::with('author:id,name')->where('user_id', $id)->orderByDesc('id')->limit(20)->get()->map(fn ($f) => [
                'kind' => $f->kind, 'note' => $f->note, 'by' => $f->author?->name, 'at' => $f->created_at?->toIso8601String(),
                'snooze_until' => $f->snooze_until?->toDateString(),
            ])->all();
        }

        return response()->json($detail + ['history' => $history]);
    }

    public function followup(Request $request, int $id)
    {
        $me = Auth::user();
        if (!$this->allowed($me)) {
            return $this->deny();
        }
        if (!$this->followupsReady()) {
            return response()->json(['message' => 'Follow-ups need a database update first (System settings -> Update database).'], 409);
        }
        $data = $request->validate([
            'kind' => 'required|in:contacted,note,snooze',
            'note' => 'nullable|string|max:1000',
            'days' => 'nullable|integer|min:1|max:60',
        ]);
        if (!User::where('user_role', 3)->whereNull('deleted_at')->whereKey($id)->exists()) {
            return response()->json(['message' => 'Person not found.'], 404);
        }
        if ($data['kind'] === 'note' && trim((string) ($data['note'] ?? '')) === '') {
            return response()->json(['message' => 'Write the note first.'], 422);
        }
        $row = HrFollowup::create([
            'user_id' => $id,
            'author_id' => $me->id,
            'kind' => $data['kind'],
            'note' => ($data['note'] ?? null) !== null ? trim($data['note']) : null,
            'snooze_until' => $data['kind'] === 'snooze' ? Carbon::today()->addDays((int) ($data['days'] ?? 7))->toDateString() : null,
            'created_at' => Carbon::now(),
        ]);

        return response()->json(['message' => 'Saved.', 'id' => $row->id]);
    }

    /** Put a snoozed person back (cancels every active snooze). */
    public function unsnooze(int $id)
    {
        if (!$this->allowed(Auth::user())) {
            return $this->deny();
        }
        if (!$this->followupsReady()) {
            return response()->json(['message' => 'Follow-ups need a database update first.'], 409);
        }
        HrFollowup::where('user_id', $id)->where('kind', 'snooze')->whereDate('snooze_until', '>=', Carbon::today()->toDateString())
            ->update(['snooze_until' => Carbon::yesterday()->toDateString()]);

        return response()->json(['message' => 'Back on the list.']);
    }

    public function ai(Request $request, int $id)
    {
        if (!$this->allowed(Auth::user())) {
            return $this->deny();
        }
        if (!HrAttentionAi::available()) {
            return response()->json(['available' => false, 'message' => 'The AI helper is not switched on.']);
        }
        try {
            [$from, $to] = $this->range($request);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $svc = app(HrAttention::class);
        $item = collect($svc->overview($from, $to)['items'])->firstWhere('id', $id);
        if (!$item) {
            return response()->json(['message' => 'This person is not on the list for this range.'], 404);
        }
        $facts = HrAttention::aiFacts($item, $svc->detail($id, $from, $to));
        $key = 'hr_attention_ai:' . $id . ':' . md5(json_encode($facts));
        $text = Cache::remember($key, 6 * 3600, fn () => HrAttentionAi::summarise($facts));
        if ($text === null) {
            Cache::forget($key);

            return response()->json(['available' => true, 'text' => null, 'message' => 'The AI helper did not answer in time. The built-in summary above still applies.']);
        }

        return response()->json(['available' => true, 'text' => $text]);
    }

    public function aiOverview(Request $request)
    {
        if (!$this->allowed(Auth::user())) {
            return $this->deny();
        }
        if (!HrAttentionAi::available()) {
            return response()->json(['available' => false, 'message' => 'The AI helper is not switched on.']);
        }
        try {
            [$from, $to] = $this->range($request);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $data = app(HrAttention::class)->overview($from, $to);
        $facts = [
            'period' => $from->toDateString() . ' to ' . $to->toDateString(),
            'people_checked' => $data['people'],
            'flagged' => count($data['items']),
            'high_priority' => count(array_filter($data['items'], fn ($i) => $i['level'] === 'high')),
            'most_common_issues' => $data['overview']['top'] ?? [],
            'teams_with_most_flagged' => $data['overview']['teams'] ?? [],
        ];
        $key = 'hr_attention_ai_team:' . md5(json_encode($facts));
        $text = Cache::remember($key, 6 * 3600, fn () => HrAttentionAi::summarise($facts, true));
        if ($text === null) {
            Cache::forget($key);

            return response()->json(['available' => true, 'text' => null, 'message' => 'The AI helper did not answer in time.']);
        }

        return response()->json(['available' => true, 'text' => $text]);
    }
}
