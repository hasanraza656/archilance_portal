<?php

namespace App\Console\Commands;

use App\Http\Controllers\API\CallController;
use App\Models\Call;
use App\Models\CallGuest;
use App\Models\CallParticipant;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Housekeeping for meetings. A meeting link stays open for a few minutes after the last person leaves (so somebody who
 * left by mistake can come back); the call server normally closes the empty room by itself. If that message never
 * arrives, this closes the meeting a little later, and hands its recording over to be prepared. Runs every few minutes.
 */
class CallsSweep extends Command
{
    protected $signature = 'calls:sweep';
    protected $description = 'Close meetings that have stayed empty, so recordings are prepared and the list stays correct';

    public function handle(): int
    {
        if (!Schema::hasTable('calls')) {
            return self::SUCCESS;
        }
        $closed = 0;
        $emptyFor = (int) env('CALLS_EMPTY_CLOSE_MIN', 8);
        foreach (Call::where('kind', 'meeting')->where('status', 'live')->limit(100)->get() as $call) {
            if ($call->joinedTotal() > 0) {
                continue;
            }
            $lastLeft = CallParticipant::where('call_id', $call->id)->max('left_at');
            if (Call::hasGuestsTable()) {
                $g = CallGuest::where('call_id', $call->id)->max('left_at');
                $lastLeft = $g && (!$lastLeft || $g > $lastLeft) ? $g : $lastLeft;
            }
            $since = $lastLeft ? Carbon::parse($lastLeft) : ($call->started_at ?: $call->created_at);
            if ($since && $since->gt(now()->subMinutes($emptyFor))) {
                continue;
            }
            $end = $call->scheduledEnd();
            if ($end && now()->lt($end) && $call->recording_state === 'none') {
                $call->update(['status' => 'scheduled']); // somebody tested the room early; the real meeting is still to come
            } else {
                app(CallController::class)->finish($call, 'ended');
            }
            $closed++;
        }
        if ($closed) {
            $this->info("Meetings closed: {$closed}");
        }

        return self::SUCCESS;
    }
}
