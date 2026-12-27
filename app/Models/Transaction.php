<?php

namespace App\Models;

use App\Support\DateRange;
use App\Traits\BelongsToUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Transaction extends Model
{
    use BelongsToUser, HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'account_id',
        'to_account_id',
        'category_id',
        'contact_id',
        'transaction_date',
        'title',
        'description',
        'reference_number',
        'metadata',
        'request_id',
        'bill_account_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'transaction_date' => 'date',
        'metadata' => 'array',
    ];

    // Relationships
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** Only for the payment of a bill. */
    public function billAccount(): BelongsTo
    {
        return $this->belongsTo(BillAccount::class);
    }

    /** The days this payment settled. */
    public function billEntries(): HasMany
    {
        return $this->hasMany(BillEntry::class)->orderBy('entry_date');
    }

    // Scopes
    public function scopeOfType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function scopeIncome(Builder $query): Builder
    {
        return $query->where('type', 'income');
    }

    public function scopeExpense(Builder $query): Builder
    {
        return $query->where('type', 'expense');
    }

    public function scopeTransfer(Builder $query): Builder
    {
        return $query->where('type', 'transfer');
    }

    public function scopeWithin(Builder $query, DateRange $range): Builder
    {
        return $query
            ->when($range->from, fn (Builder $query, string $from) => $query->where('transaction_date', '>=', $from))
            // "Before the next day" also works where dates are stored with a time (SQLite).
            ->when($range->to, fn (Builder $query, string $to) => $query->where('transaction_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString()));
    }

    public function scopeRecent(Builder $query, int $days = 30): Builder
    {
        return $query->where('transaction_date', '>=', now()->subDays($days));
    }

    // Helper Methods
    public function isIncome(): bool
    {
        return $this->type === 'income';
    }

    public function isExpense(): bool
    {
        return $this->type === 'expense';
    }

    public function isTransfer(): bool
    {
        return $this->type === 'transfer';
    }

    public function paysBill(): bool
    {
        return $this->bill_account_id !== null;
    }

    public function isDebtRelated(): bool
    {
        return in_array($this->type, ['lent', 'borrowed', 'repayment_in', 'repayment_out']);
    }
}
