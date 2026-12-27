<?php

namespace App\Models;

use App\Traits\BelongsToUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One vendor whose things are taken daily and paid together later, like milk.
 */
class BillAccount extends Model
{
    use BelongsToUser, SoftDeletes;

    protected $fillable = [
        'user_id',
        'category_id',
        'name',
        'unit',
        'notes',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    // Relationships
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function rates(): HasMany
    {
        return $this->hasMany(BillRate::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(BillEntry::class);
    }

    public function unpaidEntries(): HasMany
    {
        return $this->entries()->unpaid()->orderBy('entry_date');
    }

    // Scopes
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
