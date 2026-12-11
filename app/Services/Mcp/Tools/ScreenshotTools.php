<?php

namespace App\Services\Mcp\Tools;

use App\Models\Screenshot;
use App\Models\User;
use App\Models\WorkSession;
use App\Services\Mcp\Present;
use App\Services\Mcp\S;
use App\Services\Mcp\ScreenshotFiles;
use App\Services\Mcp\Tool;
use App\Services\Mcp\ToolContext;
use App\Services\Mcp\ToolError;
use App\Services\Mcp\ToolResult;

/**
 * Work-diary screenshots, returned as pictures the AI can look at.
 *
 * Rules (decided with the portal owner):
 *  - ADMINISTRATORS ONLY. Every MCP sign-in is already admin-only; this tool checks the role again itself, so even if that
 *    ever changed, executives, managers, supervisors and employees could not use it.
 *  - Only an administrator sees the ORIGINAL (never blurred) picture and the screenshots an employee or admin deleted.
 *  - Read-only. Nothing is ever deleted or changed, and file paths are never shown.
 *  - Bounded: a few pictures per call, shrunk to 1280 px wide, so one answer cannot flood the conversation.
 */
final class ScreenshotTools
{
    private const ADMIN_ROLES = [1, 2];

    /** @return Tool[] */
    public static function all(): array
    {
        return [self::workScreenshots()];
    }

    private static function workScreenshots(): Tool
    {
        return new Tool(
            'work_screenshots',
            'Screenshots from an employee\'s work diary',
            'The screenshots the tracker took for one employee between two dates (default today), as pictures you can look at plus a time-ordered list (id, time, task). Administrator-only. Returns the ORIGINAL, unblurred picture by default (version="blurred" gives what the employee sees); include_deleted=true also lists screenshots that were deleted from the diary (marked deleted). Pictures come a few at a time: use limit and skip to page through, or screenshot_ids to open specific ones. With with_images=false you get just the list (up to 100 rows). Screenshots show private screen content - use them only to answer what the administrator asked, and do not repeat personal details that are not needed.',
            [
                'employee_id' => S::int('Employee user id (use find_people to look it up).', 1),
                'start_date' => S::date('From (default today)'),
                'end_date' => S::date('To (default = start_date)'),
                'task_id' => S::int('Only this task (and its sub-tasks).'),
                'project_id' => S::int('Only this project.'),
                'include_deleted' => S::bool('Also include screenshots that were deleted (default false). They are marked deleted; the picture may be gone if an admin removed the file.'),
                'version' => S::enum('"original" (default, never blurred) or "blurred" (the employee-facing copy; only differs when the portal blurred it, e.g. WhatsApp).', ['original', 'blurred']),
                'with_images' => S::bool('Attach the pictures (default true). false = list only.'),
                'limit' => S::int('How many screenshots to return now (default 6, max 12 with pictures; up to 100 for a list only).', 1, 100),
                'skip' => S::int('Skip this many screenshots first, to page through a long day (default 0).', 0),
                'screenshot_ids' => S::ids('Open exactly these screenshot ids of the employee instead of a date range.', 12),
            ],
            ['employee_id'],
            Tool::READ,
            function (array $a, ToolContext $c) {
                if (!in_array((int) $c->user->user_role, self::ADMIN_ROLES, true)) {
                    throw new ToolError('Screenshots can only be viewed by an administrator.');
                }
                $emp = User::withTrashed()->find($a['employee_id']);
                if (!$emp) {
                    throw new ToolError('Employee not found.');
                }

                $withImages = ($a['with_images'] ?? true) !== false;
                $version = ($a['version'] ?? 'original') === 'blurred' ? 'blurred' : 'original';
                $includeDeleted = !empty($a['include_deleted']);
                $limit = max(1, min($withImages ? 12 : 100, (int) ($a['limit'] ?? ($withImages ? 6 : 50))));
                $skip = max(0, (int) ($a['skip'] ?? 0));
                $ids = array_values(array_unique(array_map('intval', (array) ($a['screenshot_ids'] ?? []))));

                $q = Screenshot::withTrashed()->where('user_id', $emp->id);
                $range = null;
                if ($ids) {
                    $q->whereIn('id', $ids);
                    if (!$includeDeleted) {
                        $includeDeleted = true; // asking for an id by name: say what it is, deleted or not
                    }
                } else {
                    $start = $a['start_date'] ?? $c->today();
                    $end = $a['end_date'] ?? $start;
                    if ($end < $start) {
                        throw new ToolError('end_date is before start_date.');
                    }
                    $range = ['from' => $start, 'to' => $end];
                    // The sessions are found the same way the portal's Work Diary finds them (same dates, same task / project filters).
                    $r = $c->api->must($c->api->get('admin/work-session', array_filter([
                        'employee_id' => $emp->id,
                        'start_date' => $start,
                        'end_date' => $end,
                        'task_id' => $a['task_id'] ?? null,
                        'project_id' => $a['project_id'] ?? null,
                    ])));
                    $sessionIds = array_values(array_filter(array_map(fn ($s) => (int) ($s['id'] ?? 0), (array) ($r['data'] ?? []))));
                    if (!$sessionIds) {
                        return Present::clean([
                            'employee' => ['id' => (int) $emp->id, 'name' => $emp->name],
                            'range' => $range,
                            'screenshots_found' => 0,
                            'note' => 'No work sessions (so no screenshots) in this range.',
                        ]);
                    }
                    $q->whereIn('session_id', $sessionIds);
                }

                $live = (clone $q)->whereNull('deleted_at')->count();
                $gone = (clone $q)->whereNotNull('deleted_at')->count();
                if (!$includeDeleted) {
                    $q->whereNull('deleted_at');
                }
                $total = $includeDeleted ? $live + $gone : $live;

                $rows = $q->orderBy('created_at')->orderBy('id')->skip($skip)->take($limit)->get();
                $sessions = WorkSession::with('taskDetail')->whereIn('id', $rows->pluck('session_id')->unique())->get()->keyBy('id');

                $list = [];
                $images = [];
                foreach ($rows as $s) {
                    $sess = $sessions->get($s->session_id);
                    $item = [
                        'id' => (int) $s->id,
                        'taken_at' => $s->created_at ? $s->created_at->format('Y-m-d H:i:s') : null,
                        'task' => $sess?->taskDetail?->task_title,
                        'session_id' => (int) $s->session_id,
                        'deleted' => $s->trashed() ? true : null,
                        'deleted_at' => $s->trashed() ? $s->deleted_at->format('Y-m-d H:i:s') : null,
                        'blurred_for_employee' => ScreenshotFiles::hasBlurredVariant($s) ? true : null,
                    ];
                    if ($withImages) {
                        $got = ScreenshotFiles::fetch($s, $version);
                        if ($got['ok']) {
                            $item['picture'] = 'attached below (' . (count($images) + 1) . ' of this answer)';
                            $images[] = [
                                'label' => "Screenshot #{$s->id} - {$item['taken_at']}" . ($item['task'] ? " - {$item['task']}" : '') . ($s->trashed() ? ' - DELETED' : '') . ($version === 'blurred' ? ' - blurred copy' : ''),
                                'data' => $got['data'],
                                'mime' => $got['mime'],
                            ];
                        } else {
                            $item['picture'] = 'not available: ' . $got['reason'];
                        }
                    }
                    $list[] = Present::clean($item);
                }

                $out = [
                    'employee' => ['id' => (int) $emp->id, 'name' => $emp->name],
                    'range' => $range,
                    'screenshots_found' => $total,
                    'deleted_among_them' => $includeDeleted ? $gone : null,
                    'deleted_not_included' => (!$includeDeleted && $gone > 0) ? $gone : null,
                    'version' => $withImages ? $version : null,
                    'showing' => ['from' => $skip + 1, 'to' => $skip + count($list)],
                    'screenshots' => $list,
                    'more' => $skip + count($list) < $total ? 'Call again with skip=' . ($skip + count($list)) . ' for the next ones.' : null,
                ];

                return new ToolResult(Present::clean($out), $images);
            }
        );
    }
}
