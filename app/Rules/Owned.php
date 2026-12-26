<?php

namespace App\Rules;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Validation for ids of other records: they must exist, not be deleted,
 * and belong to the logged-in user.
 */
final class Owned
{
    public static function exists(string $table): Exists
    {
        return Rule::exists($table, 'id')
            ->where('user_id', auth()->id())
            ->withoutTrashed();
    }
}
