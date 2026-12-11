<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ProjectTask;
use App\Services\ChatCore;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/chat/v2/task-chats - the "Jobs & Projects" list of the mobile app: the tasks whose chat (comments) matter
 * to ME. Same answer shape as the older `all-tasks-chats` routes (`internal_tasks`, `customer_tasks`), but:
 *   - only tasks I am assigned to, I wrote a comment on, or (for customers and their team) that belong to my projects;
 *   - the newest 150 only, so the list stays fast;
 *   - it works for every role (the old routes exist for admins and employees only).
 * Read-only. Customers never see internal (team-only) comments.
 */
class ChatTaskChatsController extends Controller
{
    private const LIMIT = 150;

    public function mine()
    {
        $me = Auth::user();
        $customerSide = ChatCore::isCustomerSide($me);

        $related = function ($q) use ($me, $customerSide) {
            $q->whereIn('id', DB::table('task_assignees')->select('task_id')->where('employee_id', $me->id))
                ->orWhereIn('id', DB::table('task_comments')->select('task_id')->where('sender_id', $me->id));
            if ($customerSide) {
                $projectIds = DB::table('projects')->whereIn('customer_id', ChatCore::customerIdsOf($me))
                    ->whereNull('deleted_at')->select('id');
                $q->orWhereIn('project_id', $projectIds);
            }
        };

        $internal = [];
        if (!$customerSide) {
            $internal = ProjectTask::with([
                'latestInternalComment.sender',
                'latestInternalComment.commentAttachments',
                'pinnedInternalComments.sender',
                'pinnedInternalComments.commentAttachments',
            ])
                ->where($related)
                ->whereHas('comments', fn ($q) => $q->where('allowed_customer', 0))
                ->withMax(['comments as internal_comments_max_created_at' => fn ($q) => $q->where('allowed_customer', 0)], 'created_at')
                ->orderByDesc('internal_comments_max_created_at')
                ->limit(self::LIMIT)
                ->get();
        }

        $customer = ProjectTask::with([
            'latestCustomerComment.sender',
            'latestCustomerComment.commentAttachments',
            'pinnedCustomerComments.sender',
            'pinnedCustomerComments.commentAttachments',
        ])
            ->where($related)
            ->whereHas('comments', fn ($q) => $q->where('allowed_customer', 1))
            ->withMax(['comments as customer_comments_max_created_at' => fn ($q) => $q->where('allowed_customer', 1)], 'created_at')
            ->orderByDesc('customer_comments_max_created_at')
            ->limit(self::LIMIT)
            ->get();

        return response()->json([
            'internal_tasks' => $internal,
            'customer_tasks' => $customer,
        ]);
    }
}
