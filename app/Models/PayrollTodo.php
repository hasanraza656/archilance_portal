<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One item on a payroll month's to-do checklist. Soft-deleted so a deletion can be undone.
 */
class PayrollTodo extends Model
{
    use SoftDeletes;

    protected $table = 'payroll_todos';

    protected $guarded = [];

    protected $casts = [
        'month'     => 'date:Y-m-d',
        'due_on'    => 'date:Y-m-d',
        'is_done'   => 'boolean',
        'important' => 'boolean',
        'done_at'   => 'datetime',
    ];
}
