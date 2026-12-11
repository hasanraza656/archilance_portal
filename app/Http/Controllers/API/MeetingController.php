<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\CallParticipant;
use App\Models\User;
use App\Services\LiveKit;
use App\Services\MeetingMail;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Meetings you create yourself: an instant meeting or a scheduled one, each with a link anybody can open, and optional
 * invitation emails (with a calendar file). Team members and customers can both host. Joining is in CallController
 * (signed-in people) and MeetController (the public link, with or without an account).
 *
 * Answers "not available" until calls are switched on and the `meetings_v2` database update has been applied.
 */
class MeetingController extends Controller
{
    private function calls(): CallController
    {
        return app(CallController::class);
    }

    private function ready(): bool
    {
        if (!config('calls.enabled') || !LiveKit::configured()) {
            return false;
        }
        try {
            return Schema::hasTable('calls') && Schema::hasTable('call_participants') && Schema::hasColumn('calls', 'scheduled_at');
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function unavailable()
    {
        return response()->json(['enabled' => false, 'message' => 'Meetings are not available yet.'], 503);
    }

    private function meeting(string $code): ?Call
    {
        return Call::where('code', $code)->where('kind', 'meeting')->first();
    }

    /** Host or admin (the people who can change a meeting). */
    private function owns(Call $call, User $u): bool
    {
        return $this->calls()->isAdmin($u) || (int) $call->host_id === (int) $u->id;
    }

    private function newCode(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyz'; // no easily confused letters
        do {
            $pick = fn (int $n) => implode('', array_map(fn () => $letters[random_int(0, strlen($letters) - 1)], range(1, $n)));
            $code = $pick(3) . '-' . $pick(4) . '-' . $pick(3);
        } while (Call::where('code', $code)->exists());

        return $code;
    }

    private function zone(?string $tz): string
    {
        return $tz && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : (string) config('app.timezone');
    }

    /** @return string[] */
    private function emailsOf(Call $call): array
    {
        $list = json_decode((string) $call->invite_emails, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    private function present(Call $call, User $me): array
    {
        $row = $this->calls()->present($call, false);
        $row['invite_emails'] = $this->emailsOf($call);
        $row['mine'] = (int) $call->host_id === (int) $me->id;
        $row['can_manage'] = $this->owns($call, $me);
        $row['host_name'] = $call->host->name ?? null;
        $row['joined'] = $call->joinedTotal();

        return $row;
    }

    /* ------------------------------------------------------------------------------------------------------------ */

    /** GET /api/meetings - the meetings coming up (and the ones going on now) that I host, am in, or was invited to. */
    public function index(Request $request)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $me = Auth::user();
        if (!$this->calls()->canUseCalls($me)) {
            return response()->json(['message' => 'Meetings are not available for this account.'], 403);
        }
        $q = Call::query()->with('host:id,name')->where('kind', 'meeting')->whereIn('status', ['scheduled', 'ringing', 'live'])
            ->where(function ($w) {
                // an instant meeting nobody ever opened is not "upcoming" for long
                $w->whereNotNull('scheduled_at')->orWhere('created_at', '>=', now()->subHours(12));
            });
        if (!($this->calls()->isAdmin($me) && $request->boolean('all'))) {
            $email = mb_strtolower((string) $me->email);
            $q->where(function ($w) use ($me, $email) {
                $w->where('host_id', $me->id)
                    ->orWhereIn('id', CallParticipant::where('user_id', $me->id)->select('call_id'))
                    ->when($email !== '', fn ($x) => $x->orWhere('invite_emails', 'like', '%"' . str_replace(['%', '_'], ['\\%', '\\_'], $email) . '"%'));
            });
        }
        $rows = $q->orderByRaw('scheduled_at IS NULL')->orderBy('scheduled_at')->orderByDesc('id')->limit(60)->get();

        return response()->json(['data' => $rows->map(fn (Call $c) => $this->present($c, $me))->values()]);
    }

    /** POST /api/meetings - create a meeting (now or later) and, if emails are given, invite those people. */
    public function store(Request $request)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $me = Auth::user();
        if (!$this->calls()->canUseCalls($me)) {
            return response()->json(['message' => 'Meetings are not available for this account.'], 403);
        }
        $data = $request->validate([
            'title' => 'nullable|string|max:160',
            'description' => 'nullable|string|max:2000',
            'mode' => 'nullable|in:now,later',
            'scheduled_at' => 'required_if:mode,later|nullable|date',
            'duration_min' => 'nullable|integer|min:5|max:720',
            'timezone' => 'nullable|string|max:64',
            'emails' => 'nullable',
            'record' => 'nullable|boolean',
            'guests_allowed' => 'nullable|boolean',
        ]);
        $later = ($data['mode'] ?? 'now') === 'later';
        $at = null;
        if ($later) {
            try {
                $at = Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone'));
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Pick a valid date and time.'], 422);
            }
            if ($at->lt(now()->subMinutes(2))) {
                return response()->json(['message' => 'That time has already passed. Pick a time in the future.'], 422);
            }
            if ($at->gt(now()->addYear())) {
                return response()->json(['message' => 'Meetings can be scheduled up to one year ahead.'], 422);
            }
        }
        [$emails, $bad] = MeetingMail::cleanEmails($data['emails'] ?? []);
        if ($bad) {
            return response()->json(['message' => 'These do not look like email addresses: ' . implode(', ', array_slice($bad, 0, 5)) . '.', 'bad_emails' => $bad], 422);
        }
        $emails = array_values(array_filter($emails, fn ($e) => $e !== mb_strtolower((string) $me->email)));

        $first = trim(explode(' ', trim((string) $me->name))[0] ?? '');
        $title = trim((string) ($data['title'] ?? '')) ?: (($first ?: 'My') . "'s meeting");
        $record = (bool) config('calls.record', true) && (!array_key_exists('record', $data) || $data['record'] === null || (bool) $data['record']);

        $call = DB::transaction(function () use ($data, $me, $later, $at, $emails, $title, $record) {
            $call = Call::create([
                'code' => $this->newCode(),
                'kind' => 'meeting',
                'title' => $title,
                'host_id' => $me->id,
                'status' => $later ? 'scheduled' : 'ringing',
                'record' => $record,
                'recording_state' => 'none',
                'scheduled_at' => $at,
                'duration_min' => $later ? (int) ($data['duration_min'] ?? 60) : null,
                'timezone' => $this->zone($data['timezone'] ?? null),
                'description' => isset($data['description']) ? trim((string) $data['description']) ?: null : null,
                'invite_emails' => $emails ? json_encode($emails) : null,
                'guests_allowed' => !array_key_exists('guests_allowed', $data) || $data['guests_allowed'] === null || (bool) $data['guests_allowed'],
            ]);
            CallParticipant::create(['call_id' => $call->id, 'user_id' => $me->id, 'role' => 'host', 'status' => 'invited']);

            return $call;
        });

        if (!$later) {
            LiveKit::createRoom($call->roomName(), (int) config('calls.max_participants'));
        }

        $sent = [];
        $failed = [];
        foreach ($emails as $e) {
            MeetingMail::send($call, $me, $e, 'invite') ? $sent[] = $e : $failed[] = ['email' => $e, 'reason' => MeetingMail::$lastError];
        }

        return response()->json(['call' => $this->present($call->fresh('host'), $me), 'invites' => ['sent' => $sent, 'failed' => $failed]], 201);
    }

    /** PUT /api/meetings/{code} - change the title, the time or who may join. People who were invited by email are told. */
    public function update(Request $request, string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $me = Auth::user();
        $call = $this->meeting($code);
        if (!$call || !$this->owns($call, $me)) {
            return response()->json(['message' => 'Meeting not found.'], 404);
        }
        if (in_array($call->status, ['ended', 'cancelled'], true)) {
            return response()->json(['message' => 'This meeting is over, so it cannot be changed.'], 409);
        }
        $data = $request->validate([
            'title' => 'nullable|string|max:160',
            'description' => 'nullable|string|max:2000',
            'scheduled_at' => 'nullable|date',
            'duration_min' => 'nullable|integer|min:5|max:720',
            'timezone' => 'nullable|string|max:64',
            'guests_allowed' => 'nullable|boolean',
        ]);

        $changes = [];
        $notify = false;
        if (array_key_exists('title', $data) && trim((string) $data['title']) !== '' && trim($data['title']) !== $call->title) {
            $changes['title'] = trim($data['title']);
            $notify = true;
        }
        if (array_key_exists('description', $data) && ($data['description'] ?? null) !== $call->description) {
            $changes['description'] = trim((string) $data['description']) ?: null;
            $notify = true;
        }
        if (!empty($data['scheduled_at'])) {
            try {
                $at = Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone'));
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Pick a valid date and time.'], 422);
            }
            if ($call->status === 'live' || $call->status === 'ringing') {
                return response()->json(['message' => 'This meeting has already started, so its time cannot be moved.'], 409);
            }
            if ($at->lt(now()->subMinutes(2))) {
                return response()->json(['message' => 'That time has already passed. Pick a time in the future.'], 422);
            }
            if (!$call->scheduled_at || !$at->equalTo($call->scheduled_at)) {
                $changes['scheduled_at'] = $at;
                $notify = true;
            }
        }
        if (!empty($data['duration_min']) && (int) $data['duration_min'] !== (int) $call->duration_min && $call->scheduled_at) {
            $changes['duration_min'] = (int) $data['duration_min'];
            $notify = true;
        }
        if (!empty($data['timezone'])) {
            $changes['timezone'] = $this->zone($data['timezone']);
        }
        if (array_key_exists('guests_allowed', $data) && $data['guests_allowed'] !== null) {
            $changes['guests_allowed'] = (bool) $data['guests_allowed'];
        }
        if ($changes) {
            if ($notify && $call->scheduled_at) {
                $changes['invite_seq'] = (int) $call->invite_seq + 1;
            }
            $call->update($changes);
        }

        $sent = [];
        if ($notify) {
            foreach ($this->emailsOf($call) as $e) {
                if (MeetingMail::send($call->fresh(), $me, $e, 'update')) {
                    $sent[] = $e;
                }
            }
        }

        return response()->json(['call' => $this->present($call->fresh('host'), $me), 'notified' => $sent]);
    }

    /** POST /api/meetings/{code}/cancel */
    public function cancel(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $me = Auth::user();
        $call = $this->meeting($code);
        if (!$call || !$this->owns($call, $me)) {
            return response()->json(['message' => 'Meeting not found.'], 404);
        }
        if (in_array($call->status, ['ended', 'cancelled'], true)) {
            return response()->json(['message' => 'This meeting is already over.'], 409);
        }
        if ($call->status === 'live' && $call->joinedTotal() > 0) {
            return response()->json(['message' => 'People are in this meeting right now. End it instead.'], 409);
        }
        $call->update(['status' => 'cancelled', 'ended_at' => now(), 'invite_seq' => (int) $call->invite_seq + 1]);
        LiveKit::deleteRoom($call->roomName());

        $sent = [];
        foreach ($this->emailsOf($call) as $e) {
            if (MeetingMail::send($call->fresh(), $me, $e, 'cancel')) {
                $sent[] = $e;
            }
        }

        return response()->json(['ok' => true, 'notified' => $sent]);
    }

    /** POST /api/meetings/{code}/invite - email more people the link (people already invited are not emailed twice). */
    public function invite(Request $request, string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $me = Auth::user();
        $call = $this->meeting($code);
        if (!$call || !$this->owns($call, $me)) {
            return response()->json(['message' => 'Meeting not found.'], 404);
        }
        if (in_array($call->status, ['ended', 'cancelled'], true)) {
            return response()->json(['message' => 'This meeting is over.'], 409);
        }
        $data = $request->validate(['emails' => 'required']);
        [$emails, $bad] = MeetingMail::cleanEmails($data['emails']);
        if ($bad) {
            return response()->json(['message' => 'These do not look like email addresses: ' . implode(', ', array_slice($bad, 0, 5)) . '.', 'bad_emails' => $bad], 422);
        }
        if (!$emails) {
            return response()->json(['message' => 'Type at least one email address.'], 422);
        }
        $have = $this->emailsOf($call);
        $new = array_values(array_diff($emails, $have, [mb_strtolower((string) $me->email)]));
        if (count($have) + count($new) > 200) {
            return response()->json(['message' => 'A meeting can have up to 200 emailed guests.'], 422);
        }
        $call->update(['invite_emails' => json_encode(array_values(array_unique(array_merge($have, $new))))]);

        $sent = [];
        $failed = [];
        foreach ($new as $e) {
            MeetingMail::send($call->fresh(), $me, $e, 'invite') ? $sent[] = $e : $failed[] = ['email' => $e, 'reason' => MeetingMail::$lastError];
        }

        return response()->json(['invites' => ['sent' => $sent, 'failed' => $failed, 'already' => array_values(array_intersect($emails, $have))], 'call' => $this->present($call->fresh('host'), $me)]);
    }
}
