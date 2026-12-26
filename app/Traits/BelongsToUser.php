<?php

namespace App\Traits;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps every record private to its owner, whichever way the user logged in
 * (Sanctum token, OAuth token or session).
 *
 * Without a logged-in user (seeders, console) nothing is filtered.
 */
trait BelongsToUser
{
    protected static function bootBelongsToUser(): void
    {
        static::addGlobalScope('user_scope', function (Builder $builder) {
            if (($userId = static::currentUserId()) !== null) {
                $builder->where($builder->qualifyColumn('user_id'), $userId);
            }
        });

        static::creating(function (Model $model) {
            $model->user_id ??= static::currentUserId();
        });

        // Second line of defence: even a record loaded without the filter
        // cannot be changed, deleted, restored or handed over.
        static::updating(static::ensureOwnedByCurrentUser(...));
        static::deleting(static::ensureOwnedByCurrentUser(...));
        static::registerModelEvent('restoring', static::ensureOwnedByCurrentUser(...));
    }

    protected static function currentUserId(): ?int
    {
        // The auth middleware makes the guard that logged the user in the default one.
        return auth()->id() ?? auth('sanctum')->id();
    }

    protected static function ensureOwnedByCurrentUser(Model $model): void
    {
        $userId = static::currentUserId();

        if ($userId === null) {
            return;
        }

        if ((int) $model->getOriginal('user_id') !== $userId || (int) $model->user_id !== $userId) {
            throw new AuthorizationException('This record belongs to another user.');
        }
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope to bypass user filtering (use with caution - for admin purposes)
     */
    public function scopeWithoutUserScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope('user_scope');
    }

    /**
     * Scope to filter by specific user (useful for admin features)
     */
    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->withoutGlobalScope('user_scope')
            ->where($query->qualifyColumn('user_id'), $userId);
    }
}
