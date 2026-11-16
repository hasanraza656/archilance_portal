<?php

namespace App\Services;

use App\Models\HiringCandidate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a hired candidate into a team member with one click, and welcomes them: an email with their login, a temporary
 * password and the portal guide (PDF) attached. It never runs by itself; a person presses the button.
 */
class HiringOnboarding
{
    /** Job types HR may choose. People with more power are for admins and executives to set. */
    public const HR_TYPES = ['Employee', 'Internee', 'Outsource'];
    public const LEAD_TYPES = ['Employee', 'Internee', 'Outsource', 'Manager', 'Supervisor'];

    public static function guidePath(): string
    {
        return resource_path('hiring/Archilance-Welcome-Guide.pdf');
    }

    /** Easy to type from an email: no 0/O or 1/l/I. */
    public static function tempPassword(): string
    {
        $alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 10; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    /** The teams already in use, for the team picker. */
    public static function teams(): array
    {
        return User::whereNotNull('employee_team')->where('employee_team', '!=', '')->distinct()->orderBy('employee_team')->pluck('employee_team')->all();
    }

    /** An account with this email, including a removed one (a returning colleague). */
    public static function findAccount(string $email): ?User
    {
        return User::withTrashed()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    /**
     * Create (or bring back) the account. Returns [user, tempPassword, restored].
     * $data: name, email, phone?, employee_type, employee_team?, joining_date, contract_accepted (bool)
     */
    public static function createAccount(HiringCandidate $c, array $data, ?int $byId): array
    {
        $password = self::tempPassword();
        $email = mb_strtolower(trim($data['email']));
        $existing = self::findAccount($email);
        $fields = [
            'name' => $data['name'],
            'phone' => $data['phone'] ?: null,
            'password' => $password,
            'user_role' => 3,
            'employee_type' => $data['employee_type'],
            'employee_team' => $data['employee_team'] ?: null,
            'joining_date' => $data['joining_date'],
            'is_default_pass' => 1,
            'contract_status' => $data['contract_accepted'] ? 1 : 0,
        ];
        try {
            if (!empty($data['employment_type']) && Schema::hasColumn('users', 'employment_type')) {
                $fields['employment_type'] = $data['employment_type'];
            }
        } catch (\Throwable $e) {
            // optional field: never block creating the account
        }

        // Same fields the employee edit screen sets: gender, and who they report to (interns have a grading
        // manager, everyone else a reporting manager). Each only if that column exists.
        try {
            if (!empty($data['gender']) && Schema::hasColumn('users', 'gender')) {
                $fields['gender'] = $data['gender'];
            }
            if (!empty($data['reports_to'])) {
                if ($data['employee_type'] === 'Internee' && Schema::hasColumn('users', 'internee_manager_id')) {
                    $fields['internee_manager_id'] = (int) $data['reports_to'];
                } elseif (in_array($data['employee_type'], ['Employee', 'Manager', 'Executive'], true) && Schema::hasColumn('users', 'manager_id')) {
                    $fields['manager_id'] = (int) $data['reports_to'];
                }
            }
        } catch (\Throwable $e) {
            // never block creating the account over an optional field
        }

        $restored = false;
        $user = DB::transaction(function () use ($existing, $email, $fields, &$restored) {
            if ($existing && $existing->trashed()) {
                $existing->restore();
                $existing->update($fields + ['hire_end_date' => null]);
                $restored = true;

                return $existing->fresh();
            }

            return User::create($fields + ['email' => $email]);
        });

        $c->update(['hired_user_id' => $user->id, 'onboarded_at' => now(), 'joining_date' => $data['joining_date'], 'owner_id' => $c->owner_id]);
        DB::table('hiring_activity')->insert([
            'candidate_id' => $c->id, 'user_id' => $byId, 'type' => 'hired',
            'message' => 'Added to the team as ' . $data['employee_type'] . ($restored ? ' (the old account was brought back)' : ''),
            'meta' => json_encode(['user_id' => (int) $user->id]), 'created_at' => now(),
        ]);

        return [$user, $password, $restored];
    }

    /** The welcome email to the new colleague. Returns whether it was sent. */
    public static function welcome(User $user, string $password, HiringCandidate $c, array $data): bool
    {
        $guide = self::guidePath();
        $files = [];
        if (!empty($data['attach_guide']) && is_file($guide)) {
            $files[] = ['data' => (string) file_get_contents($guide), 'name' => 'Archilance-Welcome-Guide.pdf', 'mime' => 'application/pdf'];
        }
        $login = rtrim((string) config('calls.portal_url'), '/') . '/login';
        $details = [
            ['label' => 'Your email (login)', 'value' => $user->email],
            ['label' => 'Temporary password', 'value' => $password],
            ['label' => 'Where to log in', 'value' => preg_replace('#^https?://#', '', rtrim((string) config('calls.portal_url'), '/'))],
        ];
        if ($user->joining_date) {
            $details[] = ['label' => 'Your start date', 'value' => \Carbon\Carbon::parse($user->joining_date)->format('D j M Y')];
        }
        if ($user->employee_team) {
            $details[] = ['label' => 'Your team', 'value' => $user->employee_team];
        }
        $contract = (int) $user->contract_status === 1
            ? 'You can log in right away.'
            : 'Before your first login you will receive your employment contract by email. Please read and accept it. Your account opens as soon as you do.';

        return HiringMail::send($user->email, $user->name, 'Welcome to Archilance - your login details', [
            'emoji' => '🎉',
            'heading' => 'Welcome to the Archilance team!',
            'intro' => 'We are happy to have you with us, ' . e(explode(' ', trim($user->name))[0]) . '. Your portal account is ready. This is where you will see your jobs, track your time, chat with the team and ask for leave. ' . e($contract),
            'details' => $details,
            'cta' => ['text' => 'Open the portal and log in', 'url' => $login],
            'signoff' => 'You will be asked to choose your own password the first time you log in. The attached guide explains, step by step and with pictures, how to log in, use the portal, and install and use the time tracker. If anything is unclear, just reply to this email or message the HR team.',
        ], null, 'REQUEST', $files);
    }

    /** Tell the HR team (in-app and email) that someone joined. */
    public static function tellTeam(User $user, HiringCandidate $c, ?int $byId): void
    {
        $ids = array_diff(HiringSetup::notifyUsers(), [(int) $byId]);
        foreach ($ids ? User::whereIn('id', $ids)->get() : [] as $u) {
            sendNotificationEmail($u, 'New team member: ' . $user->name, [
                'emoji' => '👋', 'heading' => $user->name . ' joined the team',
                'intro' => '<strong>' . e($user->name) . '</strong> was added to the portal as <strong>' . e((string) $user->employee_type) . '</strong>' . ($user->employee_team ? ' in <strong>' . e($user->employee_team) . '</strong>' : '') . '. Their login details were emailed to them.',
                'cta' => ['text' => 'Open the candidate', 'url' => HiringInterviews::boardUrl((int) $c->id)],
            ]);
            try {
                insertNotificationWithNature((int) $u->id, (int) $byId, 'hiring_interview', $user->name . ' was added to the team', 'success', (int) $c->id);
            } catch (\Throwable $e) {
                \Log::info('Onboarding in-app note failed: ' . $e->getMessage());
            }
        }
    }
}
