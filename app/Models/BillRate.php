<?php

namespace App\Models;

use App\Traits\BelongsToUser;
use Illuminate\Database\Eloquent\Model;

/**
 * The price of one unit from a day on. Without a day it counts from the start.
 */
class BillRate extends Model
{
    use BelongsToUser;

    protected $fillable = [
        'user_id',
        'bill_account_id',
        'rate',
        'effective_from',
    ];

    protected $casts = [
        'rate' => 'decimal:2',
        'effective_from' => 'date',
    ];
}
