<?php

namespace App\Support;

/**
 * Money is added up in whole paise so that no fraction is ever lost.
 */
final class Money
{
    public static function toPaise(string|float|int|null $rupees): int
    {
        return (int) round((float) $rupees * 100);
    }

    public static function fromPaise(int $paise): string
    {
        return number_format($paise / 100, 2, '.', '');
    }

    public static function format(string|float|int|null $rupees): string
    {
        $amount = (float) $rupees;

        return ($amount < 0 ? '-' : '').'₹'.number_format(abs($amount), 2);
    }
}
