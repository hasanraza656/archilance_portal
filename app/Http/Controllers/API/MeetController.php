<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\CallGuest;
use App\Models\User;
use App\Services\LiveKit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The public side of a meeting link: anybody with the link can open it. A signed-in person is recognised (name, picture
 * and email come from their account); anybody else types a name (email is optional) and joins as a guest.
 *
 * No login is required for these two endpoints; they are rate limited and reveal only what the join page needs.
 */
class MeetController extends Controller
{
    private function ready(): bool
    {
        if (!config('calls.enabled') || !LiveKit::configured()) {
            return false;
        }
        try {
            return Schema::hasTable('calls') && Schema::hasColumn('calls', 'scheduled_at');
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function meeting(string $code): ?Call
    {
        return Call::with('host:id,name,profile_pic,gender')->where('code', $code)->where('kind', 'meeting')->first();
    }

    private function calls(): CallController
    {
        return app(CallController::class);
    }

    /** The signed-in person behind this request, if any (a token is optional here). */
    private function viewer(Request $request): ?User
    {
        try {
            return $request->user('sanctum');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function guestsOk(Call $call): bool
    {
        return (bool) config('calls.guests.enabled', true) && (bool) ($call->guests_allowed ?? true) && Call::hasGuestsTable();
    }

    private function gone(Call $call)
    {
        if ($call->isCancelled()) {
            return response()->json(['message' => 'This meeting was cancelled by the host.', 'state' => 'cancelled', 'ended' => true], 410);
        }
        if ($call->isEnded()) {
            return response()->json(['message' => 'This meeting has ended.', 'state' => 'ended', 'ended' => true], 410);
        }

        return null;
    }

    /** GET /api/meet/{code} - what the join page shows before anybody is let in. */
    public function info(Request $request, string $code)
    {
        if (!$this->ready()) {
            return response()->json(['enabled' => false, 'message' => 'Meetings are not available yet.'], 503);
        }
        $call = $this->meeting($code);
        if (!$call) {
            return response()->json(['message' => 'We could not find this meeting. Check the link with the person who sent it.'], 404);
        }
        $me = $this->viewer($request);
        $state = $call->isCancelled() ? 'cancelled' : ($call->isEnded() ? 'ended' : ($call->opensInSeconds() > 0 ? 'waiting' : 'open'));
        $host = $call->host;

        return response()->json([
            'code' => $call->code,
            'title' => $call->title ?: 'Meeting',
            'description' => $call->description,
            'state' => $state,
            'live' => $call->status === 'live' && $call->joinedTotal() > 0,
            'scheduled_at' => $call->scheduled_at ? $call->scheduled_at->toIso8601String() : null,
            'duration_min' => $call->duration_min ? (int) $call->duration_min : null,
            'opens_in' => $state === 'waiting' ? $call->opensInSeconds() : 0,
            'record' => (bool) $call->record,
            'guests_allowed' => $this->guestsOk($call),
            'people' => $call->joinedTotal(),
            'max' => (int) config('calls.max_participants'),
            'host' => $host ? ['name' => $host->name, 'pic_url' => $this->calls()->picUrl($host->profile_pic), 'gender' => $host->gender] : null,
            'me' => $me ? ['name' => $me->name, 'email' => $me->email, 'pic_url' => $this->calls()->picUrl($me->profile_pic), 'profile_pic' => $me->profile_pic, 'is_host' => (int) $me->id === (int) $call->host_id] : null,
        ]);
    }

    /** POST /api/meet/{code}/join - signed in: joins as that person. Otherwise: joins as a guest with the name given. */
    public function join(Request $request, string $code)
    {
        if (!$this->ready()) {
            return response()->json(['enabled' => false, 'message' => 'Meetings are not available yet.'], 503);
        }
        $call = $this->meeting($code);
        if (!$call) {
            return response()->json(['message' => 'We could not find this meeting.'], 404);
        }
        if ($gone = $this->gone($call)) {
            return $gone;
        }

        // A signed-in person who may use calls joins exactly as through the portal (recorded as themselves, host controls).
        $me = $this->viewer($request);
        if ($me && $this->calls()->canUseCalls($me)) {
            Auth::setUser($me);

            return $this->calls()->join($code);
        }

        // Everybody else is a guest.
        if (!$this->guestsOk($call)) {
            return response()->json(['message' => 'This meeting is open to signed-in Archilance accounts only. Please sign in to join.', 'needs_login' => true], 403);
        }
        $data = $request->validate([
            'name' => 'required|string|min:2|max:60',
            'email' => 'nullable|email|max:190',
        ], ['name.required' => 'Please type your name so the others know who you are.', 'name.min' => 'Please type your name (at least 2 letters).', 'email.email' => 'That email address does not look right. You can also leave it empty.']);
        $name = Str::of((string) $data['name'])->stripTags()->replaceMatches('/[\x00-\x1F\x7F]+/u', ' ')->squish()->limit(60, '')->toString();
        if (mb_strlen($name) < 2) {
            return response()->json(['message' => 'Please type your name (at least 2 letters).', 'errors' => ['name' => ['Please type your name (at least 2 letters).']]], 422);
        }

        if ($call->opensInSeconds() > 0) {
            return response()->json(['message' => 'This meeting has not opened yet.', 'opens_in' => $call->opensInSeconds(), 'scheduled_at' => $call->scheduled_at?->toIso8601String()], 425);
        }
        if ($call->joinedTotal() >= (int) config('calls.max_participants')) {
            return response()->json(['message' => 'This meeting is full.', 'full' => true], 409);
        }

        $guest = CallGuest::create([
            'call_id' => $call->id,
            'name' => $name,
            'email' => !empty($data['email']) ? mb_strtolower(trim($data['email'])) : null,
            'ip' => mb_substr((string) $request->ip(), 0, 45),
            'status' => 'joined',
            'joined_at' => now(),
        ]);

        $updates = [];
        if ($call->status !== 'live') {
            $updates = ['status' => 'live', 'started_at' => $call->started_at ?: now()];
            LiveKit::createRoom($call->roomName(), (int) config('calls.max_participants'));
        }
        if ($call->record && $call->recording_state === 'none' && $call->joinedTotal() >= 2) {
            $updates['recording_state'] = 'recording';
        }
        if ($updates) {
            $call->update($updates);
        }

        $token = LiveKit::joinToken($call->roomName(), $guest->identity(), $name, ['avatar' => null, 'role' => 'guest', 'guest' => true, 'admin' => false]);

        return response()->json([
            'url' => LiveKit::url(),
            'token' => $token,
            // only what the room needs: nothing about who else was invited
            'call' => [
                'code' => $call->code, 'kind' => 'meeting', 'title' => $call->title ?: 'Meeting', 'status' => 'live',
                'url' => rtrim((string) config('calls.portal_url'), '/') . '/meet/' . $call->code,
                'record' => (bool) $call->record, 'recording_state' => $call->fresh()->recording_state,
                'participants' => [], 'joined' => $call->joinedTotal(),
            ],
            'me' => ['id' => null, 'identity' => $guest->identity(), 'guest' => true, 'name' => $name, 'role' => 'guest', 'moderator' => false, 'admin' => false],
        ]);
    }
}
