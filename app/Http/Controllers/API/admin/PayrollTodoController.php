<?php

namespace App\Http\Controllers\API\admin;

use App\Http\Controllers\Controller;
use App\Models\PayrollTodo;
use App\Models\User;
use App\Support\PayrollSchema;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Payroll to-do notes: a checklist for every payroll month, with who completed each item and when.
 *
 * Registered under both /api/admin/* and /api/employee/* (executive group) like every payroll route, so anyone who can
 * open payroll can use it, and nobody else can. Everything answers "not set up yet" until the `payroll_todos`
 * database update is applied (System settings -> Update database), so this code can be uploaded first.
 *
 * Deleting is a soft delete with an undo (`restore`). Moving and copying work on whole months, so the screen can offer
 * "carry unfinished items forward" and "start from last month's list".
 */
class PayrollTodoController extends Controller
{
    private function ready(): bool
    {
        return PayrollSchema::table('payroll_todos');
    }

    private function notReady()
    {
        return response()->json([
            'message' => 'Notes need the latest database update (System settings → Update database).',
        ], 409);
    }

    /** First day of the month for any date-ish input (this month when empty or unreadable). */
    private function monthStart($value): Carbon
    {
        try {
            return $value ? Carbon::parse($value)->startOfMonth() : Carbon::today()->startOfMonth();
        } catch (\Throwable $e) {
            return Carbon::today()->startOfMonth();
        }
    }

    /** One item as the screen reads it, with the names of the people involved. */
    private function present(PayrollTodo $t, $users): array
    {
        $who = function ($id) use ($users) {
            if (!$id) {
                return null;
            }
            $u = $users->get($id);

            return ['id' => (int) $id, 'name' => $u->name ?? 'Former user', 'profile_pic' => $u->profile_pic ?? null];
        };

        return [
            'id'         => (int) $t->id,
            'month'      => $t->month ? $t->month->toDateString() : null,
            'title'      => $t->title,
            'details'    => $t->details,
            'is_done'    => (bool) $t->is_done,
            'important'  => (bool) $t->important,
            'due_on'     => $t->due_on ? $t->due_on->toDateString() : null,
            'position'   => (int) $t->position,
            'done_by'    => $t->is_done ? $who($t->done_by) : null,
            'done_at'    => $t->is_done && $t->done_at ? $t->done_at->toIso8601String() : null,
            'created_by' => $who($t->created_by),
            'created_at' => $t->created_at ? $t->created_at->toIso8601String() : null,
            'updated_by' => $who($t->updated_by),
            'updated_at' => $t->updated_at ? $t->updated_at->toIso8601String() : null,
        ];
    }

    private function usersFor($items)
    {
        $ids = collect($items)->flatMap(fn ($t) => [$t->done_by, $t->created_by, $t->updated_by])->filter()->unique()->values()->all();

        return $ids
            ? User::withTrashed()->whereIn('id', $ids)->get(['id', 'name', 'profile_pic'])->keyBy('id')
            : collect();
    }

    private function presentMany($items): array
    {
        $users = $this->usersFor($items);

        return collect($items)->map(fn ($t) => $this->present($t, $users))->values()->all();
    }

    /** Open / done counts for every month that has notes, so the month strip can show where work is waiting. */
    private function overview(): array
    {
        return PayrollTodo::query()
            ->selectRaw('month, SUM(CASE WHEN is_done = 0 THEN 1 ELSE 0 END) AS open_count, SUM(CASE WHEN is_done = 1 THEN 1 ELSE 0 END) AS done_count')
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->map(fn ($r) => [
                'month' => Carbon::parse($r->month)->toDateString(),
                'open'  => (int) $r->open_count,
                'done'  => (int) $r->done_count,
            ])
            ->values()
            ->all();
    }

    /** GET /payroll-todos?month=YYYY-MM-01 - the month's checklist plus the per-month overview. */
    public function index(Request $request)
    {
        if (!$this->ready()) {
            return response()->json(['supported' => false, 'message' => 'Notes need the latest database update (System settings → Update database).', 'data' => [], 'overview' => []]);
        }

        $month = $this->monthStart($request->input('month'));
        $items = PayrollTodo::where('month', $month->toDateString())->orderBy('position')->orderBy('id')->get();

        return response()->json([
            'supported' => true,
            'month'     => $month->toDateString(),
            'data'      => $this->presentMany($items),
            'overview'  => $this->overview(),
        ]);
    }

    /** POST /payroll-todos */
    public function store(Request $request)
    {
        if (!$this->ready()) {
            return $this->notReady();
        }
        $data = $request->validate([
            'month'     => 'required|date',
            'title'     => 'required|string|max:300',
            'details'   => 'nullable|string|max:5000',
            'due_on'    => 'nullable|date',
            'important' => 'nullable|boolean',
        ]);

        $month = $this->monthStart($data['month']);
        $title = trim($data['title']);
        if ($title === '') {
            return response()->json(['message' => 'Write something for the note first.'], 422);
        }

        $todo = DB::transaction(function () use ($data, $month, $title) {
            $next = (int) PayrollTodo::where('month', $month->toDateString())->max('position') + 1;

            return PayrollTodo::create([
                'month'      => $month->toDateString(),
                'title'      => $title,
                'details'    => isset($data['details']) ? trim((string) $data['details']) ?: null : null,
                'due_on'     => $data['due_on'] ?? null,
                'important'  => (bool) ($data['important'] ?? false),
                'position'   => $next,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);
        });

        return response()->json(['data' => $this->presentMany([$todo->fresh()])[0]]);
    }

    /** PUT /payroll-todos/{id} - edit the text, details, due day or importance. */
    public function update(Request $request, $id)
    {
        if (!$this->ready()) {
            return $this->notReady();
        }
        $todo = PayrollTodo::findOrFail($id);
        $data = $request->validate([
            'title'     => 'sometimes|required|string|max:300',
            'details'   => 'sometimes|nullable|string|max:5000',
            'due_on'    => 'sometimes|nullable|date',
            'important' => 'sometimes|boolean',
        ]);

        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '') {
                return response()->json(['message' => 'A note cannot be empty.'], 422);
            }
            $todo->title = $title;
        }
        if (array_key_exists('details', $data)) {
            $todo->details = trim((string) $data['details']) ?: null;
        }
        if (array_key_exists('due_on', $data)) {
            $todo->due_on = $data['due_on'];
        }
        if (array_key_exists('important', $data)) {
            $todo->important = (bool) $data['important'];
        }
        $todo->updated_by = Auth::id();
        $todo->save();

        return response()->json(['data' => $this->presentMany([$todo->fresh()])[0]]);
    }

    /** POST /payroll-todos/{id}/toggle {done: bool} - tick it off (records who and when) or reopen it. */
    public function toggle(Request $request, $id)
    {
        if (!$this->ready()) {
            return $this->notReady();
        }
        $todo = PayrollTodo::findOrFail($id);
        $data = $request->validate(['done' => 'required|boolean']);

        if ((bool) $data['done']) {
            if (!$todo->is_done) {
                $todo->is_done = true;
                $todo->done_by = Auth::id();
                $todo->done_at = now();
            }
        } else {
            $todo->is_done = false;
            $todo->done_by = null;
            $todo->done_at = null;
        }
        $todo->updated_by = Auth::id();
        $todo->save();

        return response()->json(['data' => $this->presentMany([$todo->fresh()])[0]]);
    }

    /** DELETE /payroll-todos/{id} - soft delete; the screen offers "Undo". */
    public function destroy($id)
    {
        if (!$this->ready()) {
            return $this->notReady();
        }
        $todo = PayrollTodo::findOrFail($id);
        $todo->deleted_by = Auth::id();
        $todo->save();
        $todo->delete();

        return response()->json(['message' => 'Note deleted.', 'id' => (int) $todo->id]);
    }

    /** POST /payroll-todos/{id}/restore - undo a deletion. */
    public function restore($id)
    {
        if (!$this->ready()) {
            return $this->notReady();
        }
        $todo = PayrollTodo::onlyTrashed()->findOrFail($id);
        $todo->restore();
        $todo->deleted_by = null;
        $todo->save();

        return response()->json(['data' => $this->presentMany([$todo->fresh()])[0]]);
    }

    /** POST /payroll-todos/reorder {month, ids:[...]} - the order the person dragged the items into. */
    public function reorder(Request $request)
    {
        if (!$this->ready()) {
            return $this->notReady();
        }
        $data = $request->validate([
            'month' => 'required|date',
            'ids'   => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
        ]);
        $month = $this->monthStart($data['month'])->toDateString();
        $ids = array_values(array_unique(array_map('intval', $data['ids'])));

        DB::transaction(function () use ($ids, $month) {
            // only this month's own items can be re-ordered, and everything not listed keeps its place after them
            $mine = PayrollTodo::where('month', $month)->whereIn('id', $ids)->pluck('id')->all();
            $pos = 0;
            foreach ($ids as $id) {
                if (in_array($id, $mine, true)) {
                    PayrollTodo::where('id', $id)->update(['position' => ++$pos]);
                }
            }
            $rest = PayrollTodo::where('month', $month)->whereNotIn('id', $ids)->orderBy('position')->orderBy('id')->pluck('id');
            foreach ($rest as $id) {
                PayrollTodo::where('id', $id)->update(['position' => ++$pos]);
            }
        });

        return response()->json(['ok' => true]);
    }

    /** POST /payroll-todos/move {ids:[...], month} - carry items to another month (e.g. unfinished ones forward). */
    public function move(Request $request)
    {
        if (!$this->ready()) {
            return $this->notReady();
        }
        $data = $request->validate([
            'ids'   => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
            'month' => 'required|date',
        ]);
        $to = $this->monthStart($data['month'])->toDateString();

        $moved = DB::transaction(function () use ($data, $to) {
            $next = (int) PayrollTodo::where('month', $to)->max('position');
            $items = PayrollTodo::whereIn('id', $data['ids'])->orderBy('position')->orderBy('id')->get();
            foreach ($items as $t) {
                if ($t->month && $t->month->toDateString() === $to) {
                    continue;
                }
                $t->month = $to;
                $t->position = ++$next;
                $t->updated_by = Auth::id();
                $t->save();
            }

            return $items;
        });

        return response()->json(['moved' => $moved->count(), 'ids' => $moved->pluck('id')->all()]);
    }

    /**
     * POST /payroll-todos/copy {from, to} - start a month from another month's list. Every item is copied as NOT done;
     * items whose text already exists in the target month are skipped, so pressing it twice never duplicates.
     */
    public function copy(Request $request)
    {
        if (!$this->ready()) {
            return $this->notReady();
        }
        $data = $request->validate(['from' => 'required|date', 'to' => 'required|date']);
        $from = $this->monthStart($data['from'])->toDateString();
        $to = $this->monthStart($data['to'])->toDateString();
        if ($from === $to) {
            return response()->json(['message' => 'Pick a different month to copy from.'], 422);
        }

        $count = DB::transaction(function () use ($from, $to) {
            $have = PayrollTodo::where('month', $to)->pluck('title')->map(fn ($v) => mb_strtolower(trim($v)))->flip();
            $next = (int) PayrollTodo::where('month', $to)->max('position');
            $n = 0;
            foreach (PayrollTodo::where('month', $from)->orderBy('position')->orderBy('id')->get() as $t) {
                if ($have->has(mb_strtolower(trim($t->title)))) {
                    continue;
                }
                PayrollTodo::create([
                    'month'      => $to,
                    'title'      => $t->title,
                    'details'    => $t->details,
                    'important'  => $t->important,
                    'position'   => ++$next,
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);
                $n++;
            }

            return $n;
        });

        return response()->json(['copied' => $count]);
    }
}
