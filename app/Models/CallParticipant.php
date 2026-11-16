<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CallParticipant extends Model
{
    protected $guarded = [];

    protected $casts = [
        'joined_at' => 'datetime',
        'left_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function call()
    {
        return $this->belongsTo(Call::class);
    }
}
