<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The first and last day to look at, both included. Null means no limit.
 */
final readonly class DateRange
{
    public const NAMES = ['today', 'week', 'month', 'year', 'last_year'];

    public function __construct(public ?string $from = null, public ?string $to = null) {}

    /**
     * An unknown name means all dates.
     */
    public static function named(?string $name): self
    {
        $today = UserDate::today();

        [$from, $to] = match ($name) {
            'today' => [$today, $today],
            'week' => [$today->startOfWeek(), $today->endOfWeek()],
            'month' => [$today->startOfMonth(), $today->endOfMonth()],
            'year' => [$today->startOfYear(), $today->endOfYear()],
            'last_year' => [$today->subYearNoOverflow()->startOfYear(), $today->subYearNoOverflow()->endOfYear()],
            default => [null, null],
        };

        return new self($from?->toDateString(), $to?->toDateString());
    }

    /**
     * Exact dates win over a named period.
     */
    public static function fromRequest(Request $request, ?string $default = null): self
    {
        $request->validate(['start_date' => ['nullable', 'date'], 'end_date' => ['nullable', 'date']]);

        if ($request->filled('start_date') || $request->filled('end_date')) {
            return new self(
                $request->date('start_date')?->toDateString(),
                $request->date('end_date')?->toDateString(),
            );
        }

        return self::named($request->input('period', $default));
    }
}
