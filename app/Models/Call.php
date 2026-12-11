<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Call extends Model
{
    protected $guarded = [];

    protected $casts = [
        'record' => 'boolean',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'recording_expires_at' => 'datetime',
        'guests_allowed' => 'boolean',
    ];

    public function participants()
    {
        return $this->hasMany(CallParticipant::class);
    }

    public function guests()
    {
        return $this->hasMany(CallGuest::class);
    }

    public function host()
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    /** The LiveKit room. Calls that are not recorded use another prefix so the recorder ignores them. */
    public function roomName(): string
    {
        return ($this->record ? 'call-' : 'live-') . $this->code;
    }

    public function isEnded(): bool
    {
        return $this->status === 'ended';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isMeeting(): bool
    {
        return $this->kind === 'meeting';
    }

    /** The meeting-links tables / columns come from a database update; until then everything works without them. */
    public static function hasGuestsTable(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Schema::hasTable('call_guests');
            } catch (\Throwable $e) {
                $has = false;
            }
        }

        return $has;
    }

    /** Everybody in the room right now: team members and guests. */
    public function joinedTotal(): int
    {
        $n = CallParticipant::where('call_id', $this->id)->where('status', 'joined')->count();
        if (self::hasGuestsTable()) {
            $n += CallGuest::where('call_id', $this->id)->where('status', 'joined')->count();
        }

        return $n;
    }

    /** When a scheduled meeting is planned to finish (null for an instant meeting). */
    public function scheduledEnd(): ?Carbon
    {
        if (!$this->scheduled_at) {
            return null;
        }

        return $this->scheduled_at->copy()->addMinutes(max(5, (int) ($this->duration_min ?: 60)));
    }

    /** Seconds until a scheduled meeting opens to everyone (0 when it is open, or was never scheduled). */
    public function opensInSeconds(): int
    {
        if (!$this->scheduled_at) {
            return 0;
        }
        $opens = $this->scheduled_at->copy()->subMinutes((int) config('calls.guests.open_before_min', 15));

        return max(0, (int) now()->diffInSeconds($opens, false));
    }
}
