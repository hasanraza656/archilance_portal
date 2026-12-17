<?php


use App\Http\Controllers\API\DashboardController;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\NotificationPreferenceController;
use App\Http\Controllers\API\ProfileManagementController;
use App\Http\Controllers\API\UserRoleController;
use App\Http\Controllers\API\PermissionController;
use App\Http\Controllers\API\admin\ProjectController;
use App\Http\Controllers\API\admin\ProjectTaskController;
use App\Http\Controllers\API\admin\TaskAssigneeController;
use App\Http\Controllers\API\admin\TaskCommentController;
use App\Http\Controllers\API\admin\UserManagementController;
use App\Http\Controllers\API\admin\ProjectBriefController;
use App\Http\Controllers\API\admin\WorkSessionController;
use App\Http\Controllers\API\admin\SummaryController;
use App\Http\Controllers\API\ChatController;
use App\Http\Controllers\API\SubscriptionController;
use App\Http\Controllers\API\SlackController;
use App\Http\Controllers\OneDriveAuthController;
use App\Http\Controllers\API\ContractTemplateController;
use App\Http\Controllers\API\ContractController;
use App\Http\Controllers\API\PublicContractController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Manual cron trigger (for servers without shell/artisan access)
|--------------------------------------------------------------------------
| Lets a scheduled job be run on demand from a browser instead of the CLI.
| Guarded by CRON_TRIGGER_TOKEN in .env — if that variable is missing or
| empty the route 404s, so it stays completely closed until you opt in.
| Only an explicit allow-list of commands can be run.
*/
Route::get('/run-task/{job}', function (Request $request, string $job) {
    $expected = (string) env('CRON_TRIGGER_TOKEN', '');
    $given = (string) $request->query('token', '');

    if ($expected === '' || !hash_equals($expected, $given)) {
        abort(404);
    }

    $allowed = [
        'internee-grading' => 'internee:auto-zero-grading',
        'probation-reminders' => 'notify:probation-reminders',
        'due-reminders' => 'notify:due-reminders',
    ];

    if (!isset($allowed[$job])) {
        return response()->json(['ok' => false, 'message' => 'Unknown job.'], 404);
    }

    $params = [];
    if ($request->boolean('dry_run')) {
        $params['--dry-run'] = true;
    }
    if ($request->filled('internee')) {
        $params['--internee'] = (int) $request->query('internee');
    }

    @set_time_limit(300);
    $exit = Artisan::call($allowed[$job], $params);

    return response()->json([
        'ok' => $exit === 0,
        'job' => $allowed[$job],
        'dry_run' => $request->boolean('dry_run'),
        'output' => trim(Artisan::output()),
    ]);
});

Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);

// Public, NO-LOGIN contract view + accept (access is guarded solely by the
// unguessable token in the link — the recipient never logs in).
Route::get('/contracts/public/{token}', [PublicContractController::class, 'show']);
Route::post('/contracts/public/{token}/accept', [PublicContractController::class, 'accept']);

// Public, NO-LOGIN experience-letter check: the page a letter's QR code opens (guarded only by the unguessable token).
Route::get('/experience-letters/public/{token}', [\App\Http\Controllers\API\ExperienceLetterController::class, 'publicShow'])->middleware('throttle:60,1');

Route::post('/slack/interactions', [SlackController::class, 'handle']);

Route::post('/slack/jobs', [SlackController::class, 'jobsList']);

Route::get('/slack/tasks', [SlackController::class, 'tasksList']);

Route::post('/slack/options', [SlackController::class, 'optionsLoader']);


Route::get('/auth/onedrive', [OneDriveAuthController::class, 'redirect']);
Route::get('/auth/onedrive/callback', [OneDriveAuthController::class, 'callback']);



Route::middleware(['auth:sanctum', 'associateHr'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/my-notifications', [AuthController::class, 'myNotifications']);

    Route::post('/update-notification-read-status', [AuthController::class, 'updateReadStatusNotifications']);

    // Per-user email notification preferences (available to every authenticated user)
    Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show']);
    Route::put('/notification-preferences', [NotificationPreferenceController::class, 'update']);

    // Contracts module — fixed paths shared by Admins (role 2) and Executives
    // (role 3 + employee_type 'Executive'); authorization is enforced inside the
    // controllers (see AuthorizesContractManagers), not by route middleware.
    Route::get('/contract-variables', [ContractTemplateController::class, 'variables']);
    Route::apiResource('contract-templates', ContractTemplateController::class);
    Route::get('/contracts', [ContractController::class, 'index']);
    Route::post('/contracts', [ContractController::class, 'store']);
    Route::get('/contracts/{id}', [ContractController::class, 'show'])->whereNumber('id');
    Route::match(['put', 'patch'], '/contracts/{id}', [ContractController::class, 'update'])->whereNumber('id');
    Route::patch('/contracts/{id}/status', [ContractController::class, 'updateStatus'])->whereNumber('id');
    Route::post('/contracts/{id}/resend', [ContractController::class, 'resend'])->whereNumber('id');
    Route::delete('/contracts/{id}', [ContractController::class, 'destroy'])->whereNumber('id');

    // One search box for jobs + tasks (mobile app dashboard). Read-only; scoped by role inside the controller.
    Route::get('/search', [\App\Http\Controllers\API\GlobalSearchController::class, 'index']);

    // Experience letters — Admins and Executives (checked inside the controller, like Contracts above).
    Route::get('/experience-letters/config', [\App\Http\Controllers\API\ExperienceLetterController::class, 'config']);
    Route::get('/experience-letters/people', [\App\Http\Controllers\API\ExperienceLetterController::class, 'people']);
    Route::get('/experience-letters/prefill/{userId}', [\App\Http\Controllers\API\ExperienceLetterController::class, 'prefill'])->whereNumber('userId');
    Route::get('/experience-letters', [\App\Http\Controllers\API\ExperienceLetterController::class, 'index']);
    Route::post('/experience-letters', [\App\Http\Controllers\API\ExperienceLetterController::class, 'store']);
    Route::get('/experience-letters/{id}', [\App\Http\Controllers\API\ExperienceLetterController::class, 'show'])->whereNumber('id');
    Route::put('/experience-letters/{id}', [\App\Http\Controllers\API\ExperienceLetterController::class, 'update'])->whereNumber('id');
    Route::delete('/experience-letters/{id}', [\App\Http\Controllers\API\ExperienceLetterController::class, 'destroy'])->whereNumber('id');

    // My second email for notifications (see App\Services\SecondaryEmail)
    Route::get('/secondary-email', [\App\Http\Controllers\API\SecondaryEmailController::class, 'show']);
    Route::put('/secondary-email', [\App\Http\Controllers\API\SecondaryEmailController::class, 'update']);
    Route::post('/secondary-email/skip', [\App\Http\Controllers\API\SecondaryEmailController::class, 'skip']);

    Route::post('/update-profile', [ProfileManagementController::class, 'updateProfile']);
    Route::post('/update-password', [ProfileManagementController::class, 'updatePassword']);
    Route::post('/update-profile-pic', [ProfileManagementController::class, 'updateProfilePic']);

    Route::resource('user-roles', UserRoleController::class);
    Route::resource('permissions', PermissionController::class);

    Route::post('/update-fcm-token', [AuthController::class, 'updateFCMToken']);


    // Archilens (Revit add-in): the signed-in person approves the add-in's sign-in and manages their connected apps.
    Route::prefix('archilens')->middleware('throttle:60,1')->group(function () {
        Route::get('device', [App\Http\Controllers\API\Archilens\DeviceController::class, 'lookup']);
        Route::post('device/approve', [App\Http\Controllers\API\Archilens\DeviceController::class, 'approve']);
        Route::post('device/deny', [App\Http\Controllers\API\Archilens\DeviceController::class, 'deny']);
        Route::get('devices', [App\Http\Controllers\API\Archilens\DeviceController::class, 'devices']);
        Route::delete('devices/{id}', [App\Http\Controllers\API\Archilens\DeviceController::class, 'revoke'])->whereNumber('id');
    });

    Route::prefix('admin')->middleware('role:2')->group(function () {

        // Archilens admin: usage, settings, per-employee family limits.
        Route::prefix('archilens')->group(function () {
            $c = App\Http\Controllers\API\Archilens\AdminController::class;
            Route::get('overview', [$c, 'overview']);
            Route::get('settings', [$c, 'settings']);
            Route::put('settings', [$c, 'updateSettings']);
            Route::get('users/{id}', [$c, 'show'])->whereNumber('id');
            Route::put('limits/{userId}', [$c, 'setLimit'])->whereNumber('userId');
            Route::post('users/{id}/sign-out-all', [$c, 'signOutAll'])->whereNumber('id');
            Route::delete('devices/{id}', [$c, 'revokeDevice'])->whereNumber('id');
        });

        Route::post('/pin-task-comment',[TaskCommentController::class, 'pinComment']);
        Route::post('/unpin-task-comment', [TaskCommentController::class, 'unpinComment']);

        //Project with tasks and comments Module

        Route::resource('project', ProjectController::class);
        Route::get('/projects-with-tasks', [ProjectController::class, 'projectsWithTasks']);
        Route::resource('project-task', ProjectTaskController::class);
        Route::resource('task-assignee', TaskAssigneeController::class);
        Route::post('/bulk-assign', [TaskAssigneeController::class, 'bulkAssign']);
        Route::resource('task-comment', TaskCommentController::class);
        Route::get('/task-comment-with-customers', [App\Http\Controllers\API\admin\TaskCommentController::class, 'indexWithCustomer']);
        Route::post('/mark-comments-read', [TaskCommentController::class, 'markAllAsRead']);
        Route::post('/mark-reply-comments-read', [TaskCommentController::class, 'markAllRepliesAsRead']);
        Route::post('/change-project-task-order', [ProjectTaskController::class, 'changeOrder']);

        Route::resource('project-brief', ProjectBriefController::class);
        Route::resource('/task-brief', App\Http\Controllers\API\admin\TaskBriefController::class);

        //ending Project Module

        //User management
        Route::resource('employee-user', UserManagementController::class);
        Route::resource('supervisor-user', UserManagementController::class);
        Route::resource('customer-user', UserManagementController::class);
        Route::resource('admin-user', UserManagementController::class);
        //Ending user management

        //work session 
        Route::get('/work-session-review', [WorkSessionController::class, 'review']);
        Route::put('/work-session/{id}/times', [WorkSessionController::class, 'updateTimes'])->whereNumber('id');
        Route::get('/work-session/{id}/edits', [WorkSessionController::class, 'timeHistory'])->whereNumber('id');
        Route::resource('/work-session', WorkSessionController::class);
        Route::post('/other-manual-time', [WorkSessionController::class, 'manualSession']);
        Route::get('/work-session/{id}/proof', [App\Http\Controllers\API\WorkSessionProofController::class, 'download'])->whereNumber('id');
        Route::get('/manual-time-limits', [App\Http\Controllers\API\WorkSessionProofController::class, 'limits']);
        //ending work session

        Route::resource('/project-chat', App\Http\Controllers\API\admin\ProjectChatController::class);

        Route::get('/project-chat-with-customers/{id}', [App\Http\Controllers\API\admin\ProjectChatController::class, 'showWithCustomer']);

        //leaves 
        Route::resource('/leave-request', App\Http\Controllers\API\admin\LeaveRequestController::class);

        //dashboard
        Route::get('/dashboard', [App\Http\Controllers\API\DashboardController::class, 'adminStats']);
        // Same data under the same name the employee app uses (/api/employee/stats), for the mobile app.
        Route::get('/stats', [App\Http\Controllers\API\DashboardController::class, 'adminStats']);

        Route::get('/all_subscriptions', [App\Http\Controllers\API\customer\SubscriptionController::class, 'adminAllSubscriptions']);

        //project assignees

        Route::post('/update-project-assignees', [App\Http\Controllers\API\admin\ProjectController::class, 'updateProjectAssignees']);

        Route::post('/update-project-status', [App\Http\Controllers\API\admin\ProjectController::class, 'updateStatus']);

        //customer team
        Route::resource('/customer-team', App\Http\Controllers\API\admin\CustomerTeamController::class);


        //
        Route::get('/projects-with-members', [ProjectController::class, 'projectsWithMember']);


        Route::post('/delete-idle-time', [App\Http\Controllers\API\employee\ScreenshotController::class, 'deleteIdleTime']);


        //working hours
        Route::resource('/working-hours', App\Http\Controllers\API\admin\WorkingHourController::class);

        //checklist notes
        Route::resource('/notes', App\Http\Controllers\API\admin\NoteController::class);

        Route::post('/create-bulk-notes', [App\Http\Controllers\API\admin\NoteController::class, 'bulkStore']);

        Route::post('/update-note-status', [App\Http\Controllers\API\admin\NoteController::class, 'updateStatus']);


        Route::get('/all-tasks-chats', [App\Http\Controllers\API\admin\TaskCommentController::class, 'allTasksChats']);


        Route::post('/update-joining-date', [UserManagementController::class, 'updateJoiningDate']);

        Route::get('/fetch-activity-logs/{id}', [App\Http\Controllers\API\employee\WorkSessionController::class, 'fetchActivityLogs']);

        Route::get('/project-tasks-by-dates', [ProjectController::class, 'projectsWithTasksCalendar']);


        Route::get('/deleted-screenshots/{session_id}', [App\Http\Controllers\API\employee\ScreenshotController::class, 'deletedScreenshots']);

        Route::post('/delete-screenshot/{id}', [App\Http\Controllers\API\employee\ScreenshotController::class, 'destroy']);


        /*
         | Payroll & Salaries  (ADDITIVE — no existing route is modified, so an
         | older client that knows nothing about these paths is unaffected.)
         | The identical block is registered for Executives further down; see the
         | note there for why both prefixes are needed.
         */
        Route::get('/salary', [App\Http\Controllers\API\admin\SalaryController::class, 'index']);
        Route::get('/salary/{userId}', [App\Http\Controllers\API\admin\SalaryController::class, 'show']);
        Route::post('/salary/{userId}', [App\Http\Controllers\API\admin\SalaryController::class, 'setSalary']);
        Route::post('/salary/{userId}/details', [App\Http\Controllers\API\admin\SalaryController::class, 'updateDetails'])->whereNumber('userId');

        // Deleted people (soft-deleted accounts): list + restore. Admin only.
        Route::get('/trashed-users', [App\Http\Controllers\API\admin\TrashedUserController::class, 'index']);
        Route::post('/trashed-users/{id}/restore', [App\Http\Controllers\API\admin\TrashedUserController::class, 'restore']);

        // System settings (admin only): server facts + apply pending database updates.
        Route::get('/system/info', [App\Http\Controllers\API\admin\SystemSettingsController::class, 'info']);
        Route::get('/system/db-status', [App\Http\Controllers\API\admin\SystemSettingsController::class, 'dbStatus']);
        Route::post('/system/db-update', [App\Http\Controllers\API\admin\SystemSettingsController::class, 'dbUpdate']);

        Route::get('/payroll', [App\Http\Controllers\API\admin\PayrollController::class, 'index']);
        Route::get('/payroll-report', [App\Http\Controllers\API\admin\PayrollController::class, 'report']);
        // Offboarding (admins and executives): schedule a departure, change dates, switch the account off.
        Route::get('/offboarding', [App\Http\Controllers\API\admin\OffboardingController::class, 'index']);
        Route::get('/offboarding/people', [App\Http\Controllers\API\admin\OffboardingController::class, 'people']);
        Route::get('/offboarding/preview', [App\Http\Controllers\API\admin\OffboardingController::class, 'preview']);
        Route::get('/offboarding/policy', [App\Http\Controllers\API\admin\OffboardingController::class, 'policy']);
        Route::post('/offboarding/process-due', [App\Http\Controllers\API\admin\OffboardingController::class, 'processDue']);
        Route::post('/offboarding', [App\Http\Controllers\API\admin\OffboardingController::class, 'store']);
        Route::get('/offboarding/{id}', [App\Http\Controllers\API\admin\OffboardingController::class, 'show'])->whereNumber('id');
        Route::put('/offboarding/{id}', [App\Http\Controllers\API\admin\OffboardingController::class, 'update'])->whereNumber('id');
        Route::post('/offboarding/{id}/cancel', [App\Http\Controllers\API\admin\OffboardingController::class, 'cancel'])->whereNumber('id');
        Route::post('/offboarding/{id}/remove-now', [App\Http\Controllers\API\admin\OffboardingController::class, 'removeNow'])->whereNumber('id');
        Route::post('/offboarding/{id}/reinstate', [App\Http\Controllers\API\admin\OffboardingController::class, 'reinstate'])->whereNumber('id');
        // Service providers (paid through payroll, no portal access) and the local-payout list.
        Route::get('/payroll-payees', [App\Http\Controllers\API\admin\PayrollPayeeController::class, 'index']);
        Route::post('/payroll-payees', [App\Http\Controllers\API\admin\PayrollPayeeController::class, 'store']);
        Route::put('/payroll-payees/{id}', [App\Http\Controllers\API\admin\PayrollPayeeController::class, 'update'])->whereNumber('id');
        Route::delete('/payroll-payees/{id}', [App\Http\Controllers\API\admin\PayrollPayeeController::class, 'destroy'])->whereNumber('id');
        // Payroll to-do notes: a checklist per payroll month (who completed what, undo, carry forward).
        Route::get('/payroll-todos', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'index']);
        Route::post('/payroll-todos', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'store']);
        Route::post('/payroll-todos/reorder', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'reorder']);
        Route::post('/payroll-todos/move', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'move']);
        Route::post('/payroll-todos/copy', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'copy']);
        Route::put('/payroll-todos/{id}', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'update'])->whereNumber('id');
        Route::delete('/payroll-todos/{id}', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'destroy'])->whereNumber('id');
        Route::post('/payroll-todos/{id}/toggle', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'toggle'])->whereNumber('id');
        Route::post('/payroll-todos/{id}/restore', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'restore'])->whereNumber('id');
        Route::get('/payroll/{id}/local-payouts', [App\Http\Controllers\API\admin\PayrollPayoutController::class, 'show'])->whereNumber('id');
        Route::get('/payroll/{id}/hours-check', [App\Http\Controllers\API\admin\PayrollController::class, 'hoursCheck'])->whereNumber('id');
        Route::post('/payroll/{id}/local-payouts', [App\Http\Controllers\API\admin\PayrollPayoutController::class, 'send'])->whereNumber('id');
        Route::post('/payroll/generate', [App\Http\Controllers\API\admin\PayrollController::class, 'generate']);
        // Payroll approval requests (executives ask, admins decide - enforced in the controller).
        Route::post('/payroll/{id}/request-approval', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'requestApproval']);
        Route::get('/payroll/{id}/approval-requests', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'forRun']);
        Route::get('/payroll-approval-requests', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'pending']);
        Route::get('/payroll-approval-requests/{reqId}/pdf', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'pdf']);
        Route::post('/payroll-approval-requests/{reqId}/decide', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'decide']);

        // Payroll — advanced: bulk actions, one-click pay, month closing, audit trail, standing items.
        Route::post('/payroll/{id}/approve-and-pay', [App\Http\Controllers\API\admin\PayrollController::class, 'approveAndPay']);
        Route::post('/payroll/{id}/bulk', [App\Http\Controllers\API\admin\PayrollController::class, 'bulk']);
        Route::post('/payroll/{id}/adjustments', [App\Http\Controllers\API\admin\PayrollController::class, 'bulkAdjust']);
        Route::post('/payroll/{id}/sync', [App\Http\Controllers\API\admin\PayrollController::class, 'sync']);
        Route::post('/payroll/{id}/close', [App\Http\Controllers\API\admin\PayrollController::class, 'close']);
        Route::post('/payroll/{id}/reopen-period', [App\Http\Controllers\API\admin\PayrollController::class, 'reopenPeriod']);
        Route::get('/payroll/{id}/activity', [App\Http\Controllers\API\admin\PayrollController::class, 'activity']);
        Route::post('/payslip/{payslipId}/status', [App\Http\Controllers\API\admin\PayrollController::class, 'setStatus']);
        Route::get('/salary/{userId}/recurring', [App\Http\Controllers\API\admin\RecurringPayrollController::class, 'index']);
        Route::post('/salary/{userId}/recurring', [App\Http\Controllers\API\admin\RecurringPayrollController::class, 'store']);
        Route::post('/salary/{userId}/recurring/{itemId}', [App\Http\Controllers\API\admin\RecurringPayrollController::class, 'update']);
        Route::delete('/salary/{userId}/recurring/{itemId}', [App\Http\Controllers\API\admin\RecurringPayrollController::class, 'destroy']);

        Route::get('/payroll/{id}', [App\Http\Controllers\API\admin\PayrollController::class, 'show']);
        Route::post('/payroll/{id}/submit', [App\Http\Controllers\API\admin\PayrollController::class, 'submit']);
        Route::post('/payroll/{id}/approve', [App\Http\Controllers\API\admin\PayrollController::class, 'approve']);
        Route::post('/payroll/{id}/reopen', [App\Http\Controllers\API\admin\PayrollController::class, 'reopen']);
        Route::post('/payroll/{id}/cancel', [App\Http\Controllers\API\admin\PayrollController::class, 'cancel']);
        Route::post('/payroll/{id}/pay-all', [App\Http\Controllers\API\admin\PayrollController::class, 'markRunPaid']);

        Route::get('/payslip/{payslipId}', [App\Http\Controllers\API\admin\PayrollController::class, 'showPayslip']);
        Route::post('/payslip/{payslipId}', [App\Http\Controllers\API\admin\PayrollController::class, 'updatePayslip']);
        Route::post('/payslip/{payslipId}/item', [App\Http\Controllers\API\admin\PayrollController::class, 'addItem']);
        Route::delete('/payslip/{payslipId}/item/{itemId}', [App\Http\Controllers\API\admin\PayrollController::class, 'deleteItem']);
        Route::post('/payslip/{payslipId}/pay', [App\Http\Controllers\API\admin\PayrollController::class, 'markPaid']);
        Route::post('/payslip/{payslipId}/unpay', [App\Http\Controllers\API\admin\PayrollController::class, 'unmarkPaid']);

        /*
         | Summary / reports page — company-wide hours, workload, task-status and
         | leave aggregates for one shared date range. Admin-only (role:2, this
         | block's middleware) for now.
         */
        Route::get('/summary', [SummaryController::class, 'index']);
        Route::get('/summary/employee/{employeeId}/average', [SummaryController::class, 'employeeAverage']);

        // Weekly employee evaluations — read-only company-wide view (filters: manager, employee, dates).
        Route::get('/evaluations/filters', [App\Http\Controllers\API\employee\EmployeeEvaluationController::class, 'filters']);
        Route::get('/evaluations', [App\Http\Controllers\API\employee\EmployeeEvaluationController::class, 'index']);

        // Org chart (admins + executives only - enforced in the controller).
        Route::get('/org-chart/people', [App\Http\Controllers\API\OrgChartController::class, 'people']);
        Route::get('/org-chart/photo/{id}', [App\Http\Controllers\API\OrgChartController::class, 'photo']);
        Route::get('/org-charts', [App\Http\Controllers\API\OrgChartController::class, 'index']);
        Route::post('/org-charts', [App\Http\Controllers\API\OrgChartController::class, 'store']);
        Route::get('/org-charts/{id}', [App\Http\Controllers\API\OrgChartController::class, 'show']);
        Route::delete('/org-charts/{id}', [App\Http\Controllers\API\OrgChartController::class, 'destroy']);

        // Project managers: which assignees manage a first-level task (a "project" in the UI); several allowed.
        Route::get('/task-managers', [App\Http\Controllers\API\employee\TaskManagerController::class, 'index']);
        Route::post('/task-managers', [App\Http\Controllers\API\employee\TaskManagerController::class, 'update']);

        // Monthly manager/executive ratings — admin sees every rating and who gave it.
        Route::get('/manager-evaluations', [App\Http\Controllers\API\employee\ManagerEvaluationController::class, 'adminIndex']);

        // Internee grading — admin sees every rating and every internee, soft-deleted ones included (read-only).
        Route::get('/my-internees', [App\Http\Controllers\API\admin\InterneeGradingAdminController::class, 'internees']);
        // IT team feedback — admin is the only role that can read the answers.
        Route::get('/it-feedback', [App\Http\Controllers\API\ItFeedbackController::class, 'adminIndex']);
        Route::get('/hr-feedback', [App\Http\Controllers\API\HrFeedbackController::class, 'adminIndex']);
        Route::get('/tracker-errors', [App\Http\Controllers\API\TrackerErrorReportController::class, 'adminIndex']);
        Route::get('/tracker-versions', [App\Http\Controllers\API\TrackerErrorReportController::class, 'versions']);

        Route::get('/internee-grading/summary', [App\Http\Controllers\API\admin\InterneeGradingAdminController::class, 'summary']);
        Route::get('/internee-rating', [App\Http\Controllers\API\admin\InterneeGradingAdminController::class, 'index']);

    });


    Route::prefix('supervisor')->middleware('role:6')->group(function () {

        //Project with tasks and comments Module

        Route::resource('project', ProjectController::class);
        Route::get('/projects-with-tasks', [ProjectController::class, 'projectsWithTasks']);
        Route::resource('project-task', ProjectTaskController::class);
        Route::resource('task-assignee', TaskAssigneeController::class);
        Route::post('/bulk-assign', [TaskAssigneeController::class, 'bulkAssign']);
        Route::resource('task-comment', TaskCommentController::class);
        Route::get('/task-comment-with-customers', [App\Http\Controllers\API\admin\TaskCommentController::class, 'indexWithCustomer']);

        Route::post('/mark-comments-read', [TaskCommentController::class, 'markAllAsRead']);
        Route::post('/mark-reply-comments-read', [TaskCommentController::class, 'markAllRepliesAsRead']);
        Route::post('/change-project-task-order', [ProjectTaskController::class, 'changeOrder']);

        Route::resource('project-brief', ProjectBriefController::class);
        Route::resource('/task-brief', App\Http\Controllers\API\admin\TaskBriefController::class);

        //ending Project Module

        //User management
        Route::resource('employee-user', UserManagementController::class);
        Route::resource('supervisor-user', UserManagementController::class);
        Route::resource('customer-user', UserManagementController::class);
        Route::resource('admin-user', UserManagementController::class);
        //Ending user management

        //work session 
        Route::resource('/work-session', WorkSessionController::class);
        Route::post('/other-manual-time', [WorkSessionController::class, 'manualSession']);
        Route::get('/work-session/{id}/proof', [App\Http\Controllers\API\WorkSessionProofController::class, 'download'])->whereNumber('id');
        Route::get('/manual-time-limits', [App\Http\Controllers\API\WorkSessionProofController::class, 'limits']);
        //ending work session

        Route::resource('/project-chat', App\Http\Controllers\API\admin\ProjectChatController::class);

        //leaves 
        Route::resource('/leave-request', App\Http\Controllers\API\admin\LeaveRequestController::class);

        //dashboard
        Route::get('/dashboard', [App\Http\Controllers\API\DashboardController::class, 'adminStats']);

        Route::get('/all_subscriptions', [App\Http\Controllers\API\customer\SubscriptionController::class, 'adminAllSubscriptions']);

        //project assignees

        Route::post('/update-project-assignees', [App\Http\Controllers\API\admin\ProjectController::class, 'updateProjectAssignees']);

        Route::post('/update-project-status', [App\Http\Controllers\API\admin\ProjectController::class, 'updateStatus']);

        //customer team
        Route::resource('/customer-team', App\Http\Controllers\API\admin\CustomerTeamController::class);


        //
        Route::get('/projects-with-members', [ProjectController::class, 'projectsWithMember']);


        //checklist notes
        Route::resource('/notes', App\Http\Controllers\API\admin\NoteController::class);
        Route::post('/create-bulk-notes', [App\Http\Controllers\API\admin\NoteController::class, 'bulkStore']);
        Route::post('/update-note-status', [App\Http\Controllers\API\admin\NoteController::class, 'updateStatus']);


    });


    Route::prefix('employee')->middleware('role:3')->group(function () {

        /*
         | Average hours/day for the employee's OWN work diary.
         |
         | Plain role:3 on purpose — NOT inside any employeeType group. Every
         | employee needs their own average; the controller rejects a request
         | for anyone else's id unless the caller is an admin or executive,
         | so widening the route doesn't widen what anyone can see.
         */
        Route::get('/summary/employee/{employeeId}/average', [SummaryController::class, 'employeeAverage']);


        Route::post('/pin-task-comment', [TaskCommentController::class, 'pinComment']);
        Route::post('/unpin-task-comment', [TaskCommentController::class, 'unpinComment']);

        Route::get('/stats', [App\Http\Controllers\API\DashboardController::class, 'employeeStats']);


        //Project with tasks and comments Module

        Route::resource('/project', App\Http\Controllers\API\employee\ProjectController::class);

        Route::get('/projects-with-tasks', [App\Http\Controllers\API\employee\ProjectController::class, 'projectsWithTasks']);


        // Project module
        Route::resource('/project-task', App\Http\Controllers\API\employee\ProjectTaskController::class);
        Route::resource('/task-assignee', App\Http\Controllers\API\employee\TaskAssigneeController::class);
        Route::post('/bulk-assign', [App\Http\Controllers\API\employee\TaskAssigneeController::class, 'bulkAssign']);
        Route::resource('/task-comment', App\Http\Controllers\API\employee\TaskCommentController::class);
        Route::get('/task-comment-with-customers', [App\Http\Controllers\API\employee\TaskCommentController::class, 'indexWithCustomer']);

        Route::post('/mark-comments-read', [App\Http\Controllers\API\employee\TaskCommentController::class, 'markAllAsRead']);
        Route::post('/mark-reply-comments-read', [App\Http\Controllers\API\employee\TaskCommentController::class, 'markAllRepliesAsRead']);
        Route::post('/change-project-task-order', [App\Http\Controllers\API\employee\ProjectTaskController::class, 'changeOrder']);
        Route::resource('/project-brief', App\Http\Controllers\API\employee\ProjectBriefController::class);
        Route::resource('/task-brief', App\Http\Controllers\API\employee\TaskBriefController::class);

        // User management
        Route::resource('/employee-user', App\Http\Controllers\API\employee\UserManagementController::class);
        Route::resource('/customer-user', App\Http\Controllers\API\employee\UserManagementController::class);
        Route::resource('/admin-user', App\Http\Controllers\API\employee\UserManagementController::class);

        //work session
        Route::resource('/work-session', App\Http\Controllers\API\employee\WorkSessionController::class);

        Route::resource('/other-work-session', App\Http\Controllers\API\admin\WorkSessionController::class);

        Route::resource('/screenshot', App\Http\Controllers\API\employee\ScreenshotController::class);
        Route::post('/manual-time', [App\Http\Controllers\API\employee\WorkSessionController::class, 'manualSession']);
        Route::post('/other-manual-time', [WorkSessionController::class, 'manualSession']);
        Route::get('/work-session/{id}/proof', [App\Http\Controllers\API\WorkSessionProofController::class, 'download'])->whereNumber('id');
        Route::get('/manual-time-limits', [App\Http\Controllers\API\WorkSessionProofController::class, 'limits']);
        Route::post('/stop-session', [App\Http\Controllers\API\employee\WorkSessionController::class, 'stop']);

        Route::post('/update-idle-time', [App\Http\Controllers\API\employee\ScreenshotController::class, 'upsertIdleTime']);

        //leaves 
        Route::resource('/leave-request', App\Http\Controllers\API\employee\LeaveRequestController::class);

        //other leaves 
        Route::resource('/other-leave-request', App\Http\Controllers\API\admin\LeaveRequestController::class);

        //project chats
        Route::resource('/project-chat', App\Http\Controllers\API\employee\ProjectChatController::class);

        Route::get('/project-chat-with-customers/{id}', [App\Http\Controllers\API\employee\ProjectChatController::class, 'showWithCustomer']);


        Route::post('/update-project-status', [App\Http\Controllers\API\admin\ProjectController::class, 'updateStatus']);

        //dashboard

        Route::post('/update-project-assignees', [App\Http\Controllers\API\admin\ProjectController::class, 'updateProjectAssignees']);

        Route::resource('/customer-team', App\Http\Controllers\API\admin\CustomerTeamController::class);

        Route::middleware('employeeType:Manager')->group(function () {
            //project assignees

            //  Route::post('/update-project-assignees', [App\Http\Controllers\API\admin\ProjectController::class, 'updateProjectAssignees']);

            //customer team
            // Route::resource('/customer-team', App\Http\Controllers\API\admin\CustomerTeamController::class);


            Route::post('/session-heartbeat', [App\Http\Controllers\API\employee\WorkSessionController::class, 'sessionHeartBeat']);



        });


        Route::middleware('employeeType:Supervisor')->group(function () {
            //project assignees

            // Route::post('/update-project-assignees', [App\Http\Controllers\API\admin\ProjectController::class, 'updateProjectAssignees']);

            //customer team
            // Route::resource('/customer-team', App\Http\Controllers\API\admin\CustomerTeamController::class);

            Route::post('/session-heartbeat', [App\Http\Controllers\API\employee\WorkSessionController::class, 'sessionHeartBeat']);
        });

        Route::middleware('employeeType:Executive')->group(function () {
            Route::post('/session-heartbeat', [App\Http\Controllers\API\employee\WorkSessionController::class, 'sessionHeartBeat']);

            /*
             | Summary / reports for Executives. Same controller as the admin
             | routes — executives are user_role = 3, so they can only reach
             | it through the `employee` prefix (see the payroll note below).
             */
            Route::get('/summary', [SummaryController::class, 'index']);

            /*
             | NOTE: /summary/employee/{id}/average is deliberately NOT
             | registered here. It already exists under the plain role:3
             | group above, and Laravel matches the FIRST registration for a
             | URI — so a copy here would shadow it and apply
             | employeeType:Executive to every employee, 403-ing anyone who
             | isn't an executive. Executives are role:3, so the route above
             | already covers them.
             */

            /*
             | Payroll & Salaries for Executives.
             |
             | Executives are user_role = 3 (there are no role 6/7 accounts in this
             | system), so they reach the API through the `employee` prefix, not
             | `admin`. This mirrors the same controller methods behind
             | /api/employee/* and is gated to employee_type = Executive, so no
             | ordinary employee, manager or internee can see company payroll.
             |
             | Employees' own payslips are further down, outside this group.
             */
            Route::get('/salary', [App\Http\Controllers\API\admin\SalaryController::class, 'index']);
            Route::get('/salary/{userId}', [App\Http\Controllers\API\admin\SalaryController::class, 'show']);
            Route::post('/salary/{userId}', [App\Http\Controllers\API\admin\SalaryController::class, 'setSalary']);
            Route::post('/salary/{userId}/details', [App\Http\Controllers\API\admin\SalaryController::class, 'updateDetails'])->whereNumber('userId');

            Route::get('/payroll', [App\Http\Controllers\API\admin\PayrollController::class, 'index']);
            Route::get('/payroll-report', [App\Http\Controllers\API\admin\PayrollController::class, 'report']);
            // Offboarding (admins and executives): schedule a departure, change dates, switch the account off.
            Route::get('/offboarding', [App\Http\Controllers\API\admin\OffboardingController::class, 'index']);
            Route::get('/offboarding/people', [App\Http\Controllers\API\admin\OffboardingController::class, 'people']);
            Route::get('/offboarding/preview', [App\Http\Controllers\API\admin\OffboardingController::class, 'preview']);
            Route::get('/offboarding/policy', [App\Http\Controllers\API\admin\OffboardingController::class, 'policy']);
            Route::post('/offboarding/process-due', [App\Http\Controllers\API\admin\OffboardingController::class, 'processDue']);
            Route::post('/offboarding', [App\Http\Controllers\API\admin\OffboardingController::class, 'store']);
            Route::get('/offboarding/{id}', [App\Http\Controllers\API\admin\OffboardingController::class, 'show'])->whereNumber('id');
            Route::put('/offboarding/{id}', [App\Http\Controllers\API\admin\OffboardingController::class, 'update'])->whereNumber('id');
            Route::post('/offboarding/{id}/cancel', [App\Http\Controllers\API\admin\OffboardingController::class, 'cancel'])->whereNumber('id');
            Route::post('/offboarding/{id}/remove-now', [App\Http\Controllers\API\admin\OffboardingController::class, 'removeNow'])->whereNumber('id');
            Route::post('/offboarding/{id}/reinstate', [App\Http\Controllers\API\admin\OffboardingController::class, 'reinstate'])->whereNumber('id');
            // Service providers (paid through payroll, no portal access) and the local-payout list.
            Route::get('/payroll-payees', [App\Http\Controllers\API\admin\PayrollPayeeController::class, 'index']);
            Route::post('/payroll-payees', [App\Http\Controllers\API\admin\PayrollPayeeController::class, 'store']);
            Route::put('/payroll-payees/{id}', [App\Http\Controllers\API\admin\PayrollPayeeController::class, 'update'])->whereNumber('id');
            Route::delete('/payroll-payees/{id}', [App\Http\Controllers\API\admin\PayrollPayeeController::class, 'destroy'])->whereNumber('id');
            // Payroll to-do notes: a checklist per payroll month (who completed what, undo, carry forward).
            Route::get('/payroll-todos', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'index']);
            Route::post('/payroll-todos', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'store']);
            Route::post('/payroll-todos/reorder', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'reorder']);
            Route::post('/payroll-todos/move', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'move']);
            Route::post('/payroll-todos/copy', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'copy']);
            Route::put('/payroll-todos/{id}', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'update'])->whereNumber('id');
            Route::delete('/payroll-todos/{id}', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'destroy'])->whereNumber('id');
            Route::post('/payroll-todos/{id}/toggle', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'toggle'])->whereNumber('id');
            Route::post('/payroll-todos/{id}/restore', [App\Http\Controllers\API\admin\PayrollTodoController::class, 'restore'])->whereNumber('id');
            Route::get('/payroll/{id}/local-payouts', [App\Http\Controllers\API\admin\PayrollPayoutController::class, 'show'])->whereNumber('id');
            Route::get('/payroll/{id}/hours-check', [App\Http\Controllers\API\admin\PayrollController::class, 'hoursCheck'])->whereNumber('id');
            Route::post('/payroll/{id}/local-payouts', [App\Http\Controllers\API\admin\PayrollPayoutController::class, 'send'])->whereNumber('id');
            Route::post('/payroll/generate', [App\Http\Controllers\API\admin\PayrollController::class, 'generate']);
            // Payroll approval requests (executives ask, admins decide - enforced in the controller).
            Route::post('/payroll/{id}/request-approval', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'requestApproval']);
            Route::get('/payroll/{id}/approval-requests', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'forRun']);
            Route::get('/payroll-approval-requests', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'pending']);
            Route::get('/payroll-approval-requests/{reqId}/pdf', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'pdf']);
            Route::post('/payroll-approval-requests/{reqId}/decide', [App\Http\Controllers\API\admin\PayrollApprovalController::class, 'decide']);

            // Payroll — advanced: bulk actions, one-click pay, month closing, audit trail, standing items.
            Route::post('/payroll/{id}/approve-and-pay', [App\Http\Controllers\API\admin\PayrollController::class, 'approveAndPay']);
            Route::post('/payroll/{id}/bulk', [App\Http\Controllers\API\admin\PayrollController::class, 'bulk']);
            Route::post('/payroll/{id}/adjustments', [App\Http\Controllers\API\admin\PayrollController::class, 'bulkAdjust']);
            Route::post('/payroll/{id}/sync', [App\Http\Controllers\API\admin\PayrollController::class, 'sync']);
            Route::post('/payroll/{id}/close', [App\Http\Controllers\API\admin\PayrollController::class, 'close']);
            Route::post('/payroll/{id}/reopen-period', [App\Http\Controllers\API\admin\PayrollController::class, 'reopenPeriod']);
            Route::get('/payroll/{id}/activity', [App\Http\Controllers\API\admin\PayrollController::class, 'activity']);
            Route::post('/payslip/{payslipId}/status', [App\Http\Controllers\API\admin\PayrollController::class, 'setStatus']);
            Route::get('/salary/{userId}/recurring', [App\Http\Controllers\API\admin\RecurringPayrollController::class, 'index']);
            Route::post('/salary/{userId}/recurring', [App\Http\Controllers\API\admin\RecurringPayrollController::class, 'store']);
            Route::post('/salary/{userId}/recurring/{itemId}', [App\Http\Controllers\API\admin\RecurringPayrollController::class, 'update']);
            Route::delete('/salary/{userId}/recurring/{itemId}', [App\Http\Controllers\API\admin\RecurringPayrollController::class, 'destroy']);

            Route::get('/payroll/{id}', [App\Http\Controllers\API\admin\PayrollController::class, 'show']);
            Route::post('/payroll/{id}/submit', [App\Http\Controllers\API\admin\PayrollController::class, 'submit']);
            Route::post('/payroll/{id}/approve', [App\Http\Controllers\API\admin\PayrollController::class, 'approve']);
            Route::post('/payroll/{id}/reopen', [App\Http\Controllers\API\admin\PayrollController::class, 'reopen']);
            Route::post('/payroll/{id}/cancel', [App\Http\Controllers\API\admin\PayrollController::class, 'cancel']);
            Route::post('/payroll/{id}/pay-all', [App\Http\Controllers\API\admin\PayrollController::class, 'markRunPaid']);

            Route::get('/payslip/{payslipId}', [App\Http\Controllers\API\admin\PayrollController::class, 'showPayslip']);
            Route::post('/payslip/{payslipId}', [App\Http\Controllers\API\admin\PayrollController::class, 'updatePayslip']);
            Route::post('/payslip/{payslipId}/item', [App\Http\Controllers\API\admin\PayrollController::class, 'addItem']);
            Route::delete('/payslip/{payslipId}/item/{itemId}', [App\Http\Controllers\API\admin\PayrollController::class, 'deleteItem']);
            Route::post('/payslip/{payslipId}/pay', [App\Http\Controllers\API\admin\PayrollController::class, 'markPaid']);
            Route::post('/payslip/{payslipId}/unpay', [App\Http\Controllers\API\admin\PayrollController::class, 'unmarkPaid']);
        });

        // Every employee can read THEIR OWN payslips (scoped to Auth::id() in the
        // controller). Deliberately named differently from the management routes
        // above so the two can never be confused.
        Route::get('/my-payslips', [App\Http\Controllers\API\employee\MyPayslipController::class, 'index']);
        Route::get('/my-payslips/{id}', [App\Http\Controllers\API\employee\MyPayslipController::class, 'show']);


        Route::get('/projects-with-members', [ProjectController::class, 'projectsWithMember']);


        Route::resource('/track-window', App\Http\Controllers\API\employee\TrackWindowController::class);

        //working hours
        Route::resource('/working-hours', App\Http\Controllers\API\admin\WorkingHourController::class);



        //checklist notes
        Route::resource('/notes', App\Http\Controllers\API\admin\NoteController::class);

        Route::post('/create-bulk-notes', [App\Http\Controllers\API\admin\NoteController::class, 'bulkStore']);

        Route::post('/update-note-status', [App\Http\Controllers\API\admin\NoteController::class, 'updateStatus']);

        Route::post('/session-heartbeat', [App\Http\Controllers\API\employee\WorkSessionController::class, 'sessionHeartBeat']);


        Route::get('/all-project-tasks', [App\Http\Controllers\API\employee\ProjectTaskController::class, 'allTasks']);

        Route::get('/all-tasks-chats', [App\Http\Controllers\API\employee\TaskCommentController::class, 'allTasksChats']);

        Route::get('/fetch-activity-logs/{id}', [App\Http\Controllers\API\employee\WorkSessionController::class, 'fetchActivityLogs']);

        Route::get('/all-tasks-chats', [App\Http\Controllers\API\employee\TaskCommentController::class, 'allTasksChats']);

        Route::get('/fetch-activity-logs/{id}', [App\Http\Controllers\API\employee\WorkSessionController::class, 'fetchActivityLogs']);

        // Internee rating module
        Route::get('/my-internees', [App\Http\Controllers\API\employee\InterneeRatingController::class, 'myInternees']);
        Route::get('/internee-rating-pending-check', [App\Http\Controllers\API\employee\InterneeRatingController::class, 'pendingCheck']);
        Route::resource('/internee-rating', App\Http\Controllers\API\employee\InterneeRatingController::class);

        // Weekly employee evaluations (reporting manager grades their team, per project).
        // Fixed paths only (no {id} route exists for this resource), so nothing can shadow them.
        Route::get('/evaluations/pending', [App\Http\Controllers\API\employee\EmployeeEvaluationController::class, 'pending']);
        Route::get('/evaluations/reportees', [App\Http\Controllers\API\employee\EmployeeEvaluationController::class, 'reportees']);
        Route::get('/evaluations/filters', [App\Http\Controllers\API\employee\EmployeeEvaluationController::class, 'filters']);
        Route::get('/evaluations', [App\Http\Controllers\API\employee\EmployeeEvaluationController::class, 'index']);
        Route::post('/evaluations', [App\Http\Controllers\API\employee\EmployeeEvaluationController::class, 'store']);

        // Tracker "week pulse" banner data (self only).
        Route::get('/work-pulse', [App\Http\Controllers\API\employee\WorkPulseController::class, 'show']);

        // Tracker "pick up where you left off": the tasks this person worked on lately (self only).
        Route::get('/recent-work', [App\Http\Controllers\API\employee\RecentWorkController::class, 'index']);

        // Home dashboard: month leaderboard, team, team leaves, evaluations (read-only).
        Route::get('/home-stats', [App\Http\Controllers\API\employee\HomeStatsController::class, 'show']);

        // Org chart (admins + executives only - enforced in the controller).
        Route::get('/org-chart/people', [App\Http\Controllers\API\OrgChartController::class, 'people']);
        Route::get('/org-chart/photo/{id}', [App\Http\Controllers\API\OrgChartController::class, 'photo']);
        Route::get('/org-charts', [App\Http\Controllers\API\OrgChartController::class, 'index']);
        Route::post('/org-charts', [App\Http\Controllers\API\OrgChartController::class, 'store']);
        Route::get('/org-charts/{id}', [App\Http\Controllers\API\OrgChartController::class, 'show']);
        Route::delete('/org-charts/{id}', [App\Http\Controllers\API\OrgChartController::class, 'destroy']);

        // Project managers of a first-level task (read for everyone; set by admin/executive — enforced in the controller).
        Route::get('/task-managers', [App\Http\Controllers\API\employee\TaskManagerController::class, 'index']);
        Route::post('/task-managers', [App\Http\Controllers\API\employee\TaskManagerController::class, 'update']);

        // Monthly manager/executive ratings: what I owe, submit, and my own (anonymous) result.
        Route::get('/manager-evaluations/pending', [App\Http\Controllers\API\employee\ManagerEvaluationController::class, 'pending']);
        Route::get('/manager-evaluations/my-score', [App\Http\Controllers\API\employee\ManagerEvaluationController::class, 'myScore']);
        Route::post('/manager-evaluations', [App\Http\Controllers\API\employee\ManagerEvaluationController::class, 'store']);

    });


    Route::prefix('customer')->middleware('role:4')->group(function () {

        Route::post('/pin-task-comment', [TaskCommentController::class, 'pinComment']);
        Route::post('/unpin-task-comment', [TaskCommentController::class, 'unpinComment']);


        Route::resource('/project-chat', App\Http\Controllers\API\customer\ProjectChatController::class);

        Route::resource('/project', App\Http\Controllers\API\customer\ProjectController::class);

        Route::get('/projects-with-tasks', [App\Http\Controllers\API\customer\ProjectController::class, 'projectsWithTasks']);

        Route::resource('/work-session', App\Http\Controllers\API\customer\WorkSessionController::class);
        Route::resource('/screenshot', App\Http\Controllers\API\customer\ScreenshotController::class);
        Route::resource('/project-task', App\Http\Controllers\API\customer\ProjectTaskController::class);

        Route::middleware('auth:sanctum')->prefix('subscription')->group(function () {
            Route::get('/', [App\Http\Controllers\API\customer\SubscriptionController::class, 'index']);
            Route::get('/active', [App\Http\Controllers\API\customer\SubscriptionController::class, 'getActive']);
            Route::post('/create', [App\Http\Controllers\API\customer\SubscriptionController::class, 'store']);
            Route::post('/cancel/{id}', [App\Http\Controllers\API\customer\SubscriptionController::class, 'cancel']);

            Route::post('/payment-intent', [App\Http\Controllers\API\customer\SubscriptionController::class, 'reatePaymentIntent']);

            Route::get('/billing-detail', [App\Http\Controllers\API\customer\SubscriptionController::class, 'getBillingDetail']);

            Route::post('/update-billing-detail', [App\Http\Controllers\API\customer\SubscriptionController::class, 'updateBillingDetail']);
        });


        Route::middleware('auth:sanctum')->prefix('payment-method')->group(function () {
            Route::post('/attach', [App\Http\Controllers\API\customer\PaymentMethodController::class, 'attach']);
            Route::get('/list', [App\Http\Controllers\API\customer\PaymentMethodController::class, 'list']);
            Route::post('/set-default', [App\Http\Controllers\API\customer\PaymentMethodController::class, 'setDefault']);
            Route::delete('/delete/{paymentMethodId}', [App\Http\Controllers\API\customer\PaymentMethodController::class, 'delete']);

        });

        //dashboard
        Route::get('/dashboard', [App\Http\Controllers\API\DashboardController::class, 'customerStats']);
        // Richer customer dashboard: aggregates for their own jobs only, and the Stripe subscription matched by email.
        Route::get('/dashboard/overview', [App\Http\Controllers\API\customer\CustomerDashboardController::class, 'overview']);
        Route::get('/dashboard/subscription', [App\Http\Controllers\API\customer\CustomerDashboardController::class, 'subscription']);
        Route::get('/dashboard/subscription/invoices', [App\Http\Controllers\API\customer\CustomerDashboardController::class, 'subscriptionInvoices']);

        //customer team
        Route::resource('/customer-team', App\Http\Controllers\API\customer\CustomerTeamController::class);


        Route::resource('/task-brief', App\Http\Controllers\API\employee\TaskBriefController::class);

        Route::resource('/task-comment', App\Http\Controllers\API\employee\TaskCommentController::class);

        Route::get('/task-comment-with-customers', [App\Http\Controllers\API\employee\TaskCommentController::class, 'indexWithCustomer']);


        //checklist notes
        Route::resource('/notes', App\Http\Controllers\API\admin\NoteController::class);
        Route::post('/create-bulk-notes', [App\Http\Controllers\API\admin\NoteController::class, 'bulkStore']);
        Route::post('/update-note-status', [App\Http\Controllers\API\admin\NoteController::class, 'updateStatus']);

    });


    Route::prefix('member')->middleware('role:5')->group(function () {

        Route::resource('/project-chat', App\Http\Controllers\API\customer\ProjectChatController::class);
        Route::resource('/project', App\Http\Controllers\API\customer\ProjectController::class);

        Route::get('/projects-with-tasks', [App\Http\Controllers\API\customer\ProjectController::class, 'projectsWithTasks']);

        Route::resource('/work-session', App\Http\Controllers\API\customer\WorkSessionController::class);
        Route::resource('/screenshot', App\Http\Controllers\API\customer\ScreenshotController::class);
        Route::resource('/project-task', App\Http\Controllers\API\customer\ProjectTaskController::class);

        //customer team
        Route::resource('/customer-team', App\Http\Controllers\API\customerteam\CustomerTeamController::class);
        Route::post('/update-team-status', [App\Http\Controllers\API\customerteam\CustomerTeamController::class, 'updateTeamStatus']);


        //checklist notes
        Route::resource('/notes', App\Http\Controllers\API\admin\NoteController::class);
        Route::post('/create-bulk-notes', [App\Http\Controllers\API\admin\NoteController::class, 'bulkStore']);
        Route::post('/update-note-status', [App\Http\Controllers\API\admin\NoteController::class, 'updateStatus']);


    });



});







// IT team feedback (everyone inside the portal except customers; the controller enforces who).
// "What's new" popups: which ones this person has already seen (so each shows once).
Route::prefix('announcements')->middleware('auth:sanctum')->group(function () {
    Route::get('/seen', [App\Http\Controllers\API\AnnouncementController::class, 'seen']);
    Route::post('/{key}/seen', [App\Http\Controllers\API\AnnouncementController::class, 'markSeen']);
});

// Recap 2026 - a person's own year in numbers. Off unless RECAP_ENABLED=true (test users only while RECAP_TEST_USER_IDS is set).
Route::get('/recap', [App\Http\Controllers\API\RecapController::class, 'show'])->middleware('auth:sanctum');

// HR "people who need attention" (HR Team + admins; the controller enforces it).
Route::prefix('hr-attention')->middleware('auth:sanctum')->group(function () {
    Route::get('/', [App\Http\Controllers\API\HrAttentionController::class, 'index']);
    Route::post('ai-overview', [App\Http\Controllers\API\HrAttentionController::class, 'aiOverview']);
    Route::get('{id}', [App\Http\Controllers\API\HrAttentionController::class, 'show'])->whereNumber('id');
    Route::post('{id}/followup', [App\Http\Controllers\API\HrAttentionController::class, 'followup'])->whereNumber('id');
    Route::post('{id}/unsnooze', [App\Http\Controllers\API\HrAttentionController::class, 'unsnooze'])->whereNumber('id');
    Route::post('{id}/ai', [App\Http\Controllers\API\HrAttentionController::class, 'ai'])->whereNumber('id');
});

Route::prefix('hr-feedback')->middleware('auth:sanctum')->group(function () {
    Route::get('status', [App\Http\Controllers\API\HrFeedbackController::class, 'status']);
    Route::post('skip', [App\Http\Controllers\API\HrFeedbackController::class, 'skip']);
    Route::post('submit', [App\Http\Controllers\API\HrFeedbackController::class, 'submit']);
    Route::get('results', [App\Http\Controllers\API\HrFeedbackController::class, 'teamResults']);
});

// Desktop tracker -> daily problem report (emailed to support once a night by tracker:error-digest).
Route::post('tracker-error-report', [App\Http\Controllers\API\TrackerErrorReportController::class, 'store'])->middleware('auth:sanctum');

Route::prefix('it-feedback')->middleware('auth:sanctum')->group(function () {
    Route::get('status', [App\Http\Controllers\API\ItFeedbackController::class, 'status']);
    Route::post('skip', [App\Http\Controllers\API\ItFeedbackController::class, 'skip']);
    Route::post('submit', [App\Http\Controllers\API\ItFeedbackController::class, 'submit']);
});

Route::prefix('chat')->middleware('auth:sanctum')->group(function () {
    Route::post('send', [ChatController::class, 'store']);
    Route::post('update/{id}', [ChatController::class, 'update']);
    Route::post('reaction', [ChatController::class, 'addReaction']);
    Route::post('remove-reaction', [ChatController::class, 'removeReaction']);
    Route::post('read-status', [ChatController::class, 'markRead']);
    Route::post('bulk-read-status', [ChatController::class, 'bulkMarkRead']);
    Route::get('conversations/{userId}', [ChatController::class, 'getConversation']);
    Route::get('unread-count', [ChatController::class, 'unreadCount']);
    Route::get('users-list', [ChatController::class, 'getChatUsersList']);
    Route::delete('delete/{id}', [ChatController::class, 'deleteMessage']);
});

// Chat v2 (web portal): smart inbox, groups, threads, pins/mutes, big files. Separate from the routes above,
// which the Android app uses and which are untouched. Every endpoint answers "not available yet" until the
// chat_v2 database update has been applied (System settings -> Update database).
Route::prefix('chat/v2')->middleware('auth:sanctum')->group(function () {
    $c = App\Http\Controllers\API\ChatV2Controller::class;
    $g = App\Http\Controllers\API\ChatGroupController::class;
    $f = App\Http\Controllers\API\ChatFileController::class;

    Route::get('status', [$c, 'status']);
    Route::get('inbox', [$c, 'inbox']);
    Route::get('conversation', [$c, 'conversation']);
    Route::get('search', [$c, 'search']);
    Route::get('task-chats', [\App\Http\Controllers\API\ChatTaskChatsController::class, 'mine']);
    Route::get('tags/search', [\App\Http\Controllers\API\ChatTagController::class, 'search']);
    Route::get('tags/{type}/{id}', [\App\Http\Controllers\API\ChatTagController::class, 'show'])->whereNumber('id');
    Route::get('messages/{id}/thread', [$c, 'thread']);
    Route::post('send', [$c, 'send']);
    Route::post('messages/{id}/edit', [$c, 'edit']);
    Route::post('read', [$c, 'read']);
    Route::post('settings', [$c, 'settings']);
    Route::post('ping', [$c, 'ping']);
    Route::get('insights/{userId}', [$c, 'insights']);

    Route::post('groups', [$g, 'store']);
    Route::get('groups/{id}', [$g, 'show']);
    Route::post('groups/{id}', [$g, 'update']);
    Route::delete('groups/{id}', [$g, 'destroy']);
    Route::post('groups/{id}/members', [$g, 'addMembers']);
    Route::delete('groups/{id}/members/{userId}', [$g, 'removeMember']);
    Route::post('groups/{id}/members/{userId}/role', [$g, 'setRole']);

    Route::post('uploads', [$f, 'init']);
    Route::post('uploads/thumb', [$f, 'thumb']);
    Route::post('attachments/{id}/variants', [$f, 'registerVariant'])->whereNumber('id');
    Route::get('uploads/{id}', [$f, 'status']);
    Route::post('uploads/{id}/chunk', [$f, 'chunk']);
    Route::delete('uploads/{id}', [$f, 'cancel']);
});

// Video calls & meetings (staff only). Everything answers "not available" until CALLS_ENABLED and the video_calls
// database update are in place. The signal-token route is also used by the time tracker (kind=tracker).
Route::prefix('calls')->middleware('auth:sanctum')->group(function () {
    $c = App\Http\Controllers\API\CallController::class;

    Route::get('status', [$c, 'status']);
    Route::get('signal-token', [$c, 'signalToken']);
    Route::get('active', [$c, 'active']);
    Route::get('history', [$c, 'history']);
    Route::post('/', [$c, 'store']);
    Route::get('{code}', [$c, 'show'])->where('code', '[a-z0-9-]{6,24}');
    Route::post('{code}/join', [$c, 'join'])->where('code', '[a-z0-9-]{6,24}');
    Route::post('{code}/decline', [$c, 'decline'])->where('code', '[a-z0-9-]{6,24}');
    Route::post('{code}/leave', [$c, 'leave'])->where('code', '[a-z0-9-]{6,24}');
    Route::post('{code}/invite', [$c, 'invite'])->where('code', '[a-z0-9-]{6,24}');
    Route::post('{code}/end', [$c, 'end'])->where('code', '[a-z0-9-]{6,24}');
    Route::post('{code}/control', [$c, 'control'])->where('code', '[a-z0-9-]{6,24}');
    Route::post('{code}/recording/stop', [$c, 'stopRecording'])->where('code', '[a-z0-9-]{6,24}');
    Route::delete('{code}', [$c, 'deleteMeeting'])->where('code', '[a-z0-9-]{6,24}');
    Route::delete('{code}/recording', [$c, 'deleteRecording'])->where('code', '[a-z0-9-]{6,24}');
    Route::get('{code}/recording', [$c, 'recording'])->where('code', '[a-z0-9-]{6,24}');
});

// Meetings you create (instant or scheduled, with a link anybody can open). Team members and customers can both host.
Route::prefix('meetings')->middleware('auth:sanctum')->group(function () {
    $c = App\Http\Controllers\API\MeetingController::class;
    Route::get('/', [$c, 'index']);
    Route::post('/', [$c, 'store']);
    Route::put('{code}', [$c, 'update'])->where('code', '[a-z0-9-]{6,24}');
    Route::post('{code}/cancel', [$c, 'cancel'])->where('code', '[a-z0-9-]{6,24}');
    Route::post('{code}/invite', [$c, 'invite'])->where('code', '[a-z0-9-]{6,24}');
});

// The public side of a meeting link: no login needed (a signed-in person is recognised if a token is sent).
Route::prefix('meet')->group(function () {
    $c = App\Http\Controllers\API\MeetController::class;
    Route::get('{code}', [$c, 'info'])->where('code', '[a-z0-9-]{6,24}')->middleware('throttle:90,1');
    Route::post('{code}/join', [$c, 'join'])->where('code', '[a-z0-9-]{6,24}')->middleware('throttle:30,1');
});

// Hiring board (admins, executives and the HR team - checked inside the controller). Answers 503 until the
// hiring_core database update has been applied.
Route::prefix('hiring')->middleware('auth:sanctum')->group(function () {
    $c = App\Http\Controllers\API\HiringController::class;

    Route::get('bootstrap', [$c, 'bootstrap']);
    Route::get('board', [$c, 'board']);
    Route::put('settings', [$c, 'saveSettings']);

    Route::post('candidates', [$c, 'store']);
    Route::get('candidates/{id}', [$c, 'show'])->whereNumber('id');
    Route::put('candidates/{id}', [$c, 'update'])->whereNumber('id');
    Route::delete('candidates/{id}', [$c, 'destroy'])->whereNumber('id');
    Route::post('candidates/{id}/move', [$c, 'move'])->whereNumber('id');
    Route::post('candidates/{id}/archive', [$c, 'archive'])->whereNumber('id');
    Route::post('candidates/{id}/restore', [$c, 'restore'])->whereNumber('id');
    Route::post('candidates/{id}/notes', [$c, 'addNote'])->whereNumber('id');
    Route::delete('candidates/{id}/notes/{noteId}', [$c, 'deleteNote'])->whereNumber(['id', 'noteId']);
    Route::post('candidates/{id}/files', [$c, 'uploadFile'])->whereNumber('id');
    Route::get('candidates/{id}/files/{fileId}', [$c, 'downloadFile'])->whereNumber(['id', 'fileId']);
    Route::delete('candidates/{id}/files/{fileId}', [$c, 'deleteFile'])->whereNumber(['id', 'fileId']);

    // Interviews: plan, change, cancel, finish (HR / admins / executives; the interviewer may open and finish theirs).
    $iv = App\Http\Controllers\API\HiringInterviewController::class;
    Route::get('interviews', [$iv, 'index']);
    Route::get('my-interviews', [$iv, 'mine']);
    Route::get('interviews/{id}', [$iv, 'show'])->whereNumber('id');
    Route::put('interviews/{id}', [$iv, 'update'])->whereNumber('id');
    Route::post('interviews/{id}/cancel', [$iv, 'cancel'])->whereNumber('id');
    Route::post('interviews/{id}/no-show', [$iv, 'noShow'])->whereNumber('id');
    Route::post('interviews/{id}/complete', [$iv, 'complete'])->whereNumber('id');
    Route::post('candidates/{id}/interviews', [$iv, 'store'])->whereNumber('id');

    // The interview room, for the signed-in team: enter directly, and HR watches the recording.
    $rm = App\Http\Controllers\API\HiringRoomController::class;
    Route::post('interviews/{id}/join', [$rm, 'staffJoin'])->whereNumber('id');
    Route::get('interviews/{id}/recording', [$rm, 'recording'])->whereNumber('id');

    // One-click "add to the team" for a hired candidate (creates the account, emails the login + guide).
    $ob = App\Http\Controllers\API\HiringOnboardController::class;
    Route::get('onboarding/options', [$ob, 'options']);
    Route::post('candidates/{id}/onboard', [$ob, 'onboard'])->whereNumber('id');

    Route::post('categories', [$c, 'saveCategory']);
    Route::put('categories/{id}', [$c, 'saveCategory'])->whereNumber('id');
    Route::get('questions', [$c, 'questions']);
    Route::post('questions', [$c, 'saveQuestion']);
    Route::put('questions/{id}', [$c, 'saveQuestion'])->whereNumber('id');
    Route::delete('questions/{id}', [$c, 'deleteQuestion'])->whereNumber('id');
    Route::get('criteria', [$c, 'criteria']);
    Route::post('criteria', [$c, 'saveCriterion']);
    Route::put('criteria/{id}', [$c, 'saveCriterion'])->whereNumber('id');
});

// Calendar sync (Google / Outlook): every signed-in person connects their own calendar and chooses what is added.
Route::prefix('calendar')->middleware('auth:sanctum')->group(function () {
    $c = App\Http\Controllers\API\CalendarController::class;
    Route::get('status', [$c, 'status']);
    Route::post('{provider}/connect', [$c, 'connect'])->where('provider', 'google|outlook');
    Route::put('connections/{id}', [$c, 'update'])->whereNumber('id');
    Route::post('connections/{id}/sync', [$c, 'sync'])->whereNumber('id');
    Route::delete('connections/{id}', [$c, 'destroy'])->whereNumber('id');
});
// Google / Microsoft send the person back here after they agree (no login header possible; the signed state proves who).
Route::get('calendar/callback/{provider}', [App\Http\Controllers\API\CalendarController::class, 'callback'])->where('provider', 'google|outlook')->middleware('throttle:30,1');

// The interview room for people WITHOUT a login: the candidate and an interviewer from outside, each with a private
// link. Joining and uploading answer only to the secret in the link (and, for outsiders, the emailed access code).
Route::prefix('hiring/join')->group(function () {
    $rm = App\Http\Controllers\API\HiringRoomController::class;
    Route::middleware('throttle:90,1')->group(function () use ($rm) {
        Route::get('{token}', [$rm, 'info'])->where('token', '[A-Za-z0-9]{20,48}');
        Route::post('{token}', [$rm, 'join'])->where('token', '[A-Za-z0-9]{20,48}');
        Route::post('{token}/files/start', [$rm, 'uploadStart'])->where('token', '[A-Za-z0-9]{20,48}');
    });
    // a big file is many parts; each part is one request
    Route::put('{token}/files/chunk', [$rm, 'uploadChunk'])->where('token', '[A-Za-z0-9]{20,48}')->middleware('throttle:900,1');
});

// Inside the room: the interviewer's marking panel. Authorised by the signed pass the room hands out when joining.
Route::prefix('hiring/room/{id}')->middleware('throttle:300,1')->whereNumber('id')->group(function () {
    $rm = App\Http\Controllers\API\HiringRoomController::class;
    Route::get('panel', [$rm, 'panel']);
    Route::put('grades', [$rm, 'grade']);
    Route::put('questions', [$rm, 'markQuestion']);
    Route::put('summary', [$rm, 'draft']);
    Route::post('end', [$rm, 'end']);
});

// The preview picture of a recording: a signed, expiring link (an <img> cannot send a login header).
Route::get('calls/{code}/thumb', [App\Http\Controllers\API\CallController::class, 'thumb'])
    ->name('calls.thumb')->middleware('signed:relative')->where('code', '[a-z0-9-]{6,24}');

// Call server -> portal (no user login; each checks its own secret / signature).
Route::post('livekit/webhook', [App\Http\Controllers\API\CallInternalController::class, 'webhook']);
Route::middleware('throttle:60,1')->prefix('internal/calls/recording')->group(function () {
    Route::post('plan', [App\Http\Controllers\API\CallInternalController::class, 'plan']);
    Route::post('upload-session', [App\Http\Controllers\API\CallInternalController::class, 'uploadSession']);
    Route::post('complete', [App\Http\Controllers\API\CallInternalController::class, 'complete']);
    Route::get('needs-thumb', [App\Http\Controllers\API\CallInternalController::class, 'needsThumb']);
    Route::post('thumb', [App\Http\Controllers\API\CallInternalController::class, 'saveThumb']);
    Route::post('failed', [App\Http\Controllers\API\CallInternalController::class, 'recordingFailed']);
});

// Archilens add-in (Revit). 404 until ARCHILENS_ENABLED=true. Own tokens (alat_...), not the portal login.
Route::prefix('v1/archilens')->middleware('archilens.enabled')->group(function () {
    $c = App\Http\Controllers\API\Archilens\AddinController::class;
    Route::post('auth/device', [$c, 'device'])->middleware('throttle:20,1');
    Route::post('auth/token', [$c, 'token'])->middleware('throttle:60,1');
    Route::post('auth/refresh', [$c, 'refresh'])->middleware('throttle:30,1');
    Route::get('client-config', [$c, 'clientConfig'])->middleware('throttle:60,1');
    Route::middleware(['archilens.auth', 'throttle:120,1'])->group(function () use ($c) {
        Route::post('auth/logout', [$c, 'logout']);
        Route::get('me', [$c, 'me']);
        Route::get('usage', [$c, 'usage']);
        Route::post('runs', [$c, 'startRun']);
        Route::post('runs/{run_id}/finish', [$c, 'finishRun']);
    });
});
// AI gateway on the VPS -> portal (shared secret ARCHILENS_GATEWAY_SECRET).
Route::middleware('throttle:600,1')->prefix('internal/archilens/gateway')->group(function () {
    Route::post('authorize', [App\Http\Controllers\API\Archilens\GatewayController::class, 'authorizeCall']);
    Route::post('usage', [App\Http\Controllers\API\Archilens\GatewayController::class, 'usage']);
});

// ArchX live classes -> OneDrive gateway(shared secret; recordings of classes only, never meetings).
Route::middleware('throttle:60,1')->prefix('internal/classes')->group(function () {
    Route::post('upload-session', [App\Http\Controllers\API\ClassStorageController::class, 'uploadSession']);
    Route::post('url', [App\Http\Controllers\API\ClassStorageController::class, 'url']);
    Route::post('delete', [App\Http\Controllers\API\ClassStorageController::class, 'delete']);
});

// Job (project) chat and task comments: reactions + file links for the web portal (additive; the old endpoints are untouched).
Route::prefix('thread')->middleware('auth:sanctum')->group(function () {
    Route::get('extras', [App\Http\Controllers\API\ThreadController::class, 'extras']);
    Route::post('reaction', [App\Http\Controllers\API\ThreadController::class, 'react']);
    Route::get('unread', [App\Http\Controllers\API\ThreadController::class, 'unread']);
    Route::post('read', [App\Http\Controllers\API\ThreadController::class, 'markRead']);
    Route::get('people', [App\Http\Controllers\API\ThreadController::class, 'people']);
    Route::post('attach', [App\Http\Controllers\API\ThreadController::class, 'attach']);
    Route::post('mention', [App\Http\Controllers\API\ThreadController::class, 'mention']);
    Route::get('tasks', [App\Http\Controllers\API\ThreadController::class, 'tasks']);
    Route::get('task/{id}', [App\Http\Controllers\API\ThreadController::class, 'task'])->whereNumber('id');
});
Route::get('thread/files/{kind}/{att}', [App\Http\Controllers\API\ThreadController::class, 'file'])
    ->name('thread.file')->whereNumber('att')->middleware('signed:relative');

// Signed, expiring links (made by ChatCore::fileUrl / the group list) - <img> and the PDF viewer cannot send a login header.
Route::get('chat/v2/files/{attachment}', [App\Http\Controllers\API\ChatFileController::class, 'file'])
    ->name('chat.v2.file')->middleware('signed:relative');
Route::get('chat/v2/groups/{group}/avatar', [App\Http\Controllers\API\ChatGroupController::class, 'avatar'])
    ->name('chat.v2.groupavatar')->middleware('signed:relative');



//Route::get('/logout-other/{id}', [App\Http\Controllers\API\AuthController::class, 'logoutOtherUser']);


Route::get('/test-data', [ProjectController::class, 'testData']);

Route::get('/tracker-version', [App\Http\Controllers\API\DashboardController::class, 'trackerVersion']);

// Read-only staff roster for archilance.net (hides people from the public site when their account is deleted here).
// Closed (404) until SITE_SYNC_KEY is set in .env; needs the same key in the X-Site-Sync-Key header. See SiteSyncController.
Route::get('/site-sync/roster', [App\Http\Controllers\API\SiteSyncController::class, 'roster'])->middleware('throttle:30,1');


// Inbox Glance (Android widget for Upwork unread messages). The phone identifies itself with a private device key.
// Everything answers 404 until UPWORK_WIDGET_ENABLED=true and the "upwork_widget" database update is applied.
Route::prefix('upwork-widget')->middleware('throttle:120,1')->group(function () {
    Route::post('connect', [App\Http\Controllers\API\UpworkWidgetController::class, 'connect'])->middleware('throttle:20,1');
    Route::get('unread', [App\Http\Controllers\API\UpworkWidgetController::class, 'unread']);
    Route::post('device', [App\Http\Controllers\API\UpworkWidgetController::class, 'update']);
    Route::post('push-test', [App\Http\Controllers\API\UpworkWidgetController::class, 'pushTest'])->middleware('throttle:10,1');
    Route::delete('disconnect', [App\Http\Controllers\API\UpworkWidgetController::class, 'disconnect']);
});
