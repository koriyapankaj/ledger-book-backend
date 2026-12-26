<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A database transaction for changing one user's ledger.
 */
final class LedgerTransaction
{
    /**
     * The user's row is locked before anything else is read, so changes to one
     * ledger happen one after the other. Without this, two calls at the same
     * moment deadlock, or MariaDB rejects one with "Record has changed since
     * last read". Nesting is fine: the lock is already held then.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        return DB::transaction(function () use ($work) {
            if ($userId = auth()->id()) {
                User::whereKey($userId)->lockForUpdate()->value('id');
            }

            return $work();
        }, attempts: 3);
    }
}
