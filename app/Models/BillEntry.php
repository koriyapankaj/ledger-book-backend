<?php

namespace App\Models;

use App\Traits\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What was taken on one day. Only a record: it moves no money.
 */
class BillEntry extends Model
{
    use BelongsToUser, SoftDeletes;

    protected $fillable = [
        'user_id',
        'bill_account_id',
        'entry_date',
        'quantity',
        'rate',
        'amount',
        'note',
        'transaction_id',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'quantity' => 'decimal:3',
        'rate' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    // Relationships
    public function billAccount(): BelongsTo
    {
        return $this->belongsTo(BillAccount::class);
    }

    /** The payment that settled this day. */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    // Scopes
    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->whereNull('transaction_id');
    }

    // Helper Methods
    public function isPaid(): bool
    {
        return $this->transaction_id !== null;
    }
}
