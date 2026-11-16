<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Call extends Model
{
    protected $guarded = [];

    protected $casts = [
        'record' => 'boolean',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function participants()
    {
        return $this->hasMany(CallParticipant::class);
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
}
