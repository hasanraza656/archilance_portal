<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Someone who joined a meeting link without an Archilance account. Their LiveKit identity is "g" + id. */
class CallGuest extends Model
{
    protected $guarded = [];

    protected $casts = [
        'joined_at' => 'datetime',
        'left_at' => 'datetime',
    ];

    public function call()
    {
        return $this->belongsTo(Call::class);
    }

    public function identity(): string
    {
        return 'g' . $this->id;
    }

    /** "g12" -> 12, anything else -> null */
    public static function idFromIdentity(mixed $identity): ?int
    {
        return is_string($identity) && preg_match('/^g(\d{1,12})$/', $identity, $m) ? (int) $m[1] : null;
    }
}
