<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\CallGuest;
use App\Models\CallParticipant;
use App\Services\CallRecordings;
use App\Services\CallSignal;
use App\Services\LiveKit;
use App\Services\OneDriveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Machine-to-machine endpoints used only by the call server: LiveKit's webhook, and the recorder that uploads
 * finished meetings to OneDrive. None of them use a user login; each one checks a shared secret / signature.
 */
class CallInternalController extends Controller
{
    private function recorderAllowed(Request $request): bool
    {
        $secret = (string) config('calls.recorder_secret');

        return $secret !== '' && hash_equals($secret, (string) $request->bearerToken());
    }

    /** POST /api/livekit/webhook - the call server reports rooms closing, so a call never stays "live" by mistake. */
    public function webhook(Request $request)
    {
        if (!config('calls.enabled') || !LiveKit::verifyWebhook($request->header('Authorization'), $request->getContent())) {
            return response('unauthorized', 401);
        }
        $event = $request->json('event');
        $room = $request->json('room.name');
        $code = is_string($room) ? preg_replace('/^(call|live)-/', '', $room) : null;
        $call = $code ? Call::where('code', $code)->first() : null;
        if (!$call) {
            return response('ok');
        }

        if ($event === 'participant_left') {
            $identity = $request->json('participant.identity');
            if (is_numeric($identity)) {
                CallParticipant::where('call_id', $call->id)->where('user_id', (int) $identity)->where('status', 'joined')
                    ->update(['status' => 'left', 'left_at' => now()]);
            } elseif (Call::hasGuestsTable() && ($gid = CallGuest::idFromIdentity($identity)) !== null) {
                CallGuest::where('call_id', $call->id)->where('id', $gid)->where('status', 'joined')->update(['status' => 'left', 'left_at' => now()]);
            }
        } elseif ($event === 'participant_joined') {
            $identity = $request->json('participant.identity');
            if (is_numeric($identity)) {
                CallParticipant::where('call_id', $call->id)->where('user_id', (int) $identity)->where('status', '!=', 'joined')
                    ->update(['status' => 'joined', 'left_at' => null]);
            }
        } elseif ($event === 'room_finished' && !$call->isEnded() && !$call->isCancelled()) {
            // A scheduled meeting whose room emptied before its time (somebody tested it early), with nothing recorded yet,
            // is not over: it goes back to "scheduled" so the people invited can still join at the right time.
            $scheduledEnd = $call->scheduledEnd();
            if ($call->isMeeting() && $scheduledEnd && now()->lt($scheduledEnd) && $call->recording_state === 'none') {
                $call->update(['status' => 'scheduled']);
            } else {
                $updates = ['status' => 'ended', 'ended_at' => now()];
                if ($call->recording_state === 'recording') {
                    $updates['recording_state'] = 'processing';
                }
                $call->update($updates);
                CallSignal::cancel($call->code, 'ended');
            }
            CallParticipant::where('call_id', $call->id)->where('status', 'joined')->update(['status' => 'left', 'left_at' => now()]);
            if (Call::hasGuestsTable()) {
                CallGuest::where('call_id', $call->id)->where('status', 'joined')->update(['status' => 'left', 'left_at' => now()]);
            }
        }

        return response('ok');
    }

    /** POST /api/internal/calls/recording/plan - "keep it here (vps) or upload it to OneDrive?" */
    public function plan(Request $request)
    {
        if (!$this->recorderAllowed($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return response()->json(['store' => CallRecordings::store(), 'retention_days' => CallRecordings::retentionDays()]);
    }

    /** POST /api/internal/calls/recording/upload-session - the recorder asks where to put a finished meeting. */
    public function uploadSession(Request $request)
    {
        if (!$this->recorderAllowed($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $data = $request->validate(['code' => 'required|string|max:24', 'filename' => 'required|string|max:160', 'size' => 'required|integer|min:1']);
        $call = Call::where('code', $data['code'])->first();
        if (!$call) {
            return response()->json(['message' => 'Unknown call'], 404);
        }
        if ($call->recording_state === 'deleted') {
            return response()->json(['message' => 'This meeting was deleted; discard the recording.'], 410);
        }

        $stamp = ($call->started_at ?: $call->created_at ?: now());
        $folder = trim((string) config('calls.onedrive_folder'), '/') . '/' . $stamp->format('Y-m');
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $data['filename']);
        $path = $folder . '/' . $name;

        try {
            $url = (new OneDriveService())->createUploadSession($path);
        } catch (\Throwable $e) {
            \Log::error('Recording upload session failed: ' . $e->getMessage());

            return response()->json(['message' => 'OneDrive is not available right now.'], 502);
        }

        return response()->json(['upload_url' => $url, 'path' => $path]);
    }

    /** POST /api/internal/calls/recording/complete - the file is in OneDrive; the portal can now play it. */
    public function complete(Request $request)
    {
        if (!$this->recorderAllowed($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        // The recording stays on the call server ("vps"): the recorder says which files it kept.
        if ($request->input('store') === 'vps') {
            return $this->completeOnServer($request);
        }
        $data = $request->validate([
            'code' => 'required|string|max:24',
            'path' => 'required|string|max:500',
            'size' => 'required|integer|min:1',
            'seconds' => 'nullable|integer|min:0',
            'thumb' => 'nullable|string|max:400000', // small JPEG, base64
        ]);
        $call = Call::where('code', $data['code'])->first();
        if (!$call) {
            return response()->json(['message' => 'Unknown call'], 404);
        }
        if ($call->recording_state === 'deleted') {
            // deleted while the file was uploading: take the file back out of OneDrive and keep the meeting deleted
            try {
                (new OneDriveService())->delete($data['path']);
            } catch (\Throwable $e) {
                \Log::info('Late recording could not be removed: ' . $e->getMessage());
            }

            return response()->json(['ok' => true, 'discarded' => true]);
        }
        $call->update([
            'recording_state' => 'ready',
            'recording_path' => $data['path'],
            'recording_size' => $data['size'],
            'recording_seconds' => $data['seconds'] ?? null,
        ]);
        // The preview picture is a bonus: if it cannot be stored the recording is still fully usable.
        if (!empty($data['thumb'])) {
            $this->storeThumb($call->fresh(), $data['thumb']);
        }

        return response()->json(['ok' => true]);
    }

    /** The recording is kept on the call server. Stores where it is and when it will be removed. */
    private function completeOnServer(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:24',
            'file' => 'required|string|max:160',
            'thumb_file' => 'nullable|string|max:160',
            'size' => 'required|integer|min:1',
            'seconds' => 'nullable|integer|min:0',
        ]);
        if (!CallRecordings::validFile($data['file']) || (!empty($data['thumb_file']) && !CallRecordings::validFile($data['thumb_file']))) {
            return response()->json(['message' => 'Bad file name'], 422);
        }
        $call = Call::where('code', $data['code'])->first();
        if (!$call) {
            return response()->json(['message' => 'Unknown call'], 404);
        }
        if ($call->recording_state === 'deleted') {
            // the meeting was deleted while the video was being prepared: tell the recorder to throw it away
            return response()->json(['ok' => true, 'discarded' => true]);
        }
        $update = [
            'recording_state' => 'ready',
            'recording_store' => 'vps',
            'recording_path' => $data['file'],
            'recording_size' => $data['size'],
            'recording_seconds' => $data['seconds'] ?? null,
            'recording_expires_at' => now()->addDays(CallRecordings::retentionDays()),
        ];
        if (Schema::hasColumn('calls', 'recording_thumb')) {
            $update['recording_thumb'] = $data['thumb_file'] ?? null;
        }
        $call->update($update);

        return response()->json(['ok' => true, 'expires_at' => $call->fresh()->recording_expires_at?->toIso8601String()]);
    }

    /** Keeps the picture next to the video in OneDrive (same name, .jpg). Never throws. */
    private function storeThumb(Call $call, string $base64): bool
    {
        try {
            if (!Schema::hasColumn('calls', 'recording_thumb') || !$call->recording_path) {
                return false;
            }
            $bytes = base64_decode($base64, true);
            if ($bytes === false || strlen($bytes) < 200 || strlen($bytes) > 300000 || substr($bytes, 0, 2) !== "\xFF\xD8") {
                return false; // not a small JPEG
            }
            $path = preg_replace('/\.mp4$/i', '', $call->recording_path) . '.jpg';
            $res = (new OneDriveService())->upload($path, $bytes);
            if (!$res->successful()) {
                return false;
            }
            $call->update(['recording_thumb' => $path]);

            return true;
        } catch (\Throwable $e) {
            \Log::info('Recording thumbnail not stored: ' . $e->getMessage());

            return false;
        }
    }

    /** GET /api/internal/calls/recording/needs-thumb - older recordings without a picture (for the one-off backfill). */
    public function needsThumb(Request $request)
    {
        if (!$this->recorderAllowed($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        if (!Schema::hasColumn('calls', 'recording_thumb')) {
            return response()->json(['items' => []]);
        }
        $drive = null;
        $items = [];
        foreach (Call::where('recording_state', 'ready')->whereNull('recording_thumb')->whereNotNull('recording_path')->orderByDesc('id')->limit(15)->get() as $c) {
            try {
                $drive = $drive ?: new OneDriveService();
                $items[] = ['code' => $c->code, 'seconds' => $c->recording_seconds, 'url' => $drive->getDirectFileUrl($c->recording_path)];
            } catch (\Throwable $e) {
                // a missing file is skipped
            }
        }

        return response()->json(['items' => $items]);
    }

    /** POST /api/internal/calls/recording/failed - the recorder could not start a recording for this call. */
    public function recordingFailed(Request $request)
    {
        if (!$this->recorderAllowed($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $data = $request->validate(['code' => 'required|string|max:24']);
        $call = Call::where('code', $data['code'])->first();
        // only a recording that is still waiting and has no file; anything already stored or deleted stays as it is
        if ($call && $call->isEnded() && in_array($call->recording_state, ['recording', 'processing'], true) && !$call->recording_path) {
            $call->update(['recording_state' => 'none']);
        }

        return response()->json(['ok' => true]);
    }

    /** POST /api/internal/calls/recording/thumb - the backfill hands in one picture. */
    public function saveThumb(Request $request)
    {
        if (!$this->recorderAllowed($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $data = $request->validate(['code' => 'required|string|max:24', 'thumb' => 'required|string|max:400000']);
        $call = Call::where('code', $data['code'])->where('recording_state', 'ready')->first();
        if (!$call) {
            return response()->json(['message' => 'Unknown call'], 404);
        }

        return response()->json(['ok' => $this->storeThumb($call, $data['thumb'])]);
    }
}
