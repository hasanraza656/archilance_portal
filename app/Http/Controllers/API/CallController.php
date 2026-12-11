<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\CallGuest;
use App\Models\CallParticipant;
use App\Models\User;
use App\Services\CallRecordings;
use App\Services\CallSignal;
use App\Services\ChatCore;
use App\Services\FcmService;
use App\Services\LiveKit;
use App\Services\OneDriveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Video calls and meetings for staff. The portal asks here to start, join, invite and moderate a call; the media
 * itself flows through the call server (LiveKit) and the ringing through its signalling service (also used by the
 * time tracker to show "incoming call" when the portal is closed).
 *
 * Staff only (admins, employees, supervisors, executives). Every endpoint answers "not available" until calls are
 * switched on (CALLS_ENABLED) and the video_calls database update has been applied.
 */
class CallController extends Controller
{
    private function ready(): bool
    {
        if (!config('calls.enabled') || !LiveKit::configured()) {
            return false;
        }
        try {
            return Schema::hasTable('calls') && Schema::hasTable('call_participants');
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function unavailable()
    {
        return response()->json(['enabled' => false, 'message' => 'Video calls are not available yet.'], 503);
    }

    public function isAdmin(User $u): bool
    {
        return in_array((int) $u->user_role, [1, 2], true);
    }

    private function findCall(string $code): ?Call
    {
        return Call::where('code', $code)->first();
    }

    private function member(Call $call, int $userId): ?CallParticipant
    {
        return CallParticipant::where('call_id', $call->id)->where('user_id', $userId)->first();
    }

    public function canModerate(Call $call, User $u): bool
    {
        if ($this->isAdmin($u) || (int) $call->host_id === (int) $u->id) {
            return true;
        }
        $m = $this->member($call, $u->id);

        return $m && $m->role === 'cohost' && $m->status === 'joined';
    }

    private function canSee(Call $call, User $u): bool
    {
        return $this->isAdmin($u) || $this->member($call, $u->id) !== null;
    }

    /** Who may use calls at all: the team, and customers with the people on their team. */
    public function canUseCalls(User $u): bool
    {
        return ChatCore::isStaff($u) || ChatCore::isCustomerSide($u);
    }

    /**
     * May $me call $other? Team members can call each other; a customer (or their team member) can only call, and be
     * called by, the people they are allowed to chat with.
     */
    private function mayCall(User $me, User $other): bool
    {
        if (ChatCore::isStaff($me) && ChatCore::isStaff($other)) {
            return true;
        }
        if (!$this->canUseCalls($me) || !$this->canUseCalls($other)) {
            return false;
        }

        return ChatCore::canChatWith($me, $other);
    }

    /** A recording is for the people who were actually in the call (joined at least once), and for admins. */
    private function wasInCall(Call $call, User $u): bool
    {
        if ($this->isAdmin($u)) {
            return true;
        }

        return CallParticipant::where('call_id', $call->id)->where('user_id', $u->id)->whereNotNull('joined_at')->exists();
    }

    private function joinedCount(Call $call): int
    {
        return $call->joinedTotal(); // team members and guests
    }

    /* ---------------------------------------------------------------------------------------------- */

    /** GET /api/calls/status - lets the front end show or hide every call button. */
    public function status()
    {
        $ready = $this->ready();

        return response()->json([
            'enabled' => $ready,
            'max_participants' => (int) config('calls.max_participants'),
            'signal' => $ready && CallSignal::configured(),
        ]);
    }

    /** GET /api/calls/signal-token?kind=portal|tracker - pass for the signalling connection (ringing + presence). */
    public function signalToken(Request $request)
    {
        if (!config('calls.enabled') || !CallSignal::configured()) {
            return response()->json(['enabled' => false], 200);
        }
        $user = Auth::user();
        if (!$this->canUseCalls($user)) {
            return response()->json(['enabled' => false], 200);
        }
        $kind = $request->query('kind') === 'tracker' ? 'tracker' : 'portal';

        return response()->json([
            'enabled' => true,
            'url' => config('calls.signal.url'),
            'token' => CallSignal::token($user->id, $kind, 3600),
            'expires_in' => 3600,
            'portal_url' => rtrim((string) config('calls.portal_url'), '/'),
        ]);
    }

    /** GET /api/calls/active - calls I am in or being rung for (lets a refreshed tab rejoin). */
    public function active()
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $me = Auth::id();
        $ids = CallParticipant::where('user_id', $me)->whereIn('status', ['invited', 'joined'])->pluck('call_id');
        $calls = Call::whereIn('id', $ids)->whereIn('status', ['ringing', 'live'])
            ->where('created_at', '>=', now()->subHours(12))->orderByDesc('id')->limit(5)->get();

        $mine = CallParticipant::where('user_id', $me)->whereIn('call_id', $calls->pluck('id'))->pluck('status', 'call_id');
        $hosts = User::whereIn('id', $calls->pluck('host_id'))->get()->keyBy('id');

        return response()->json(['calls' => $calls->map(function ($c) use ($mine, $hosts) {
            $row = $this->present($c, false);
            $h = $hosts->get($c->host_id);
            $row['my_status'] = $mine[$c->id] ?? null;
            $row['host'] = $h ? ['id' => (int) $h->id, 'name' => $h->name, 'profile_pic' => $h->profile_pic, 'pic_url' => $this->picUrl($h->profile_pic), 'gender' => $h->gender] : null;

            return $row;
        })->values()]);
    }

    /** GET /api/calls/history - recent calls with their recordings. Admins can pass all=1. */
    public function history(Request $request)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $me = Auth::user();
        // A meeting whose recording an admin deleted is gone from the list altogether.
        $q = Call::query()->where('status', 'ended')->where('recording_state', '!=', 'deleted');
        if (!($this->isAdmin($me) && $request->boolean('all'))) {
            $q->whereIn('id', CallParticipant::where('user_id', $me->id)->whereNotNull('joined_at')->select('call_id'));
        }
        $page = $q->orderByDesc('id')->paginate(25);
        $ids = $page->pluck('id');
        $counts = CallParticipant::whereIn('call_id', $ids)->whereNotNull('joined_at')
            ->selectRaw('call_id, COUNT(*) as n')->groupBy('call_id')->pluck('n', 'call_id');
        $who = CallParticipant::whereIn('call_id', $ids)->whereNotNull('joined_at')->orderBy('joined_at')
            ->with('user:id,name,profile_pic,gender')->get()->groupBy('call_id');
        $guestCounts = Call::hasGuestsTable()
            ? CallGuest::whereIn('call_id', $ids)->whereNotNull('joined_at')->selectRaw('call_id, COUNT(*) as n')->groupBy('call_id')->pluck('n', 'call_id')
            : collect();

        return response()->json([
            'data' => $page->getCollection()->map(function (Call $c) use ($counts, $who, $guestCounts) {
                $row = $this->present($c, false);
                $row['guests'] = (int) ($guestCounts[$c->id] ?? 0);
                $row['people'] = (int) ($counts[$c->id] ?? 0) + $row['guests'];
                // the first few people who were in it, for the little circle pictures on the card
                $row['people_list'] = ($who[$c->id] ?? collect())->take(8)->map(fn ($p) => [
                    'user_id' => (int) $p->user_id,
                    'name' => $p->user->name ?? 'Unknown',
                    'profile_pic' => $p->user->profile_pic ?? null,
                    'gender' => $p->user->gender ?? null,
                ])->values();

                return $row;
            })->values(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ]);
    }

    /** POST /api/calls - start a 1:1 call, a call to a chat group, or an open meeting. */
    public function store(Request $request, FcmService $fcm)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $me = Auth::user();
        if (!$this->canUseCalls($me)) {
            return response()->json(['message' => 'Calls are not available for this account.'], 403);
        }

        $data = $request->validate([
            'kind' => 'required|in:direct,group,meeting',
            'user_ids' => 'array|max:79',
            'user_ids.*' => 'integer',
            'group_id' => 'nullable|integer',
            'title' => 'nullable|string|max:160',
            'record' => 'nullable|boolean',
        ]);

        $targets = collect($data['user_ids'] ?? [])->map(fn ($v) => (int) $v);
        $title = $data['title'] ?? null;
        $groupId = null;

        if ($data['kind'] === 'group' && !empty($data['group_id'])) {
            $group = \App\Models\ChatGroup::find($data['group_id']);
            if (!$group || !ChatCore::membership($group->id, $me->id)) {
                return response()->json(['message' => 'You are not in that group.'], 403);
            }
            $groupId = $group->id;
            $title = $title ?: $group->name;
            $targets = $targets->merge(
                \App\Models\ChatGroupMember::where('group_id', $group->id)->whereNull('left_at')->pluck('user_id')
            );
        }

        $targets = $targets->unique()->reject(fn ($id) => $id === (int) $me->id)->values();
        $targets = User::whereIn('id', $targets)->get()
            ->filter(fn ($u) => $this->mayCall($me, $u))->pluck('id')->map(fn ($v) => (int) $v)->values();

        if ($data['kind'] === 'direct' && $targets->count() !== 1) {
            return response()->json(['message' => 'Choose one person to call.'], 422);
        }
        if ($data['kind'] === 'group' && $targets->isEmpty()) {
            return response()->json(['message' => 'Nobody to call yet.'], 422);
        }
        $max = (int) config('calls.max_participants');
        if ($targets->count() + 1 > $max) {
            return response()->json(['message' => "A call can have up to {$max} people."], 422);
        }

        $record = (bool) config('calls.record', true) && (!array_key_exists('record', $data) || $data['record'] === null || (bool) $data['record']);

        $call = DB::transaction(function () use ($data, $me, $targets, $title, $groupId, $record) {
            $call = Call::create([
                'code' => $this->newCode(),
                'kind' => $data['kind'],
                'title' => $title,
                'host_id' => $me->id,
                'group_id' => $groupId,
                'status' => 'ringing',
                'record' => $record,
                'recording_state' => 'none',
            ]);
            CallParticipant::create(['call_id' => $call->id, 'user_id' => $me->id, 'role' => 'host', 'status' => 'invited']);
            foreach ($targets as $id) {
                CallParticipant::create(['call_id' => $call->id, 'user_id' => $id, 'role' => 'member', 'status' => 'invited', 'invited_by' => $me->id]);
            }

            return $call;
        });

        LiveKit::createRoom($call->roomName(), $max);
        $this->ringPeople($call, $me, $targets->all(), $fcm);

        return response()->json(['call' => $this->present($call, true)], 201);
    }

    /** GET /api/calls/{code} */
    public function show(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        if (!$call || !$this->canUseCalls($me)) {
            return response()->json(['message' => 'Call not found.'], 404);
        }
        // Meeting links work for anybody signed in; direct / group calls only for people who were invited.
        if (!$this->canSee($call, $me) && $call->kind !== 'meeting') {
            return response()->json(['message' => 'Call not found.'], 404);
        }

        return response()->json(['call' => $this->present($call, true), 'me' => $this->mine($call, $me)]);
    }

    /** POST /api/calls/{code}/join - returns what the browser needs to enter the room. */
    public function join(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        if (!$call || !$this->canUseCalls($me)) {
            return response()->json(['message' => 'Call not found.'], 404);
        }
        if ($call->isCancelled()) {
            return response()->json(['message' => 'This meeting was cancelled.', 'ended' => true], 410);
        }
        if ($call->isEnded()) {
            return response()->json(['message' => 'This call has ended.', 'ended' => true], 410);
        }
        $member = $this->member($call, $me->id);
        if (!$member && !$this->isAdmin($me) && $call->kind !== 'meeting') {
            return response()->json(['message' => 'You were not invited to this call.'], 403);
        }
        // A scheduled meeting opens for everybody a little before it starts; its host and admins can always enter.
        if ($call->isMeeting() && $call->scheduled_at && !$this->canModerate($call, $me) && ($wait = $call->opensInSeconds()) > 0) {
            return response()->json(['message' => 'This meeting has not opened yet.', 'opens_in' => $wait, 'scheduled_at' => $call->scheduled_at->toIso8601String()], 425);
        }
        if ((!$member || $member->status !== 'joined') && $this->joinedCount($call) >= (int) config('calls.max_participants')) {
            return response()->json(['message' => 'This call is full.', 'full' => true], 409);
        }

        if (!$member) {
            $member = CallParticipant::create(['call_id' => $call->id, 'user_id' => $me->id, 'role' => 'member', 'status' => 'invited']);
        }
        $member->update(['status' => 'joined', 'joined_at' => $member->joined_at ?: now(), 'left_at' => null]);

        $updates = [];
        if ($call->status !== 'live') {
            $updates = ['status' => 'live', 'started_at' => $call->started_at ?: now()];
            if ($call->isMeeting()) {
                LiveKit::createRoom($call->roomName(), (int) config('calls.max_participants'));
            }
        }
        if ($call->record && $call->recording_state === 'none' && $this->joinedCount($call) >= 2) {
            $updates['recording_state'] = 'recording';
        }
        if ($updates) {
            $call->update($updates);
        }

        CallSignal::answered($call->code, (int) $me->id);

        $isMod = $this->canModerate($call, $me);
        $token = LiveKit::joinToken($call->roomName(), (string) $me->id, (string) $me->name, [
            'avatar' => $me->profile_pic,
            'role' => $member->role,
            'admin' => $this->isAdmin($me),
        ]);

        return response()->json([
            'url' => LiveKit::url(),
            'token' => $token,
            'call' => $this->present($call->fresh(), true),
            'me' => ['id' => (int) $me->id, 'name' => $me->name, 'role' => $member->role, 'moderator' => $isMod, 'admin' => $this->isAdmin($me)],
        ]);
    }

    /** POST /api/calls/{code}/decline */
    public function decline(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        $member = $call ? $this->member($call, $me->id) : null;
        if (!$member) {
            return response()->json(['message' => 'Call not found.'], 404);
        }
        if ($member->status === 'invited') {
            $member->update(['status' => 'declined']);
        }
        CallSignal::cancel($call->code, 'declined', [$me->id]);

        // A 1:1 call nobody picked up is over as soon as the other person says no.
        if ($call->kind === 'direct' && !$call->isEnded() && $this->joinedCount($call) <= 1 && !$this->hasPendingInvites($call)) {
            $this->finish($call, 'declined');
        }

        return response()->json(['ok' => true]);
    }

    /** POST /api/calls/{code}/leave */
    public function leave(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        $member = $call ? $this->member($call, $me->id) : null;
        if (!$member) {
            return response()->json(['ok' => true]);
        }
        if ($member->status === 'joined') {
            $member->update(['status' => 'left', 'left_at' => now()]);
        } elseif ($member->status === 'invited' && (int) $call->host_id === (int) $me->id) {
            $member->update(['status' => 'left', 'left_at' => now()]);
        }

        if (!$call->isEnded() && !$call->isCancelled() && $this->joinedCount($call) === 0 && !$call->isMeeting()) {
            // The last person left (or the host hung up before anybody answered).
            // A meeting link is different: it stays open for a few minutes so somebody who left by mistake can come back;
            // the call server closes the room when it has stayed empty (webhook), or `calls:sweep` does.
            $this->finish($call, 'ended');
        }

        return response()->json(['ok' => true]);
    }

    /** POST /api/calls/{code}/invite - anyone in the call can bring more teammates in. */
    public function invite(Request $request, string $code, FcmService $fcm)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        $mine = $call ? $this->member($call, $me->id) : null;
        if (!$call || $call->isEnded() || (!$mine && !$this->isAdmin($me))) {
            return response()->json(['message' => 'Call not found.'], 404);
        }
        $data = $request->validate(['user_ids' => 'required|array|min:1|max:79', 'user_ids.*' => 'integer']);

        $ids = User::whereIn('id', $data['user_ids'])->get()
            ->filter(fn ($u) => $this->mayCall($me, $u))->pluck('id')->map(fn ($v) => (int) $v);

        $ring = [];
        foreach ($ids as $id) {
            $row = $this->member($call, $id);
            if (!$row) {
                CallParticipant::create(['call_id' => $call->id, 'user_id' => $id, 'role' => 'member', 'status' => 'invited', 'invited_by' => $me->id]);
                $ring[] = $id;
            } elseif (in_array($row->status, ['declined', 'left', 'missed'], true)) {
                $row->update(['status' => 'invited', 'invited_by' => $me->id, 'left_at' => null]);
                $ring[] = $id;
            }
        }
        if ($call->status === 'ringing') {
            $call->update(['status' => 'live', 'started_at' => $call->started_at ?: now()]);
        }
        $this->ringPeople($call, $me, $ring, $fcm);

        return response()->json(['invited' => $ring, 'call' => $this->present($call->fresh(), true)]);
    }

    /** POST /api/calls/{code}/end - hang up for everybody (host, co-host or an admin). */
    public function end(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        if (!$call || !$this->canSee($call, $me)) {
            return response()->json(['message' => 'Call not found.'], 404);
        }
        if (!$this->canModerate($call, $me)) {
            return response()->json(['message' => 'Only the host can end the call for everyone.'], 403);
        }
        $this->finish($call, 'ended by host');

        return response()->json(['ok' => true]);
    }

    /** POST /api/calls/{code}/control - host / co-host / admin actions on other people. */
    public function control(Request $request, string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        if (!$call || $call->isEnded() || !$this->canSee($call, $me)) {
            return response()->json(['message' => 'Call not found.'], 404);
        }
        if (!$this->canModerate($call, $me)) {
            return response()->json(['message' => 'Only the host, a co-host or an admin can do that.'], 403);
        }
        $data = $request->validate([
            'action' => 'required|in:mute_mic,camera_off,screen_off,remove,mute_all,cohost,uncohost',
            'user_id' => 'nullable|integer',
            'identity' => 'nullable|string|max:16', // a guest: "g12"
        ]);
        $room = $call->roomName();

        if ($data['action'] === 'mute_all') {
            $n = 0;
            foreach ($call->participants()->where('status', 'joined')->where('user_id', '!=', $me->id)->get() as $p) {
                if ($p->role === 'host' && !$this->isAdmin($me) && (int) $call->host_id !== (int) $me->id) {
                    continue;
                }
                $n += LiveKit::muteTracks($room, (string) $p->user_id, 'mic');
            }
            if (Call::hasGuestsTable()) {
                foreach ($call->guests()->where('status', 'joined')->get() as $g) {
                    $n += LiveKit::muteTracks($room, $g->identity(), 'mic');
                }
            }

            return response()->json(['ok' => true, 'muted' => $n]);
        }

        // Someone who joined with just a name (no account): the host can mute, switch off or remove them.
        $guestId = CallGuest::idFromIdentity($data['identity'] ?? null);
        if ($guestId !== null && Call::hasGuestsTable()) {
            $guest = CallGuest::where('call_id', $call->id)->find($guestId);
            if (!$guest) {
                return response()->json(['message' => 'That person is not in this call.'], 404);
            }
            switch ($data['action']) {
                case 'mute_mic':
                    LiveKit::muteTracks($room, $guest->identity(), 'mic');
                    break;
                case 'camera_off':
                    LiveKit::muteTracks($room, $guest->identity(), 'camera');
                    break;
                case 'screen_off':
                    LiveKit::muteTracks($room, $guest->identity(), 'screen');
                    break;
                case 'remove':
                    $guest->update(['status' => 'left', 'left_at' => now()]);
                    LiveKit::removeParticipant($room, $guest->identity());
                    break;
                default:
                    return response()->json(['message' => 'A guest cannot be made a co-host.'], 422);
            }

            return response()->json(['ok' => true, 'call' => $this->present($call->fresh(), true)]);
        }

        $targetId = (int) ($data['user_id'] ?? 0);
        $target = $targetId ? $this->member($call, $targetId) : null;
        if (!$target) {
            return response()->json(['message' => 'That person is not in this call.'], 404);
        }
        // Nobody but an admin or the host themselves can act on the host.
        if ((int) $call->host_id === $targetId && !$this->isAdmin($me) && (int) $me->id !== $targetId) {
            return response()->json(['message' => 'You cannot do that to the host.'], 403);
        }
        // Admins are only controllable by other admins.
        $targetUser = User::find($targetId);
        if ($targetUser && $this->isAdmin($targetUser) && !$this->isAdmin($me) && (int) $me->id !== $targetId) {
            return response()->json(['message' => 'You cannot do that to an admin.'], 403);
        }

        switch ($data['action']) {
            case 'mute_mic':
                LiveKit::muteTracks($room, (string) $targetId, 'mic');
                break;
            case 'camera_off':
                LiveKit::muteTracks($room, (string) $targetId, 'camera');
                break;
            case 'screen_off':
                LiveKit::muteTracks($room, (string) $targetId, 'screen');
                break;
            case 'remove':
                $target->update(['status' => 'left', 'left_at' => now()]);
                LiveKit::removeParticipant($room, (string) $targetId);
                break;
            case 'cohost':
                if ((int) $call->host_id !== $targetId) {
                    $target->update(['role' => 'cohost']);
                }
                break;
            case 'uncohost':
                if ($target->role === 'cohost') {
                    $target->update(['role' => 'member']);
                }
                break;
        }

        return response()->json(['ok' => true, 'call' => $this->present($call->fresh(), true)]);
    }

    /** POST /api/calls/{code}/recording/stop - an admin stops the recording; what was recorded so far is still saved. */
    public function stopRecording(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        if (!$call || $call->isEnded()) {
            return response()->json(['message' => 'Call not found.'], 404);
        }
        if (!$this->isAdmin($me)) {
            return response()->json(['message' => 'Only an admin can stop the recording.'], 403);
        }
        if ($call->recording_state !== 'recording') {
            return response()->json(['message' => 'This call is not being recorded.'], 409);
        }

        $list = LiveKit::rpc($call->roomName(), 'ListEgress', ['room_name' => $call->roomName(), 'active' => true]);
        foreach ($list['items'] ?? [] as $egress) {
            if (!empty($egress['egress_id'] ?? $egress['egressId'] ?? null)) {
                LiveKit::rpc($call->roomName(), 'StopEgress', ['egress_id' => $egress['egress_id'] ?? $egress['egressId']]);
            }
        }
        $call->update(['recording_state' => 'processing']);

        return response()->json(['ok' => true, 'call' => $this->present($call->fresh(), true)]);
    }

    /**
     * Remove the video (and its preview picture) from OneDrive and clear them on the call. Returns false, and changes
     * nothing, if OneDrive refuses; a file that is already gone from OneDrive counts as removed.
     */
    private function dropRecordingFiles(Call $call): bool
    {
        // A recording kept on the call server: ask the recorder to delete the video and its picture.
        if ($call->recording_store === 'vps') {
            if (!CallRecordings::erase($call->recording_path)) {
                return false;
            }
            if ($this->hasThumbColumn() && $call->recording_thumb) {
                CallRecordings::erase($call->recording_thumb); // a stray picture is harmless
            }
            $call->update(array_merge(
                ['recording_state' => 'deleted', 'recording_path' => null, 'recording_size' => null, 'recording_seconds' => null, 'recording_expires_at' => null],
                $this->hasThumbColumn() ? ['recording_thumb' => null] : []
            ));

            return true;
        }
        if ($call->recording_path) {
            try {
                $drive = new OneDriveService();
                $meta = $drive->fileMetadata($call->recording_path);
                if (($meta['status'] ?? 0) !== 404) {
                    $drive->delete($call->recording_path);
                }
            } catch (\Throwable $e) {
                \Log::warning('Recording delete failed: ' . $e->getMessage());

                return false;
            }
        }
        if ($this->hasThumbColumn() && $call->recording_thumb) {
            try {
                (new OneDriveService())->delete($call->recording_thumb);
            } catch (\Throwable $e) {
                \Log::info('Recording thumbnail delete skipped: ' . $e->getMessage()); // the video is gone; a stray picture is harmless
            }
        }
        $call->update(array_merge(
            ['recording_state' => 'deleted', 'recording_path' => null, 'recording_size' => null, 'recording_seconds' => null],
            $this->hasThumbColumn() ? ['recording_thumb' => null] : []
        ));

        return true;
    }

    /** DELETE /api/calls/{code} - admin only: remove a finished meeting from the list (and its recording, if it has one). */
    public function deleteMeeting(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        if (!$call) {
            return response()->json(['message' => 'Meeting not found.'], 404);
        }
        if (!$this->isAdmin($me)) {
            return response()->json(['message' => 'Only an admin can delete a meeting.'], 403);
        }
        if (!$call->isEnded()) {
            return response()->json(['message' => 'This meeting is still going. End it first.'], 409);
        }
        if ($call->recording_state === 'deleted') {
            return response()->json(['message' => 'This meeting was already deleted.'], 409);
        }
        if ($call->recording_path || ($this->hasThumbColumn() && $call->recording_thumb)) {
            if (!$this->dropRecordingFiles($call)) {
                return response()->json(['message' => 'The recording could not be removed right now. Nothing was deleted; please try again.'], 502);
            }
        } else {
            // never recorded, or the recording is still being prepared: a late upload from the recorder is discarded
            $call->update(['recording_state' => 'deleted', 'recording_size' => null, 'recording_seconds' => null]);
        }
        \Log::info("Meeting {$call->code} deleted by user {$me->id}");

        return response()->json(['ok' => true]);
    }

    /** GET /api/calls/{code}/thumb (signed link) - the preview picture of a recording. */
    public function thumb(string $code)
    {
        $call = $this->hasThumbColumn() ? $this->findCall($code) : null;
        if (!$call || $call->recording_state !== 'ready' || !$call->recording_thumb || $call->recording_store === 'vps') {
            return response('', 404);
        }
        try {
            $bytes = (new OneDriveService())->streamFile($call->recording_thumb);
        } catch (\Throwable $e) {
            return response('', 404);
        }

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    private static ?bool $thumbColumn = null;

    /** The thumbnail column comes from a database update; until it is applied everything works without pictures. */
    private function hasThumbColumn(): bool
    {
        if (self::$thumbColumn === null) {
            try {
                self::$thumbColumn = Schema::hasColumn('calls', 'recording_thumb');
            } catch (\Throwable $e) {
                self::$thumbColumn = false;
            }
        }

        return self::$thumbColumn;
    }

    private function thumbUrl(Call $call): ?string
    {
        if ($call->recording_state !== 'ready' || !$this->hasThumbColumn() || !$call->recording_thumb) {
            return null;
        }
        if ($call->recording_store === 'vps') {
            return CallRecordings::link($call->recording_thumb, false, 720); // absolute address on the call server
        }

        return URL::temporarySignedRoute('calls.thumb', now()->addHours(12), ['code' => $call->code, 'v' => optional($call->updated_at)->timestamp ?? 0], absolute: false);
    }

    /** DELETE /api/calls/{code}/recording - admin only: removes the recording from OneDrive and from the portal. */
    public function deleteRecording(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        if (!$call) {
            return response()->json(['message' => 'Recording not found.'], 404);
        }
        if (!$this->isAdmin($me)) {
            return response()->json(['message' => 'Only an admin can delete a recording.'], 403);
        }
        if (!in_array($call->recording_state, ['ready', 'failed'], true)) {
            return response()->json(['message' => $call->recording_state === 'deleted' ? 'This recording was already deleted.' : 'There is no finished recording to delete (it may still be recording or being prepared).'], 409);
        }

        if (!$this->dropRecordingFiles($call)) {
            return response()->json(['message' => 'The recording could not be removed right now. Nothing was deleted; please try again.'], 502);
        }
        \Log::info("Call recording {$call->code} deleted by user {$me->id}");

        return response()->json(['ok' => true, 'call' => $this->present($call->fresh(), false)]);
    }

    /** GET /api/calls/{code}/recording - a short-lived link to play the recording. */
    public function recording(string $code)
    {
        if (!$this->ready()) {
            return $this->unavailable();
        }
        $call = $this->findCall($code);
        $me = Auth::user();
        if (!$call || !$this->wasInCall($call, $me)) {
            return response()->json(['message' => 'Recording not found.'], 404);
        }
        if ($call->recording_state === 'expired') {
            return response()->json(['state' => 'expired', 'message' => 'This recording was kept for ' . CallRecordings::retentionDays() . ' days and has been removed.'], 410);
        }
        if ($call->recording_state !== 'ready' || !$call->recording_path) {
            return response()->json(['state' => $call->recording_state, 'message' => 'The recording is not ready yet.'], 409);
        }
        // Kept on the call server: short-lived signed links to play it and to download it.
        if ($call->recording_store === 'vps') {
            $play = CallRecordings::link($call->recording_path, false);
            $save = CallRecordings::link($call->recording_path, true);
            if (!$play || !$save) {
                return response()->json(['message' => 'The recording could not be opened right now. Try again in a moment.'], 502);
            }

            return response()->json([
                'url' => $play, 'download_url' => $save, 'size' => $call->recording_size, 'seconds' => $call->recording_seconds,
                'store' => 'vps', 'expires_at' => $call->recording_expires_at ? $call->recording_expires_at->toIso8601String() : null,
            ]);
        }
        try {
            $url = (new OneDriveService())->getDirectFileUrl($call->recording_path);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'The recording could not be opened right now. Try again in a moment.'], 502);
        }

        return response()->json(['url' => $url, 'download_url' => $url, 'size' => $call->recording_size, 'seconds' => $call->recording_seconds, 'store' => 'onedrive']);
    }

    /* ---------------------------------------------------------------------------------------------- */

    private function hasPendingInvites(Call $call): bool
    {
        return CallParticipant::where('call_id', $call->id)->where('status', 'invited')->where('user_id', '!=', $call->host_id)->exists();
    }

    /** Close the call everywhere: signalling, room, and (if it was being recorded) hand over to the recorder. */
    public function finish(Call $call, string $reason): void
    {
        $updates = ['status' => 'ended', 'ended_at' => now()];
        if ($call->recording_state === 'recording') {
            $updates['recording_state'] = 'processing';
        }
        // stop everyone's ringing first: it is the part people hear, the bookkeeping can follow
        CallSignal::cancel($call->code, $reason);
        $call->update($updates);
        CallParticipant::where('call_id', $call->id)->where('status', 'joined')->update(['status' => 'left', 'left_at' => now()]);
        CallParticipant::where('call_id', $call->id)->where('status', 'invited')->where('user_id', '!=', $call->host_id)->update(['status' => 'missed']);
        if (Call::hasGuestsTable()) {
            CallGuest::where('call_id', $call->id)->where('status', 'joined')->update(['status' => 'left', 'left_at' => now()]);
        }
        LiveKit::deleteRoom($call->roomName());
    }

    private function ringPeople(Call $call, User $caller, array $userIds, FcmService $fcm): void
    {
        if (!$userIds) {
            return;
        }
        $url = rtrim((string) config('calls.portal_url'), '/') . '/call/' . $call->code;
        $result = CallSignal::ring($call->code, [
            'title' => $call->title,
            'kind' => $call->kind,
            'callerId' => (int) $caller->id,
            'callerName' => $caller->name,
            'callerPic' => $caller->profile_pic,
            'callerPicUrl' => $this->picUrl($caller->profile_pic),
            'callerGender' => $caller->gender ?? null,
            'url' => $url,
        ], $userIds);

        // People the signalling service could not reach (no portal tab, no tracker) get a push on their phone, a
        // bell notification and an email with the join link, and see an invite banner as soon as they open the portal.
        $offline = $result['offline'] ?? [];
        if ($offline) {
            $this->notifyOffline($call, $caller, $offline, $url);
            $label = $call->title ?: ($call->kind === 'direct' ? 'Video call' : 'Meeting');
            foreach (User::whereIn('id', $offline)->whereNotNull('fcm_token')->get(['id', 'fcm_token']) as $u) {
                $fcm->send($u->fcm_token, $caller->name, "Incoming video call: {$label}", ['notify_type' => 'call', 'ref_id' => $call->code, 'url' => $url]);
            }
        }
    }

    /** A recording still "processing" long after the call ended means it never made it; say so instead of waiting forever. */
    private function recordingState(Call $call): string
    {
        if ($call->recording_state === 'processing' && $call->ended_at && $call->ended_at->lt(now()->subHours(6))) {
            return 'failed';
        }

        return (string) $call->recording_state;
    }

    /** Absolute address of a profile picture (the tracker card cannot use the portal's relative paths). */
    public function picUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }
        if (str_starts_with($path, 'http')) {
            return $path;
        }

        return rtrim((string) config('app.url'), '/') . '/storage/' . ltrim($path, '/');
    }

    /** In-app (bell) + email for people who are offline everywhere. Never throws. */
    private function notifyOffline(Call $call, User $caller, array $userIds, string $url): void
    {
        $label = $call->title ?: ($call->kind === 'direct' ? 'a video call' : 'a meeting');
        foreach (User::whereIn('id', array_slice($userIds, 0, 25))->get() as $u) {
            try {
                if (function_exists('insertNotificationWithNature')) {
                    insertNotificationWithNature($u->id, $caller->id, 'call', "{$caller->name} invited you to {$label}. Open the portal to join.", 'call', null);
                }
                if (function_exists('sendNotificationEmail')) {
                    sendNotificationEmail($u, "{$caller->name} is calling you", [
                        'emoji' => '📹',
                        'heading' => "{$caller->name} invited you to {$label}",
                        'intro' => 'The call is happening now. Open the portal to join; it only takes a click.',
                        'cta' => ['text' => 'Join the call', 'url' => $url],
                    ]);
                }
            } catch (\Throwable $e) {
                \Log::info('Call invite notification failed: ' . $e->getMessage());
            }
        }
    }

    private function newCode(): string
    {
        do {
            $code = Str::lower(Str::random(3) . '-' . Str::random(4) . '-' . Str::random(3));
            $code = preg_replace('/[^a-z0-9-]/', 'x', $code);
        } while (Call::where('code', $code)->exists());

        return $code;
    }

    private function mine(Call $call, User $u): array
    {
        $m = $this->member($call, $u->id);

        return [
            'id' => (int) $u->id,
            'status' => $m->status ?? null,
            'role' => $m->role ?? null,
            'moderator' => $this->canModerate($call, $u),
            'admin' => $this->isAdmin($u),
        ];
    }

    /** @return array<string, mixed> */
    public function present(Call $call, bool $withPeople): array
    {
        $out = [
            'code' => $call->code,
            'kind' => $call->kind,
            'title' => $call->title,
            'status' => $call->status,
            'host_id' => (int) $call->host_id,
            'group_id' => $call->group_id ? (int) $call->group_id : null,
            'record' => (bool) $call->record,
            'recording_state' => $this->recordingState($call),
            'recording_seconds' => $call->recording_seconds,
            'thumb_url' => $this->thumbUrl($call),
            'recording_size' => $call->recording_size,
            'started_at' => $call->started_at ? $call->started_at->toIso8601String() : null,
            'ended_at' => $call->ended_at ? $call->ended_at->toIso8601String() : null,
            'created_at' => $call->created_at ? $call->created_at->toIso8601String() : null,
            // A meeting's link is the public one (opens without an account); ringing calls keep the in-portal address.
            'url' => rtrim((string) config('calls.portal_url'), '/') . ($call->isMeeting() ? '/meet/' : '/call/') . $call->code,
            'max_participants' => (int) config('calls.max_participants'),
        ];
        if ($call->isMeeting()) {
            $out['scheduled_at'] = $call->scheduled_at ? $call->scheduled_at->toIso8601String() : null;
            $out['duration_min'] = $call->duration_min ? (int) $call->duration_min : null;
            $out['description'] = $call->description;
            $out['guests_allowed'] = (bool) ($call->guests_allowed ?? true);
        }
        if ($call->recording_store) {
            $out['recording_store'] = $call->recording_store;
            $out['recording_expires_at'] = $call->recording_expires_at ? $call->recording_expires_at->toIso8601String() : null;
        }
        if ($withPeople) {
            $rows = $call->participants()->with('user:id,name,profile_pic,user_role,employee_team')->get();
            $out['participants'] = $rows->map(fn ($p) => [
                'user_id' => (int) $p->user_id,
                'name' => $p->user->name ?? 'Unknown',
                'profile_pic' => $p->user->profile_pic ?? null,
                'role' => $p->role,
                'status' => $p->status,
                'joined_at' => $p->joined_at ? $p->joined_at->toIso8601String() : null,
            ])->values();
            $out['joined'] = $rows->where('status', 'joined')->count();
        }

        return $out;
    }
}
