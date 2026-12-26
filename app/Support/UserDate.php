<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Dates follow the user's own clock. The server runs on UTC, where a new day
 * starts at 05:30 in India.
 */
final class UserDate
{
    public static function today(): CarbonImmutable
    {
        $timezone = auth()->user()?->timezone ?: 'Asia/Kolkata';

        return CarbonImmutable::parse(now($timezone)->toDateString());
    }
}
