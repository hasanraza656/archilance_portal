<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One thing the HR team did about a person on the "needs attention" page: contacted them, left a note, or snoozed them. */
class HrFollowup extends Model
{
    protected $table = 'hr_followups';
    protected $guarded = [];
    public $timestamps = false;

    protected $casts = [
        'snooze_until' => 'date:Y-m-d',
        'created_at' => 'datetime',
    ];

    public function author()
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
