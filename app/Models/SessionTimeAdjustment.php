<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SessionTimeAdjustment extends Model
{
    protected $fillable = ['session_id', 'start_time', 'end_time', 'closed_by_watchdog'];

    protected $casts = [
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'closed_by_watchdog' => 'boolean',
    ];

    public function session()
    {
        return $this->belongsTo(WorkSession::class);
    }
}
