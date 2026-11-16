<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrackerErrorReport extends Model
{
    protected $table = 'tracker_error_reports';

    protected $guarded = [];

    protected $casts = [
        'log_date' => 'date',
        'emailed_at' => 'datetime',
    ];

    /** The grouped problems as an array (never null). */
    public function eventList(): array
    {
        $list = json_decode((string) $this->events, true);

        return is_array($list) ? $list : [];
    }
}
