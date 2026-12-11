<?php

namespace App\Http\Controllers\API\admin;

use App\Http\Controllers\Controller;
use App\Models\PayrollPayee;
use App\Models\Payslip;
use App\Models\SalaryProfile;
use App\Models\SalaryRevision;
use App\Models\User;
use App\Support\PayrollAccess;
use App\Support\PayrollSchema;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Salaries: who earns what, the history of how it changed, and each person's
 * payment record.
 *
 * ── SCOPE ───────────────────────────────────────────────────────────────────
 * The roster is the employee roster (users.user_role = 3) plus the active service providers (outside people /
 * companies paid through payroll without a portal account). Customers, customer team members and admins can never
 * appear, because they are never selected. Test accounts (PayrollAccess::testUserIds) never appear at all.
 *
 * Every employee row carries a `bucket` for the chosen month:
 *   payroll   - on that month's payroll (the PRIMARY list, and the only people the summary tiles count)
 *   outsource - Outsource department staff: not on the monthly payroll, shown under their own filter
 *   former    - left (offboarded / deleted) before that month began: shown under the "Left" filter only
 * Someone who was offboarded or deleted DURING the month is still `payroll` for that month (paid up to their last day).
 * The screen filters the buckets itself, so switching filter needs no new request.
 *
 * ── WHO SEES WHOSE SALARY ───────────────────────────────────────────────────
 * See PayrollAccess: executives' salaries are visible only to admins and to the people listed in
 * PAYROLL_FULL_VIEW_USER_IDS (the accountant). Everyone else gets the roster without them, and a direct request for
 * one of them is refused.
 *
 * ── CURRENCY ────────────────────────────────────────────────────────────────
 * Each salary profile has its own currency (PKR by default, USD for people paid in dollars). Money is never added
 * across currencies: totals are returned per currency.
 */
class SalaryController extends Controller
{
    /** Employee + service-provider roster, salary and payment summary, in a fixed number of queries. */
    public function index(Request $request)
    {
        $monthStart = $this->monthStart($request->input('month'));
        $hidden = PayrollAccess::hiddenUserIds();

        // Everyone who could ever appear, including former staff (they sit in the "former" bucket, off the primary list).
        $users = User::withTrashed()->where('user_role', 3)
            ->when($hidden, fn ($q) => $q->whereNotIn('id', $hidden))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%' . trim((string) $request->input('search')) . '%';
                $q->where(function ($w) use ($like) {
                    $w->where('name', 'like', $like)->orWhere('email', 'like', $like);
                });
            })
            ->when($request->filled('employee_team'), fn ($q) => $q->where('employee_team', $request->input('employee_team')))
            ->when($request->filled('employee_type'), fn ($q) => $q->where('employee_type', $request->input('employee_type')))
            ->orderBy('name')
            ->get(array_merge(['id', 'name', 'email', 'profile_pic', 'employee_type', 'employee_team', 'joining_date', 'contract_status', 'deleted_at'], PayrollSchema::has('users', 'hire_end_date') ? ['hire_end_date'] : []));

        // Last day each person is paid for (offboarding record, else the deleted account's end date). Anyone whose last day
        // (or account deletion) was before the chosen month is "former" for it; a future last day shows as "leaving".
        $generator = app(\App\Services\PayrollGenerator::class);
        $lastDays = [];
        $bucket = [];
        foreach ($users as $u) {
            $last = $generator->lastDay($u);
            $lastDays[$u->id] = $last;
            $deletedEarlier = $u->deleted_at && Carbon::parse($u->deleted_at)->lt($monthStart);
            $bucket[$u->id] = ($deletedEarlier || ($last && $last->lt($monthStart)))
                ? 'former'
                : (\App\Services\PayrollGenerator::isOutsource($u) ? 'outsource' : 'payroll');
        }

        // Service providers: only when the table exists, and never when the list is narrowed to a staff team / type.
        $payees = collect();
        if (PayrollSchema::table('payroll_payees') && !$request->filled('employee_team') && !$request->filled('employee_type')) {
            $payees = PayrollPayee::query()
                ->when($request->filled('search'), function ($q) use ($request) {
                    $like = '%' . trim((string) $request->input('search')) . '%';
                    $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('company', 'like', $like)->orWhere('email', 'like', $like));
                })
                ->orderBy('name')
                ->get();
        }

        $ids = $users->pluck('id')->merge($payees->map(fn ($p) => $p->virtualId()))->all();

        $profiles = SalaryProfile::whereIn('user_id', $ids)->get()->keyBy('user_id');

        // Lifetime paid + last payment date, one grouped query rather than per-user.
        $paidTotals = Payslip::whereIn('user_id', $ids)
            ->where('status', 'Paid')
            ->selectRaw('user_id, SUM(net_amount) AS total_paid, MAX(paid_at) AS last_paid_at, COUNT(*) AS payments')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        // This month's slip, if payroll has been generated for it.
        $thisMonth = Payslip::whereIn('user_id', $ids)
            ->whereDate('period_month', $monthStart)
            ->get(['id', 'user_id', 'status', 'net_amount', 'payroll_run_id', 'paid_at'])
            ->keyBy('user_id');

        $row = function ($id, array $who) use ($profiles, $paidTotals, $thisMonth) {
            $profile = $profiles->get($id);
            $paid    = $paidTotals->get($id);
            $slip    = $thisMonth->get($id);

            return $who + [
                'user_id'          => $id,
                'monthly_salary'   => $profile ? (float) $profile->monthly_salary : null,
                'currency'         => $profile->currency ?? 'PKR',
                'salary_status'    => $profile->status ?? null,
                'effective_from'   => optional($profile)->effective_from,
                'payment_method'   => $profile->payment_method ?? null,
                'payment_account'  => $profile->payment_reference ?? null,
                'payout_route'     => $profile->payout_route ?? 'payoneer',
                'has_salary'       => (bool) ($profile && (float) $profile->monthly_salary > 0),

                'total_paid'       => $paid ? (float) $paid->total_paid : 0.0,
                'payments_count'   => $paid ? (int) $paid->payments : 0,
                'last_paid_at'     => $paid->last_paid_at ?? null,

                // "Not Generated" is a real, meaningful state here — it is the
                // difference between "we haven't run payroll" and "we ran it and
                // haven't paid them", which the finance team needs to tell apart.
                'current_month_status' => $slip->status ?? 'Not Generated',
                'current_month_net'    => $slip ? (float) $slip->net_amount : null,
                'current_payslip_id'   => $slip->id ?? null,
            ];
        };

        $staffRows = $users->map(fn ($user) => $row($user->id, [
            'kind'             => 'employee',
            'name'             => $user->name,
            'email'            => $user->email,
            'profile_pic'      => $user->profile_pic,
            'employee_type'    => $user->employee_type,
            'employee_team'    => $user->employee_team,
            'joining_date'     => $user->joining_date,
            'contract_status'  => (int) ($user->contract_status ?? 1),
            'left_on'          => ($lastDays[$user->id] ?? null) ? $lastDays[$user->id]->toDateString() : null,
            'leaving'          => ($lastDays[$user->id] ?? null) ? $lastDays[$user->id]->gte(Carbon::today()) : false,
            'bucket'           => $bucket[$user->id],
            'is_outsource'     => \App\Services\PayrollGenerator::isOutsource($user),
            'deleted'          => (bool) $user->deleted_at,
            // for the "Edit details" window
            'hire_end_date'    => !empty($user->hire_end_date) ? substr((string) $user->hire_end_date, 0, 10) : null,
            'offboarding_last_day' => ($o = \App\Models\Offboarding::forUser((int) $user->id)) && $o->last_working_day ? $o->last_working_day->toDateString() : null,
        ]));

        $providerRows = $payees->map(fn ($p) => $row($p->virtualId(), [
            'kind'             => 'provider',
            'payee_id'         => (int) $p->id,
            'name'             => $p->name,
            'company'          => $p->company,
            'email'            => $p->email,
            'phone'            => $p->phone,
            'country'          => $p->country,
            'profile_pic'      => null,
            'employee_type'    => 'Service provider',
            'employee_team'    => $p->category ?: 'Service providers',
            'category'         => $p->category,
            'provider_status'  => $p->status,
            'notes'            => $p->notes,
            'joining_date'     => null,
            'contract_status'  => 1,
            'bucket'           => 'payroll',
            'is_outsource'     => false,
            'deleted'          => false,
        ]));

        $rows = $staffRows->concat($providerRows)->values();

        // The tiles describe the month's actual payroll: only the primary list, never outsource or former staff, and never
        // a salary that is On Hold / Inactive (they stay listed, with their badge, but are not paid through payroll).
        $primary = $rows->where('bucket', 'payroll');
        $isHeld = fn ($r) => !in_array($r['salary_status'] ?? null, [null, 'Active'], true);
        $onHold = $primary->filter($isHeld);
        $primary = $primary->reject($isHeld);
        $primaryStaff = $staffRows->where('bucket', 'payroll')->reject($isHeld);

        // Money is added per currency, never across currencies.
        $active = $primary->where('salary_status', 'Active');
        $monthlyTotals = $active->groupBy('currency')
            ->map(fn ($g, $cur) => ['currency' => $cur, 'total' => round((float) $g->sum('monthly_salary'), 2), 'people' => $g->count()])
            ->values();
        $pkr = $monthlyTotals->firstWhere('currency', 'PKR');

        return response()->json([
            'data'       => $rows,
            'month'      => $monthStart->toDateString(),
            'restricted' => PayrollAccess::restricted(),
            'summary'    => [
                'employees'        => $primaryStaff->count(),
                'providers'        => $providerRows->count(),
                'with_salary'      => $primary->where('has_salary', true)->count(),
                'missing_salary'   => $primary->where('has_salary', false)->count(),
                'monthly_total'    => $pkr['total'] ?? 0,
                'monthly_totals'   => $monthlyTotals,
                'paid_this_month'  => $primary->where('current_month_status', 'Paid')->count(),
                'lifetime_paid'    => round($primary->where('currency', 'PKR')->sum('total_paid'), 2),
                'local_route'      => $active->where('payout_route', 'local')->count(),
                'on_hold'          => $onHold->count(),
                // for the filter chips
                'outsource'        => $staffRows->where('is_outsource', true)->count(),
                'former'           => $staffRows->where('bucket', 'former')->count(),
            ],
        ]);
    }

    /** One person: current arrangement, full revision history, payment history. */
    public function show($userId)
    {
        PayrollAccess::guard($userId);

        if (PayrollPayee::isVirtual($userId)) {
            $payee = $this->payeeOrFail($userId);
            $who = [
                'id'            => $payee->virtualId(),
                'kind'          => 'provider',
                'payee_id'      => (int) $payee->id,
                'name'          => $payee->name,
                'company'       => $payee->company,
                'email'         => $payee->email,
                'phone'         => $payee->phone,
                'country'       => $payee->country,
                'profile_pic'   => null,
                'employee_type' => 'Service provider',
                'employee_team' => $payee->category,
                'joining_date'  => null,
                'status'        => $payee->status,
                'notes'         => $payee->notes,
            ];
            $targetId = $payee->virtualId();
        } else {
            $user = User::withTrashed()->where('user_role', 3)->findOrFail($userId);
            $who = [
                'id'            => $user->id,
                'kind'          => 'employee',
                'name'          => $user->name,
                'email'         => $user->email,
                'profile_pic'   => $user->profile_pic,
                'employee_type' => $user->employee_type,
                'employee_team' => $user->employee_team,
                'joining_date'  => $user->joining_date,
            ];
            $targetId = $user->id;
        }

        $profile   = SalaryProfile::where('user_id', $targetId)->first();
        $revisions = SalaryRevision::with('creator:id,name')
            ->where('user_id', $targetId)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->get();

        $payslips = Payslip::with('items')
            ->where('user_id', $targetId)
            ->orderByDesc('period_month')
            ->get();

        return response()->json([
            'user'      => $who,
            'profile'   => $profile,
            'revisions' => $revisions,
            'payslips'  => $payslips,
            'totals'    => [
                'lifetime_paid' => round((float) $payslips->where('status', 'Paid')->sum('net_amount'), 2),
                'payments'      => $payslips->where('status', 'Paid')->count(),
                'last_paid_at'  => $payslips->where('status', 'Paid')->max('paid_at'),
            ],
        ]);
    }

    /**
     * Set or adjust someone's salary.
     *
     * Profile update and history entry are written in ONE transaction: a salary
     * that changed without leaving a revision behind would silently break the
     * audit trail this module exists to provide.
     *
     * Already-issued payslips are deliberately NOT touched — they carry their own
     * copy of the figure. A raise applies to payroll generated from here on.
     */
    public function setSalary(Request $request, $userId)
    {
        PayrollAccess::guard($userId);

        if (PayrollPayee::isVirtual($userId)) {
            $target = $this->payeeOrFail($userId)->virtualId();
        } else {
            $target = User::where('user_role', 3)->findOrFail($userId)->id;
        }

        $data = $request->validate([
            'monthly_salary'    => 'required|numeric|min:0|max:999999999',
            'effective_from'    => 'nullable|date',
            'reason'            => 'nullable|string|max:1000',
            'currency'          => ['nullable', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'status'            => 'nullable|in:Active,On Hold,Inactive',
            'payment_method'    => 'nullable|string|max:120',
            'payment_reference' => 'nullable|string|max:190',
            'payout_route'      => 'nullable|in:payoneer,local',
            'notes'             => 'nullable|string|max:2000',
        ]);
        if (isset($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }

        $effectiveFrom = isset($data['effective_from'])
            ? Carbon::parse($data['effective_from'])->startOfDay()
            : Carbon::today();

        $newAmount = round((float) $data['monthly_salary'], 2);

        $profile = DB::transaction(function () use ($target, $data, $newAmount, $effectiveFrom) {
            $profile  = SalaryProfile::where('user_id', $target)->first();
            $previous = $profile ? (float) $profile->monthly_salary : null;

            if (!$profile) {
                $profile = new SalaryProfile([
                    'user_id'    => $target,
                    'created_by' => Auth::id(),
                ]);
            }

            $profile->monthly_salary = $newAmount;
            $profile->currency       = $data['currency'] ?? $profile->currency ?? 'PKR';
            $profile->status         = $data['status'] ?? $profile->status ?? 'Active';
            $profile->effective_from = $effectiveFrom;
            $profile->updated_by     = Auth::id();
            foreach (['payment_method', 'payment_reference', 'notes'] as $field) {
                if (array_key_exists($field, $data)) {
                    $profile->{$field} = $data[$field];
                }
            }
            // The payout route only exists once the database update has been applied; before that it is ignored.
            if (array_key_exists('payout_route', $data) && PayrollSchema::has('salary_profiles', 'payout_route')) {
                $profile->payout_route = $data['payout_route'];
            }
            $profile->save();

            // Only record a revision when the figure actually moved — re-saving
            // payment details shouldn't litter the history with no-op entries.
            if ($previous === null || abs($previous - $newAmount) > 0.001) {
                SalaryRevision::create([
                    'user_id'         => $target,
                    'previous_amount' => $previous,
                    'new_amount'      => $newAmount,
                    'change_amount'   => $previous === null ? 0 : round($newAmount - $previous, 2),
                    'type'            => $this->revisionType($previous, $newAmount),
                    'effective_from'  => $effectiveFrom,
                    'reason'          => $data['reason'] ?? null,
                    'created_by'      => Auth::id(),
                ]);
            }

            return $profile;
        });

        // A salary put On Hold (or Inactive) comes out of every payroll that is not closed yet; set Active again, it goes back.
        app(\App\Services\PayrollGenerator::class)->syncHoldState((int) $target, Auth::id());

        return response()->json([
            'message' => 'Salary updated.',
            'data'    => $profile->fresh(),
        ]);
    }

    /**
     * Edit an employee's NAME, JOINING DATE (hire start) and HIRE END DATE from the Salaries table.
     *
     * Built so it cannot be done by accident: only the fields sent are touched; `preview=1` changes nothing and returns what
     * the edit would do to the chosen month's payslip (days and amount, before -> after) so the screen can show it BEFORE
     * saving; every change is written to the payroll activity log; and the response carries the previous values so the screen
     * can offer an Undo. After a save, the person's unpaid payslips in open runs are brought up to date at once.
     *
     * Rules: employees only (service providers have their own window); a joining date cannot be cleared (proration and leave
     * years depend on it); the end date cannot be before the start; and the end date is read-only while an Offboarding is in
     * force for the person (the Offboarding's last working day is what payroll uses, so it must be changed there).
     */
    public function updateDetails(Request $request, $userId)
    {
        PayrollAccess::guard($userId);

        if (PayrollPayee::isVirtual($userId)) {
            return response()->json(['message' => 'Service providers are edited from their own Details window.'], 422);
        }

        $user = User::withTrashed()->where('user_role', 3)->findOrFail($userId);
        $hasEnd = PayrollSchema::has('users', 'hire_end_date');

        $data = $request->validate([
            'name'          => 'sometimes|required|string|min:2|max:120',
            'joining_date'  => 'sometimes|required|date|after:1990-01-01|before:' . Carbon::today()->addYears(2)->toDateString(),
            'hire_end_date' => 'sometimes|nullable|date|after:1990-01-01|before:' . Carbon::today()->addYears(5)->toDateString(),
            'month'         => 'nullable|date',
            'preview'       => 'sometimes|boolean',
        ]);

        $day = fn ($v) => $v ? substr((string) $v, 0, 10) : null;
        $current = [
            'name'          => (string) $user->name,
            'joining_date'  => $day($user->joining_date),
            'hire_end_date' => $hasEnd ? $day($user->hire_end_date ?? null) : null,
        ];
        $next = $current;
        if (array_key_exists('name', $data)) {
            $next['name'] = trim((string) preg_replace('/\s+/u', ' ', $data['name']));
        }
        if (array_key_exists('joining_date', $data)) {
            $next['joining_date'] = Carbon::parse($data['joining_date'])->toDateString();
        }
        if (array_key_exists('hire_end_date', $data)) {
            if (!$hasEnd) {
                return response()->json(['message' => 'The hire end date needs the latest database update (System settings → Update database).'], 422);
            }
            $next['hire_end_date'] = $data['hire_end_date'] ? Carbon::parse($data['hire_end_date'])->toDateString() : null;
        }

        $changed = array_values(array_filter(array_keys($next), fn ($k) => $next[$k] !== $current[$k]));
        if (!$changed) {
            return response()->json(['message' => 'Nothing to change.', 'changed' => [], 'data' => $current, 'previous' => $current, 'refreshed' => 0]);
        }
        if (strlen($next['name']) < 2) {
            return response()->json(['message' => 'The name is too short.'], 422);
        }
        if ($next['hire_end_date'] && $next['joining_date'] && $next['hire_end_date'] < $next['joining_date']) {
            return response()->json(['message' => 'The hire end date cannot be before the hire start date.'], 422);
        }
        if (in_array('hire_end_date', $changed, true)) {
            $o = \App\Models\Offboarding::forUser((int) $user->id);
            if ($o && $o->last_working_day) {
                return response()->json(['message' => 'Leaving is already planned in Offboarding (last working day ' . $o->last_working_day->format('j M Y') . '). Change the date there.'], 422);
            }
        }

        if ($request->boolean('preview')) {
            $month = $this->monthStart($request->input('month'));

            return response()->json(['preview' => true, 'changed' => $changed, 'data' => $next, 'previous' => $current, 'effect' => $this->payrollEffect($user, $current, $next, $month)]);
        }

        $update = [];
        $lines = [];
        $labels = ['name' => 'name', 'joining_date' => 'hire start date', 'hire_end_date' => 'hire end date'];
        foreach ($changed as $k) {
            $update[$k] = $next[$k];
            $lines[] = $labels[$k] . ': ' . ($current[$k] ?? 'none') . ' → ' . ($next[$k] ?? 'none');
        }

        DB::transaction(function () use ($user, $update, $lines, $changed, $current, $next) {
            DB::table('users')->where('id', $user->id)->update($update + ['updated_at' => now()]);
            \App\Services\PayrollAudit::log(
                'employee.details_changed', null, null, (int) $user->id,
                in_array('name', $changed, true) ? $current['name'] : null,
                in_array('name', $changed, true) ? $next['name'] : null,
                null, implode('; ', $lines), Auth::id()
            );
        });

        $refreshed = app(\App\Services\PayrollGenerator::class)->refreshPerson((int) $user->id, Auth::id());

        return response()->json([
            'message'   => 'Details saved.',
            'changed'   => $changed,
            'data'      => $next,
            'previous'  => $current,
            'refreshed' => $refreshed,
        ]);
    }

    /** What an edit would do to one month's payslip: days and amount, before -> after. Null when no active salary applies. */
    private function payrollEffect(User $user, array $before, array $after, Carbon $month): ?array
    {
        $profile = SalaryProfile::where('user_id', $user->id)->first();
        if (!$profile || ($profile->status ?: 'Active') !== 'Active' || (float) $profile->monthly_salary <= 0) {
            return null;
        }
        $generator = app(\App\Services\PayrollGenerator::class);
        $with = function (array $vals) use ($user) {
            $u = clone $user;
            $u->joining_date = $vals['joining_date'];
            $u->hire_end_date = $vals['hire_end_date'];

            return $u;
        };
        $b = $generator->plan($profile, $with($before), $month, true);
        $a = $generator->plan($profile, $with($after), $month, true);
        $shape = fn (array $p) => ['days' => $p['payable_days'], 'in_month' => $p['days_in_month'], 'basic' => $p['basic'], 'skip' => $p['skip']];

        return ['month' => $month->toDateString(), 'currency' => $profile->currency ?: 'PKR', 'before' => $shape($b), 'after' => $shape($a)];
    }

    private function payeeOrFail($virtualId): PayrollPayee
    {
        if (!PayrollSchema::table('payroll_payees')) {
            abort(404, 'Service providers are not set up yet.');
        }

        return PayrollPayee::findOrFail(PayrollPayee::idFromVirtual($virtualId));
    }

    private function revisionType(?float $previous, float $next): string
    {
        if ($previous === null) return 'Initial';
        if ($next > $previous)  return 'Increment';
        if ($next < $previous)  return 'Decrement';
        return 'Correction';
    }

    /** Normalises any date (or nothing) to the first day of that month. */
    private function monthStart($value): Carbon
    {
        try {
            return $value ? Carbon::parse($value)->startOfMonth() : Carbon::today()->startOfMonth();
        } catch (\Throwable $e) {
            return Carbon::today()->startOfMonth();
        }
    }
}
