<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class WorkSession extends Model
{
     protected $guarded = [];

     // The OneDrive path of a manual-time attachment is never sent to the browser; it gets `has_proof` instead.
     protected $hidden = ['proof_path'];
     protected $appends = ['has_proof'];

     public function getHasProofAttribute(): bool
     {
          return !empty($this->attributes['proof_path'] ?? null);
     }

     public function screenshots()
     {
          return $this->hasMany(Screenshot::class, 'session_id');
     }

     public function userDetail()
     {
        return $this->belongsTo(User::class, 'user_id');
     }

      public function taskDetail()
     {
        return $this->belongsTo(ProjectTask::class, 'task_id');
     }
     
     public function idleTimes()
    {
        return $this->hasMany(SessionTimeAdjustment::class, 'session_id');
    }

    /**
     * Whether we are still hearing from the desktop app for a RUNNING session.
     *
     *   'live'    — a heartbeat arrived within tracker.pending_after_seconds
     *   'pending' — the app has gone quiet (offline, asleep or closed); whatever
     *               it did since then has not reached the server yet
     *   null      — the session is closed
     *
     * The tracker queues heartbeats while offline and replays them on reconnect,
     * so a session flips back to 'live' as soon as the app is online again.
     */
    public function syncStatus(): ?string
    {
        return static::syncStatusOf($this);
    }

    /**
     * The moment up to which this session's time is CONFIRMED.
     *
     *   closed  — its real end
     *   live    — now(), so the running total keeps ticking
     *   pending — its last heartbeat: time the server has no proof of is not
     *             counted until the app comes back and syncs it
     *
     * Use this instead of now() wherever a running session's end is needed.
     */
    public function confirmedEnd(): Carbon
    {
        return static::confirmedEndOf($this);
    }

    /**
     * syncStatus() for any session row: a model, a DB::table() row or an array.
     * A row loaded without last_heartbeat counts as 'live', i.e. the old now() behaviour.
     */
    public static function syncStatusOf($row): ?string
    {
        if (!is_null(data_get($row, 'end_time'))) {
            return null;
        }

        $last = static::parseOrNull(data_get($row, 'last_heartbeat'));
        if (is_null($last)) {
            return 'live';
        }

        $grace = (int) config('tracker.pending_after_seconds', 420);

        return $last->greaterThan(now()->subSeconds($grace)) ? 'live' : 'pending';
    }

    /** confirmedEnd() for any session row: a model, a DB::table() row or an array. */
    public static function confirmedEndOf($row): Carbon
    {
        $startDate = data_get($row, 'start_date');
        $start = Carbon::parse($startDate . ' ' . data_get($row, 'start_time'));

        $endTime = data_get($row, 'end_time');
        if (!is_null($endTime)) {
            return Carbon::parse((data_get($row, 'end_date') ?? $startDate) . ' ' . $endTime);
        }

        if (static::syncStatusOf($row) === 'live') {
            return now();
        }

        $end = static::parseOrNull(data_get($row, 'last_heartbeat')) ?? $start->copy();
        if ($end->greaterThan(now())) {
            $end = now();
        }

        return $end->lessThan($start) ? $start : $end;
    }

    private static function parseOrNull($value): ?Carbon
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
