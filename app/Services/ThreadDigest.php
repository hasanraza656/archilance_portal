<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The email side of job chats and task comments: one calm digest of what stayed unread, never one email per message
 * (an @mention is still emailed straight away by commentAddedNotification). Same rules as ChatDigest:
 *   - unread for at least 15 minutes, messages older than a day are never chased;
 *   - the person has not been in the portal in the last 10 minutes;
 *   - between 08:00 and 21:00 in the app timezone, at most one digest per person every 2 hours;
 *   - customers are never emailed (sendNotificationEmail skips roles 4 and 5 itself).
 * Who gets it: the task's assignees / the job's assignees, plus admins. Run every 5 minutes from the scheduler.
 */
class ThreadDigest
{
    public const UNREAD_FOR_MINUTES = 15;
    public const ACTIVE_WITHIN_MINUTES = 10;
    public const MIN_GAP_HOURS = 2;
    public const MAX_AGE_DAYS = 1;
    public const MAX_SOURCES = 6;

    /** @return int number of digests sent */
    public function run(?Carbon $now = null): int
    {
        $now = $now ?: now();
        $hour = (int) $now->copy()->setTimezone(config('app.timezone'))->format('G');
        if ($hour < 8 || $hour >= 21) {
            return 0;
        }

        $ripe = $now->copy()->subMinutes(self::UNREAD_FOR_MINUTES);
        $stale = $now->copy()->subDays(self::MAX_AGE_DAYS);
        $adminIds = User::where('user_role', 2)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $hasReads = Schema::hasTable('thread_reads');

        /** @var array<int, array<string, array{name:string,url:string,count:int,last:string,last_id:int}>> $perUser */
        $perUser = [];

        // ---- task comments ----
        $comments = DB::table('task_comments as c')->join('project_tasks as t', 't.id', '=', 'c.task_id')
            ->where('c.created_at', '<=', $ripe)->where('c.created_at', '>=', $stale)
            ->orderBy('c.id')->get(['c.id', 'c.task_id', 'c.sender_id', 'c.comment_message', 'c.allowed_customer', 'c.tagged_users', 't.task_title']);
        if ($comments->isNotEmpty()) {
            $assignees = DB::table('task_assignees')->whereIn('task_id', $comments->pluck('task_id')->unique())->get(['task_id', 'employee_id'])->groupBy('task_id');
            $legacyRead = DB::table('task_comment_read_statuses')->whereIn('comment_id', $comments->pluck('id'))->where('is_read', 1)->get(['comment_id', 'receiver_id'])
                ->groupBy('receiver_id')->map(fn ($rows) => $rows->pluck('comment_id')->flip());
            $marks = $hasReads ? $this->marks('task_comment') : [];
            $senderNames = User::withTrashed()->whereIn('id', $comments->pluck('sender_id')->unique())->pluck('name', 'id');

            foreach ($comments as $c) {
                $tagged = array_map('intval', (array) json_decode((string) $c->tagged_users, true));
                $to = array_unique(array_merge(array_map('intval', ($assignees[$c->task_id] ?? collect())->pluck('employee_id')->all()), $adminIds));
                foreach ($to as $uid) {
                    if ($uid === (int) $c->sender_id || in_array($uid, $tagged, true)) {
                        continue; // your own message, or you were @mentioned (already emailed)
                    }
                    if (isset($legacyRead[$uid][$c->id]) || ((int) ($marks[$uid][$c->task_id][(int) $c->allowed_customer] ?? 0)) >= (int) $c->id) {
                        continue;
                    }
                    $this->add($perUser, $uid, 'task:' . $c->task_id, $c->task_title, '/chat/t/' . $c->task_id, (int) $c->id,
                        explode(' ', (string) ($senderNames[$c->sender_id] ?? 'Someone'))[0] . ': ' . $this->preview($c->comment_message));
                }
            }
        }

        // ---- job chat ----
        $chats = DB::table('project_chats as c')->join('projects as p', 'p.id', '=', 'c.project_id')
            ->where('c.created_at', '<=', $ripe)->where('c.created_at', '>=', $stale)
            ->orderBy('c.id')->get(['c.id', 'c.project_id', 'c.sender_id', 'c.message', 'c.allowed_customer', 'p.project_name']);
        if ($chats->isNotEmpty()) {
            $assignees = DB::table('project_assignees')->whereIn('project_id', $chats->pluck('project_id')->unique())->get(['project_id', 'employee_id'])->groupBy('project_id');
            $marks = $hasReads ? $this->marks('project_chat') : [];
            $senderNames = User::withTrashed()->whereIn('id', $chats->pluck('sender_id')->unique())->pluck('name', 'id');

            foreach ($chats as $c) {
                $to = array_unique(array_merge(array_map('intval', ($assignees[$c->project_id] ?? collect())->pluck('employee_id')->all()), $adminIds));
                foreach ($to as $uid) {
                    if ($uid === (int) $c->sender_id || ((int) ($marks[$uid][$c->project_id][(int) $c->allowed_customer] ?? 0)) >= (int) $c->id) {
                        continue;
                    }
                    $this->add($perUser, $uid, 'job:' . $c->project_id, $c->project_name, '/jobs/' . $c->project_id, (int) $c->id,
                        explode(' ', (string) ($senderNames[$c->sender_id] ?? 'Someone'))[0] . ': ' . $this->preview($c->message));
                }
            }
        }

        if (!$perUser) {
            return 0;
        }

        $users = User::whereIn('id', array_keys($perUser))->get()->keyBy('id');
        $presence = Schema::hasTable('chat_presence') ? DB::table('chat_presence')->whereIn('user_id', array_keys($perUser))->get()->keyBy('user_id') : collect();
        $sent = 0;

        foreach ($perUser as $userId => $sources) {
            $user = $users->get($userId);
            if (!$user || empty($user->email) || in_array((int) $user->user_role, [4, 5], true)) {
                continue;
            }
            $p = $presence->get($userId);
            if ($p && $p->last_seen_at && Carbon::parse($p->last_seen_at)->gt($now->copy()->subMinutes(self::ACTIVE_WITHIN_MINUTES))) {
                continue; // in the portal right now: they will see it
            }
            $gapKey = 'thread_digest:last:' . $userId;
            $lastDigest = Cache::get($gapKey);
            if ($lastDigest && Carbon::parse($lastDigest)->gt($now->copy()->subHours(self::MIN_GAP_HOURS))) {
                continue;
            }
            // only what arrived since the previous digest
            $done = (array) Cache::get('thread_digest:upto:' . $userId, []); // source => last message id already covered
            $items = [];
            foreach ($sources as $key => $s) {
                $count = count(array_filter($s['ids'], fn ($id) => $id > (int) ($done[$key] ?? 0)));
                if ($count > 0) {
                    $items[] = ['key' => $key, 'name' => $s['name'], 'url' => $s['url'], 'count' => $count, 'last' => $s['last'], 'last_id' => $s['last_id']];
                }
            }
            if (!$items) {
                continue;
            }

            usort($items, fn ($a, $b) => $b['last_id'] <=> $a['last_id']);
            $total = array_sum(array_column($items, 'count'));
            $shown = array_slice($items, 0, self::MAX_SOURCES);
            $more = count($items) - count($shown);
            $details = array_map(fn ($s) => [
                'label' => $s['name'],
                'value' => $s['count'] . ($s['count'] === 1 ? ' new message' : ' new messages') . ' - "' . mb_substr($s['last'], 0, 80) . '"',
            ], $shown);
            if ($more > 0) {
                $details[] = ['label' => '+ ' . $more . ' more', 'value' => 'in other jobs and tasks'];
            }

            $who = count($items) === 1 ? $items[0]['name'] : count($items) . ' jobs and tasks';
            $path = count($items) === 1 ? $items[0]['url'] : '/chat';
            sendNotificationEmail($user, 'You have ' . $total . ' unread ' . ($total === 1 ? 'message' : 'messages') . ' in your jobs and tasks - Archilance', [
                'emoji' => '💬',
                'heading' => $total . ' unread ' . ($total === 1 ? 'message' : 'messages'),
                'intro' => 'There are messages in <strong>' . e($who) . '</strong> that have been waiting a little while.',
                'details' => $details,
                'cta' => ['text' => 'Open and reply', 'url' => function_exists('frontendUrl') ? frontendUrl($path) : url('/')],
                'signoff' => 'You only get this when messages stay unread, at most every couple of hours.',
            ], 'comment');

            Cache::put($gapKey, $now->toDateTimeString(), now()->addHours(self::MIN_GAP_HOURS + 1));
            foreach ($items as $i) {
                $done[$i['key']] = $i['last_id'];
            }
            Cache::put('thread_digest:upto:' . $userId, $done, now()->addDays(self::MAX_AGE_DAYS + 1));
            $sent++;
        }

        return $sent;
    }

    /** thread_reads as [user][context][scope] => last_read_id */
    private function marks(string $kind): array
    {
        $out = [];
        foreach (DB::table('thread_reads')->where('kind', $kind)->get(['user_id', 'context_id', 'scope', 'last_read_id']) as $r) {
            $out[(int) $r->user_id][(int) $r->context_id][(int) $r->scope] = (int) $r->last_read_id;
        }

        return $out;
    }

    private function preview(?string $text): string
    {
        $t = trim(preg_replace('/\s+/', ' ', strip_tags((string) $text)));

        return $t === '' ? 'Sent an attachment' : $t;
    }

    private function add(array &$perUser, int $uid, string $key, string $name, string $url, int $id, string $last): void
    {
        $slot = &$perUser[$uid][$key];
        $slot ??= ['name' => $name, 'url' => $url, 'ids' => [], 'last' => $last, 'last_id' => 0];
        $slot['ids'][] = $id;
        if ($id >= $slot['last_id']) {
            $slot['last_id'] = $id;
            $slot['last'] = $last;
        }
        unset($slot);
    }
}
