<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One person we are considering hiring. Never hard-deleted: "remove" archives or soft-deletes. */
class HiringCandidate extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    /**
     * The position that puts a card at the top of a column. stage_order is unsigned, so when there is no room above
     * the current first card, everything in the column moves down one place and the new card takes 0.
     */
    public static function topOrder(string $stage): int
    {
        $min = static::where('stage', $stage)->min('stage_order');
        if ($min === null) {
            return 0;
        }
        if ((int) $min > 0) {
            return (int) $min - 1;
        }
        static::where('stage', $stage)->increment('stage_order');

        return 0;
    }

    protected $casts = [
        'stage_changed_at' => 'datetime',
        'onboarded_at' => 'datetime',
        'archived_at' => 'datetime',
        'revisit_on' => 'date:Y-m-d',
        'offer_sent_on' => 'date:Y-m-d',
        'joining_date' => 'date:Y-m-d',
        'score' => 'float',
        'experience_years' => 'float',
    ];
}
