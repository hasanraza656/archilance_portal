<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One person's feedback for the HR team (or the record that they skipped the popup). */
class HrFeedback extends Model
{
    protected $table = 'hr_feedback';

    protected $guarded = [];

    protected $casts = [
        'skipped_at' => 'datetime',
        'submitted_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
