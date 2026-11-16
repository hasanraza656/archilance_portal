<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ChatCore;
use App\Services\ChatStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * The extras the web portal adds to the two older message lists, the job (project) chat and the task comments:
 * emoji reactions, and signed links to each message's files so the portal can show pictures, page through PDFs and
 * play videos (with drawing on top). It only ADDS: the old list / send / edit / delete endpoints, and the Android app,
 * are untouched, and nothing here changes a message.
 *
 * Who may see what is the same rule the old screens use: staff see both threads; a customer (or their team member)
 * only the thread shared with them (allowed_customer = 1) of their own projects.
 */
class ThreadController extends Controller
{
    /** kind => [messages table, attachments table, attachment -> message column, message -> project path] */
    private const KINDS = [
        'project_chat' => ['project_chats', 'project_chat_attachments', 'chat_id'],
        'task_comment' => ['task_comments', 'task_comment_attachments', 'comment_id'],
    ];

    private function kindOrFail(string $kind): array
    {
        abort_unless(isset(self::KINDS[$kind]), 404);

        return self::KINDS[$kind];
    }

    private function reactionsReady(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('thread_reactions');
    }

    /** The messages among $ids that exist, with their project's customer and visibility flag. */
    private function rows(string $kind, array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return collect();
        }

        if ($kind === 'project_chat') {
            return DB::table('project_chats as m')->join('projects as p', 'p.id', '=', 'm.project_id')
                ->whereIn('m.id', $ids)
                ->get(['m.id', 'm.sender_id', 'm.allowed_customer', 'p.customer_id']);
        }

        return DB::table('task_comments as m')->join('project_tasks as t', 't.id', '=', 'm.task_id')->join('projects as p', 'p.id', '=', 't.project_id')
            ->whereIn('m.id', $ids)
            ->get(['m.id', 'm.sender_id', 'm.allowed_customer', 'p.customer_id']);
    }

    /** Keep only the rows this person may see. */
    private function visible(User $me, Collection $rows): Collection
    {
        if (ChatCore::isStaff($me)) {
            return $rows;
        }
        if (!ChatCore::isCustomerSide($me)) {
            return collect();
        }
        $customerIds = ChatCore::customerIdsOf($me);

        return $rows->filter(fn ($r) => (int) $r->allowed_customer === 1 && in_array((int) $r->customer_id, $customerIds, true))->values();
    }

    private function signed(string $kind, int $attachmentId, string $variant): string
    {
        return URL::temporarySignedRoute('thread.file', now()->addHours(12), ['kind' => $kind, 'att' => $attachmentId, 'v' => $variant], absolute: false);
    }

    /** GET /api/thread/extras?kind=&ids[]= - reactions and file links for the messages on screen. */
    public function extras(Request $request)
    {
        $data = $request->validate(['kind' => 'required|string', 'ids' => 'required|array|max:300', 'ids.*' => 'integer']);
        [, $attTable, $attCol] = $this->kindOrFail($data['kind']);
        $me = Auth::user();

        $ids = $this->visible($me, $this->rows($data['kind'], $data['ids']))->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (!$ids) {
            return response()->json(['reactions' => (object) [], 'files' => (object) []]);
        }

        $reactions = [];
        if ($this->reactionsReady()) {
            foreach (DB::table('thread_reactions')->where('kind', $data['kind'])->whereIn('message_id', $ids)->orderBy('id')->get(['message_id', 'user_id', 'reaction']) as $r) {
                $reactions[(int) $r->message_id][] = ['user_id' => (int) $r->user_id, 'reaction' => $r->reaction];
            }
        }

        $files = [];
        foreach (DB::table($attTable)->whereIn($attCol, $ids)->get(['id', 'file_type', 'file_name']) as $a) {
            $files[(int) $a->id] = [
                'url' => $this->signed($data['kind'], (int) $a->id, 'full'),
                'thumb_url' => $this->signed($data['kind'], (int) $a->id, 'thumb'),
                'stream_url' => $this->signed($data['kind'], (int) $a->id, 'stream'),
            ];
        }

        return response()->json(['reactions' => (object) $reactions, 'files' => (object) $files]);
    }

    /** POST /api/thread/reaction {kind, id, reaction} - one reaction per person per message; the same again (or empty) removes it. */
    public function react(Request $request)
    {
        $data = $request->validate(['kind' => 'required|string', 'id' => 'required|integer', 'reaction' => 'nullable|string|max:16']);
        $this->kindOrFail($data['kind']);
        if (!$this->reactionsReady()) {
            return response()->json(['message' => 'Reactions need a database update (System settings -> Update database).'], 503);
        }
        $me = Auth::user();
        if ($this->visible($me, $this->rows($data['kind'], [$data['id']]))->isEmpty()) {
            return response()->json(['message' => 'Message not found.'], 404);
        }

        $existing = DB::table('thread_reactions')->where('kind', $data['kind'])->where('message_id', $data['id'])->where('user_id', $me->id)->first();
        $emoji = trim((string) ($data['reaction'] ?? ''));
        if ($existing && ($emoji === '' || $existing->reaction === $emoji)) {
            DB::table('thread_reactions')->where('id', $existing->id)->delete();
        } elseif ($emoji !== '') {
            if ($existing) {
                DB::table('thread_reactions')->where('id', $existing->id)->update(['reaction' => $emoji, 'updated_at' => now()]);
            } else {
                DB::table('thread_reactions')->insert(['kind' => $data['kind'], 'message_id' => $data['id'], 'user_id' => $me->id, 'reaction' => $emoji, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return response()->json(['reactions' => DB::table('thread_reactions')->where('kind', $data['kind'])->where('message_id', $data['id'])->orderBy('id')->get(['user_id', 'reaction'])->map(fn ($r) => ['user_id' => (int) $r->user_id, 'reaction' => $r->reaction])->all()]);
    }

    /* ------------------------------ a whole conversation (project / task) ------------------------------ */

    /** The project (and its customer) a conversation belongs to: kind project_chat -> id is the project, task_comment -> the task. */
    private function contextProject(string $kind, int $id): ?object
    {
        if ($kind === 'project_chat') {
            return DB::table('projects')->where('id', $id)->whereNull('deleted_at')->first(['id', 'customer_id', 'project_name']);
        }

        return DB::table('project_tasks as t')->join('projects as p', 'p.id', '=', 't.project_id')->where('t.id', $id)->whereNull('t.deleted_at')->whereNull('p.deleted_at')
            ->first(['p.id', 'p.customer_id', 'p.project_name']);
    }

    /** May this person open this conversation at all, and which of its two threads (0 internal, 1 shared)? Empty = none. */
    private function scopesFor(User $me, ?object $project): array
    {
        if (!$project) {
            return [];
        }
        if (ChatCore::isStaff($me)) {
            return [0, 1];
        }

        return ChatCore::isCustomerSide($me) && in_array((int) $project->customer_id, ChatCore::customerIdsOf($me), true) ? [1] : [];
    }

    /** GET /api/thread/unread?kind=&id= - how many messages from other people are waiting in each of the two threads. */
    public function unread(Request $request)
    {
        $data = $request->validate(['kind' => 'required|string', 'id' => 'required|integer']);
        [$table] = $this->kindOrFail($data['kind']);
        $me = Auth::user();
        $scopes = $this->scopesFor($me, $this->contextProject($data['kind'], (int) $data['id']));
        $col = $data['kind'] === 'project_chat' ? 'project_id' : 'task_id';
        $out = ['internal' => 0, 'client' => 0];
        if (!Schema::hasTable('thread_reads')) {
            return response()->json($out); // a badge that could never be cleared is worse than none
        }
        $reads = DB::table('thread_reads')->where('user_id', $me->id)->where('kind', $data['kind'])->where('context_id', $data['id'])->pluck('last_read_id', 'scope');

        foreach ($scopes as $scope) {
            $q = DB::table($table)->where($col, $data['id'])->where('allowed_customer', $scope)->where('sender_id', '!=', $me->id);
            if ($reads->has($scope)) {
                $q->where('id', '>', (int) $reads[$scope]);
            } else {
                $q->where('created_at', '>=', now()->subDays(14)); // never read it: only recent messages count as news
            }
            $out[$scope === 1 ? 'client' : 'internal'] = min(99, (int) $q->count());
        }

        return response()->json($out);
    }

    /** POST /api/thread/read {kind, id, scope, last_id} - "I have read this thread up to this message". */
    public function markRead(Request $request)
    {
        $data = $request->validate(['kind' => 'required|string', 'id' => 'required|integer', 'scope' => 'required|in:0,1', 'last_id' => 'required|integer|min:0']);
        $this->kindOrFail($data['kind']);
        $me = Auth::user();
        if (!Schema::hasTable('thread_reads') || !in_array((int) $data['scope'], $this->scopesFor($me, $this->contextProject($data['kind'], (int) $data['id'])), true)) {
            return response()->json(['ok' => false]);
        }
        $row = DB::table('thread_reads')->where('user_id', $me->id)->where('kind', $data['kind'])->where('context_id', $data['id'])->where('scope', $data['scope'])->first();
        if ($row) {
            if ((int) $data['last_id'] > (int) $row->last_read_id) {
                DB::table('thread_reads')->where('id', $row->id)->update(['last_read_id' => $data['last_id'], 'updated_at' => now()]);
            }
        } else {
            DB::table('thread_reads')->insert(['user_id' => $me->id, 'kind' => $data['kind'], 'context_id' => $data['id'], 'scope' => $data['scope'], 'last_read_id' => $data['last_id'], 'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }

    /** GET /api/thread/people?kind=&id=&scope=internal|client - the people around this conversation (for the side panel and @mentions). */
    public function people(Request $request)
    {
        $data = $request->validate(['kind' => 'required|string', 'id' => 'required|integer', 'scope' => 'nullable|in:internal,client']);
        $this->kindOrFail($data['kind']);
        $me = Auth::user();
        $project = $this->contextProject($data['kind'], (int) $data['id']);
        $scope = ($data['scope'] ?? 'internal') === 'client' ? 1 : 0;
        if (!in_array($scope, $this->scopesFor($me, $project), true)) {
            return response()->json(['people' => []]);
        }

        // The employees on the job (or on the task), then - in the shared thread - the customer and their approved team.
        $staff = $data['kind'] === 'task_comment'
            ? DB::table('task_assignees')->where('task_id', $data['id'])->pluck('employee_id')
            : DB::table('project_assignees')->where('project_id', $project->id)->pluck('employee_id');
        $ids = collect($staff)->map(fn ($v) => (int) $v)->all();
        if ($scope === 1 && $project->customer_id) {
            $ids = array_merge($ids, [(int) $project->customer_id], DB::table('customer_teams')->where('customer_id', $project->customer_id)->where('status', 'Approved')->pluck('team_user_id')->map(fn ($v) => (int) $v)->all());
        }
        $ids = array_values(array_unique(array_filter($ids)));
        $presence = $ids && Schema::hasTable('chat_presence') ? DB::table('chat_presence')->whereIn('user_id', $ids)->pluck('last_seen_at', 'user_id') : collect();

        $people = $ids ? User::whereIn('id', $ids)->get(['id', 'name', 'profile_pic', 'user_role', 'employee_type', 'employee_team'])->map(function ($u) use ($presence, $me) {
            $seen = $presence[$u->id] ?? null;
            $role = (int) $u->user_role === 4 ? 'Customer' : ((int) $u->user_role === 5 ? 'Customer team' : ($u->employee_type ?: 'Employee'));

            return [
                'id' => (int) $u->id, 'name' => $u->name, 'profile_pic' => $u->profile_pic, 'role' => $role, 'team' => $u->employee_team,
                'kind' => ChatCore::isCustomerSide($u) ? 'customer' : 'staff',
                'online' => $seen ? \Illuminate\Support\Carbon::parse($seen)->gt(now()->subMinutes(2)) : false,
                'me' => (int) $u->id === (int) $me->id,
            ];
        })->sortBy([['kind', 'desc'], ['name', 'asc']])->values()->all() : [];

        return response()->json(['people' => $people]);
    }

    /**
     * POST /api/thread/attach {kind, message_id, uploads:[{upload_id}]} - adds files that were uploaded in chunks (up to 2 GB, with
     * the chat upload engine) to a message the person has just sent. The message itself went through the old endpoint, so its
     * emails and notifications are exactly as before.
     */
    public function attach(Request $request)
    {
        $data = $request->validate(['kind' => 'required|string', 'message_id' => 'required|integer', 'uploads' => 'required|array|min:1|max:10', 'uploads.*.upload_id' => 'required|string|max:40']);
        [, $attTable, $attCol] = $this->kindOrFail($data['kind']);
        $me = Auth::user();
        $row = $this->visible($me, $this->rows($data['kind'], [$data['message_id']]))->first();
        if (!$row || (int) $row->sender_id !== (int) $me->id) {
            return response()->json(['message' => 'Message not found.'], 404);
        }

        $added = 0;
        foreach ($data['uploads'] as $u) {
            $up = DB::table('chat_uploads')->where('id', $u['upload_id'])->where('user_id', $me->id)->where('status', 'done')->first();
            if (!$up || DB::table($attTable)->where($attCol, $row->id)->where('file_path', $up->remote_path)->exists()) {
                continue;
            }
            DB::table($attTable)->insert([
                $attCol => $row->id, 'user_id' => $me->id, 'file_path' => $up->remote_path, 'file_type' => $up->mime,
                'file_size' => $attTable === 'task_comment_attachments' ? (string) $up->file_size : $up->file_size, 'file_name' => $up->file_name,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $added++;
        }

        return response()->json(['ok' => true, 'added' => $added]);
    }

    /** POST /api/thread/mention {message_id, user_ids[]} - tells the people @mentioned in a job chat message (task comments do this themselves). */
    public function mention(Request $request)
    {
        $data = $request->validate(['message_id' => 'required|integer', 'user_ids' => 'required|array|min:1|max:20', 'user_ids.*' => 'integer']);
        $me = Auth::user();
        $row = $this->visible($me, $this->rows('project_chat', [$data['message_id']]))->first();
        if (!$row || (int) $row->sender_id !== (int) $me->id || !function_exists('insertNotificationWithNature')) {
            return response()->json(['ok' => false]);
        }
        $project = DB::table('project_chats as m')->join('projects as p', 'p.id', '=', 'm.project_id')->where('m.id', $row->id)->first(['p.id', 'p.project_name']);
        $allowedIds = $this->mentionable($row, $project);
        $sent = 0;
        foreach (array_unique(array_map('intval', $data['user_ids'])) as $uid) {
            if ($uid === (int) $me->id || !in_array($uid, $allowedIds, true)) {
                continue;
            }
            insertNotificationWithNature($uid, $me->id, 'project_chat_mention', $me->name . ' mentioned you in the chat of ' . $project->project_name, 'primary', $project->id);
            $sent++;
        }

        return response()->json(['ok' => true, 'notified' => $sent]);
    }

    /** Who may be told about a mention: the job's employees always; the customer and their team only for the shared thread. */
    private function mentionable(object $row, object $project): array
    {
        $ids = DB::table('project_assignees')->where('project_id', $project->id)->pluck('employee_id')->map(fn ($v) => (int) $v)->all();
        if ((int) $row->allowed_customer === 1 && $row->customer_id) {
            $ids = array_merge($ids, [(int) $row->customer_id], DB::table('customer_teams')->where('customer_id', $row->customer_id)->where('status', 'Approved')->pluck('team_user_id')->map(fn ($v) => (int) $v)->all());
        }

        return array_values(array_unique($ids));
    }

    /* ------------------------------ the Chat screen's list of projects and tasks ------------------------------ */

    /**
     * Turns task rows into the items the Chat screen lists: what it is ("project" = a first-level task, "task" = any sub task, however
     * deep), where it sits (the job and the chain of parents), whether a customer is on the job, the latest message and the unread counts.
     *
     * @param  Collection<int, object>  $rows  project_tasks rows joined with their project (id, task_title, parent_task_id, task_status, project_id, project_name, customer_id, updated_at)
     */
    private function presentTasks(User $me, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $outsider = ChatCore::isCustomerSide($me);
        $scopes = $outsider ? [1] : [0, 1];
        $ids = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();

        // the chain of parents of every row (titles from the first-level task down to the direct parent)
        $known = [];
        foreach ($rows as $r) {
            $known[(int) $r->id] = ['title' => $r->task_title, 'parent' => $r->parent_task_id ? (int) $r->parent_task_id : null];
        }
        for ($round = 0; $round < 12; $round++) {
            $need = collect($known)->pluck('parent')->filter()->unique()->reject(fn ($id) => isset($known[$id]))->values()->all();
            if (!$need) {
                break;
            }
            foreach (DB::table('project_tasks')->whereIn('id', $need)->get(['id', 'task_title', 'parent_task_id']) as $t) {
                $known[(int) $t->id] = ['title' => $t->task_title, 'parent' => $t->parent_task_id ? (int) $t->parent_task_id : null];
            }
            foreach ($need as $nid) {
                $known[$nid] ??= ['title' => 'Task', 'parent' => null]; // a parent that no longer exists
            }
        }

        // the latest message of each thread this person can see
        $latest = [];
        $lastIds = DB::table('task_comments')->whereIn('task_id', $ids)->whereIn('allowed_customer', $scopes)
            ->groupBy('task_id', 'allowed_customer')->select('task_id', 'allowed_customer', DB::raw('MAX(id) as last_id'))->get();
        if ($lastIds->isNotEmpty()) {
            $msgs = DB::table('task_comments as c')->leftJoin('users as u', 'u.id', '=', 'c.sender_id')->whereIn('c.id', $lastIds->pluck('last_id')->all())
                ->get(['c.id', 'c.task_id', 'c.allowed_customer', 'c.comment_message', 'c.created_at', 'c.sender_id', 'u.name as sender_name']);
            $withFiles = DB::table('task_comment_attachments')->whereIn('comment_id', $msgs->pluck('id')->all())->pluck('comment_id')->flip();
            foreach ($msgs as $m) {
                $text = trim(preg_replace('/\s+/', ' ', strip_tags(ChatCore::plainTags((string) $m->comment_message))));
                if ($text === '') {
                    $text = isset($withFiles[$m->id]) ? 'Attachment' : '';
                }
                $cur = $latest[(int) $m->task_id] ?? null;
                if (!$cur || strcmp((string) $m->created_at, (string) $cur['at']) > 0) {
                    $latest[(int) $m->task_id] = [
                        'text' => mb_strlen($text) > 90 ? mb_substr($text, 0, 90) . '…' : $text,
                        'sender' => $m->sender_name ? explode(' ', $m->sender_name)[0] : null,
                        'mine' => (int) $m->sender_id === (int) $me->id,
                        'scope' => (int) $m->allowed_customer === 1 ? 'client' : 'internal',
                        'at' => (string) $m->created_at,
                    ];
                }
            }
        }

        // unread: messages from other people newer than what this person has read (only when the read markers exist, so a badge can always be cleared)
        $unread = [];
        if (Schema::hasTable('thread_reads')) {
            $counts = DB::table('task_comments as c')
                ->leftJoin('thread_reads as r', function ($j) use ($me) {
                    $j->on('r.context_id', '=', 'c.task_id')->on('r.scope', '=', 'c.allowed_customer')->where('r.user_id', '=', $me->id)->where('r.kind', '=', 'task_comment');
                })
                ->whereIn('c.task_id', $ids)->whereIn('c.allowed_customer', $scopes)->where('c.sender_id', '!=', $me->id)
                ->where(function ($w) {
                    $w->where(fn ($x) => $x->whereNull('r.last_read_id')->where('c.created_at', '>=', now()->subDays(14)))->orWhereColumn('c.id', '>', 'r.last_read_id');
                })
                ->groupBy('c.task_id', 'c.allowed_customer')->select('c.task_id', 'c.allowed_customer', DB::raw('COUNT(*) as n'))->get();
            foreach ($counts as $c) {
                $unread[(int) $c->task_id][(int) $c->allowed_customer === 1 ? 'client' : 'internal'] = min(99, (int) $c->n);
            }
        }

        $assignees = DB::table('task_assignees')->whereIn('task_id', $ids)->select('task_id', DB::raw('COUNT(*) as n'))->groupBy('task_id')->pluck('n', 'task_id');

        return $rows->map(function ($r) use ($known, $latest, $unread, $assignees, $outsider) {
            $id = (int) $r->id;
            $trail = [];
            $guard = 0;
            for ($cur = $known[$id]['parent'] ?? null; $cur && $guard < 25; $cur = $known[$cur]['parent'] ?? null, $guard++) {
                array_unshift($trail, $known[$cur]['title'] ?? 'Task');
            }
            $last = $latest[$id] ?? null;
            $u = $unread[$id] ?? [];
            $internal = $outsider ? 0 : (int) ($u['internal'] ?? 0);
            $client = (int) ($u['client'] ?? 0);

            return [
                'id' => $id,
                'title' => $r->task_title,
                'kind' => count($trail) === 0 ? 'project' : 'task',
                'level' => count($trail),
                'status' => $r->task_status,
                'job' => ['id' => (int) $r->project_id, 'name' => $r->project_name],
                'trail' => $trail,
                'has_customer' => (bool) $r->customer_id,
                'assignees' => (int) ($assignees[$id] ?? 0),
                'unread' => ['internal' => $internal, 'client' => $client, 'total' => $internal + $client],
                'last' => $last,
                'activity_at' => $last['at'] ?? (string) $r->updated_at,
                'has_messages' => $last !== null,
            ];
        })->all();
    }

    /** GET /api/thread/tasks?q=&limit= - the projects (first-level tasks) and tasks (sub tasks, any depth) this person can chat in. */
    public function tasks(Request $request)
    {
        $me = Auth::user();
        $q = trim((string) $request->query('q', ''));
        $limit = min(300, max(20, (int) $request->query('limit', 150)));
        $outsider = ChatCore::isCustomerSide($me);
        if (!$outsider && !ChatCore::isStaff($me)) {
            return response()->json(['items' => []]);
        }

        $base = DB::table('project_tasks as t')->join('projects as p', 'p.id', '=', 't.project_id')->whereNull('t.deleted_at')->whereNull('p.deleted_at');
        if ($outsider) {
            $customerIds = ChatCore::customerIdsOf($me);
            if (!$customerIds) {
                return response()->json(['items' => []]);
            }
            $base->whereIn('p.customer_id', $customerIds);
        } elseif (in_array((int) $me->user_role, [1, 2, 6], true)) {
            // admins and supervisors: everything that has been talked about lately, plus their own tasks; a search reaches any task
            if ($q === '') {
                $base->where(function ($w) use ($me) {
                    $w->whereIn('t.id', DB::table('task_comments')->where('created_at', '>=', now()->subDays(120))->select('task_id'))
                        ->orWhereIn('t.id', DB::table('task_assignees')->where('employee_id', $me->id)->select('task_id'));
                });
            }
        } else {
            $base->whereIn('t.id', DB::table('task_assignees')->where('employee_id', $me->id)->select('task_id'));
        }
        if ($q !== '') {
            $base->where('t.task_title', 'like', '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%');
        }

        $rows = $base->orderByDesc('t.updated_at')->limit($limit * 2)
            ->get(['t.id', 't.task_title', 't.parent_task_id', 't.task_status', 't.project_id', 'p.project_name', 'p.customer_id', 't.updated_at']);
        $items = collect($this->presentTasks($me, $rows))
            ->sortBy([['has_messages', 'desc'], ['activity_at', 'desc']])->take($limit)->values()->all();

        return response()->json(['items' => $items]);
    }

    /** GET /api/thread/task/{id} - one project / task as a chat item (for a direct link). */
    public function task(int $id)
    {
        $me = Auth::user();
        $row = DB::table('project_tasks as t')->join('projects as p', 'p.id', '=', 't.project_id')->whereNull('t.deleted_at')->whereNull('p.deleted_at')->where('t.id', $id)
            ->first(['t.id', 't.task_title', 't.parent_task_id', 't.task_status', 't.project_id', 'p.project_name', 'p.customer_id', 't.updated_at']);
        if (!$row || !$this->scopesFor($me, (object) ['id' => $row->project_id, 'customer_id' => $row->customer_id, 'project_name' => $row->project_name])) {
            return response()->json(['message' => 'Not available.'], 404);
        }

        return response()->json(['item' => $this->presentTasks($me, collect([$row]))[0]]);
    }

    private function mimeOf(object $att): string
    {
        if (!empty($att->file_type)) {
            return $att->file_type;
        }
        $ext = strtolower(pathinfo((string) ($att->file_name ?: $att->file_path), PATHINFO_EXTENSION));

        return match ($ext) {
            'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf',
            'mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4',
            'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
            default => 'application/octet-stream',
        };
    }

    /**
     * GET /api/thread/files/{kind}/{att}?v=full|thumb|stream (signed link). Files from before OneDrive, and the ones a
     * customer sent, sit on the web server's own disk; the rest are on OneDrive (relayed in small ranges so a PDF opens
     * on its first page at once).
     */
    public function file(Request $request, string $kind, int $att, ChatStorage $storage)
    {
        [, $attTable] = $this->kindOrFail($kind);
        $row = DB::table($attTable)->where('id', $att)->first();
        if (!$row || !$row->file_path) {
            abort(404);
        }
        $mime = $this->mimeOf($row);
        $path = (string) $row->file_path;

        $disk = Storage::disk('public');
        if ($disk->exists($path)) {
            return response()->file($disk->path($path), ['Content-Type' => $mime, 'Cache-Control' => 'private, max-age=3000', 'Accept-Ranges' => 'bytes']);
        }

        try {
            if ($request->query('v') !== 'stream') {
                return redirect()->away($storage->downloadUrl($path))->header('Cache-Control', 'private, max-age=1200');
            }

            $range = $request->header('Range');
            if (!$range || !preg_match('/bytes=(\d+)-(\d*)/', $range, $m)) {
                $size = (int) ($row->file_size ?? 0);
                if ($size > 0 && $size <= 8 * 1024 * 1024) {
                    $r = $storage->readRange($path, 0, $size - 1);
                    if (in_array($r['status'], [200, 206], true)) {
                        return response($r['body'], 200, ['Content-Type' => $mime, 'Accept-Ranges' => 'bytes', 'Cache-Control' => 'private, max-age=3000']);
                    }
                }

                return redirect()->away($storage->downloadUrl($path));
            }

            $start = (int) $m[1];
            $end = $m[2] !== '' ? (int) $m[2] : $start + 1024 * 1024 - 1;
            $end = min($end, $start + 8 * 1024 * 1024 - 1);
            $r = $storage->readRange($path, $start, $end);

            return response($r['body'], in_array($r['status'], [200, 206], true) ? 206 : $r['status'], array_filter([
                'Content-Type' => $mime,
                'Accept-Ranges' => 'bytes',
                'Content-Range' => $r['content_range'],
                'Cache-Control' => 'private, max-age=3000',
            ]));
        } catch (\Throwable $e) {
            \Log::warning('Thread file fetch failed: ' . $e->getMessage(), ['kind' => $kind, 'attachment' => $att]);
            abort(404);
        }
    }
}
