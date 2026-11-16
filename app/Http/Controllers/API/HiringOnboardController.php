<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\HiringCandidate;
use App\Models\User;
use App\Services\HiringOnboarding;
use App\Services\HiringSetup;
use App\Support\HiringAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * "Add to the team": one button on a hired candidate. Creates the portal account, emails the login and the guide.
 * Always a person's decision; nothing here runs on its own.
 */
class HiringOnboardController extends Controller
{
    private function deny()
    {
        if (!HiringSetup::ready()) {
            return response()->json(['ready' => false, 'message' => 'Hiring is not set up yet.'], 503);
        }
        if (!HiringAccess::canManage(Auth::user())) {
            return response()->json(['message' => 'You do not have access to Hiring.'], 403);
        }

        return null;
    }

    private function types(): array
    {
        return HiringAccess::isLead(Auth::user()) ? HiringOnboarding::LEAD_TYPES : HiringOnboarding::HR_TYPES;
    }

    /** GET /api/hiring/onboarding/options */
    public function options()
    {
        if ($r = $this->deny()) {
            return $r;
        }

        return response()->json([
            'types' => $this->types(),
            'teams' => HiringOnboarding::teams(),
            'guide_available' => is_file(HiringOnboarding::guidePath()),
        ]);
    }

    /** POST /api/hiring/candidates/{id}/onboard */
    public function onboard(Request $request, $id)
    {
        if ($r = $this->deny()) {
            return $r;
        }
        $c = HiringCandidate::find($id);
        if (!$c) {
            return response()->json(['message' => 'Candidate not found.'], 404);
        }
        if ($c->stage !== 'hired') {
            return response()->json(['message' => 'Move ' . $c->name . ' to "Hired" first. Adding someone to the team is a separate step you confirm.'], 422);
        }
        if ($c->hired_user_id) {
            return response()->json(['message' => $c->name . ' was already added to the team.', 'user_id' => (int) $c->hired_user_id], 409);
        }
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:190',
            'phone' => 'nullable|string|max:40',
            'employee_type' => 'required|in:' . implode(',', $this->types()),
            'employee_team' => 'nullable|string|max:120',
            'gender' => 'nullable|in:male,female',
            'employment_type' => 'nullable|in:permanent,part_time',
            'reports_to' => 'nullable|integer|exists:users,id',
            'joining_date' => 'required|date',
            'contract_accepted' => 'nullable|boolean',
            'send_email' => 'nullable|boolean',
            'attach_guide' => 'nullable|boolean',
            'restore_old' => 'nullable|boolean',
        ]);
        $data['contract_accepted'] = $request->boolean('contract_accepted');
        $data['attach_guide'] = $request->has('attach_guide') ? $request->boolean('attach_guide') : true;
        $sendEmail = $request->has('send_email') ? $request->boolean('send_email') : true;
        $data['phone'] = $data['phone'] ?? null;
        $data['employee_team'] = $data['employee_team'] ?? null;
        // not sent (old screen) -> use what was saved on the candidate; sent empty -> none
        $data['gender'] = $request->has('gender') ? ($data['gender'] ?? null) : ($c->gender ?? null);
        $data['reports_to'] = $request->has('reports_to') ? ($data['reports_to'] ?? null) : ($c->reports_to ?? null);

        $existing = HiringOnboarding::findAccount($data['email']);
        if ($existing && !$existing->trashed()) {
            return response()->json(['message' => 'There is already an account with this email (' . $existing->name . '). Use another email address.', 'errors' => ['email' => ['This email already has an account.']], 'existing_user' => ['id' => (int) $existing->id, 'name' => $existing->name]], 422);
        }
        if ($existing && $existing->trashed() && !$request->boolean('restore_old')) {
            return response()->json(['message' => $existing->name . ' worked with us before. Their old account can be brought back.', 'existing_deleted' => ['name' => $existing->name]], 409);
        }
        if (!empty($data['phone']) && User::where('phone', $data['phone'])->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))->exists()) {
            return response()->json(['message' => 'This phone number belongs to another account.', 'errors' => ['phone' => ['This phone number is already used.']]], 422);
        }

        [$user, $password, $restored] = HiringOnboarding::createAccount($c, $data, Auth::id());

        $emailed = false;
        $warnings = [];
        if ($sendEmail) {
            $emailed = HiringOnboarding::welcome($user, $password, $c, $data);
            if (!$emailed) {
                $warnings[] = 'The welcome email could not be sent. Copy the login details below and send them yourself.';
            } elseif ($data['attach_guide'] && !is_file(HiringOnboarding::guidePath())) {
                $warnings[] = 'The welcome guide (PDF) was not found on the server, so it was not attached.';
            }
        }
        HiringOnboarding::tellTeam($user, $c, Auth::id());

        $login = rtrim((string) config('calls.portal_url'), '/') . '/login';

        return response()->json([
            'user' => ['id' => (int) $user->id, 'name' => $user->name, 'email' => $user->email, 'employee_type' => $user->employee_type],
            'temp_password' => $password,
            'restored' => $restored,
            'emailed' => $emailed,
            'warnings' => $warnings,
            'contract_accepted' => (int) $user->contract_status === 1,
            'login_text' => 'Welcome to Archilance, ' . explode(' ', trim($user->name))[0] . "!\nPortal: {$login}\nEmail: {$user->email}\nTemporary password: {$password}\nYou will choose your own password at your first login.",
        ], 201);
    }
}
