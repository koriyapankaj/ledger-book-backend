<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\Transaction;
use App\Support\DateRange;
use App\Support\Money;
use App\Support\UserDate;
use Carbon\CarbonImmutable;

/**
 * Works out how much of a budget is used.
 *
 * Without an end date a budget is recurring: it starts again every day, week,
 * month or year, counted from its start date (start on the 25th and it resets
 * on every 25th). With an end date it runs once, over all its days.
 */
class BudgetService
{
    public function progress(Budget $budget): array
    {
        $today = UserDate::today();
        $recurring = $budget->end_date === null;
        [$from, $to] = $recurring ? $this->currentPeriod($budget, $today) : [$budget->start_date, $budget->end_date];

        $categories = $this->countedCategories($budget);
        $amount = Money::toPaise($budget->amount);
        $spent = Money::toPaise(Transaction::expense()
            ->whereIn('category_id', $categories)
            ->within(new DateRange($from->toDateString(), $to->toDateString()))
            ->sum('amount'));

        return [
            'spent_amount' => $spent / 100.0,
            'remaining_amount' => ($amount - $spent) / 100.0,
            'percentage_used' => $amount > 0 ? round($spent / $amount * 100, 1) : 0.0,
            'is_over_budget' => $spent > $amount,
            'is_recurring' => $recurring,
            'status' => match (true) {
                $budget->start_date->toDateString() > $today->toDateString() => 'upcoming',
                ! $recurring && $budget->end_date->toDateString() < $today->toDateString() => 'ended',
                default => 'current',
            },
            'current_period_start' => $from->toDateString(),
            'current_period_end' => $to->toDateString(),
            'resets_on' => $recurring ? $to->addDay()->toDateString() : null,
            'counted_category_ids' => $categories,
        ];
    }

    /**
     * Where a new budget starts, so that it lines up with the calendar.
     */
    public function firstDayOf(string $period): CarbonImmutable
    {
        $today = UserDate::today();

        return match ($period) {
            'daily' => $today,
            'weekly' => $today->startOfWeek(),
            'yearly' => $today->startOfYear(),
            default => $today->startOfMonth(),
        };
    }

    /**
     * The first and last day of the period that today is in (the first period
     * for a budget that has not started yet).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function currentPeriod(Budget $budget, CarbonImmutable $today): array
    {
        $start = CarbonImmutable::parse($budget->start_date->toDateString());
        $months = ($today->year - $start->year) * 12 + $today->month - $start->month;

        // Always counted from the first start date, so the 31st stays the 31st after February.
        $nth = fn (int $n): CarbonImmutable => match ($budget->period) {
            'daily' => $start->addDays($n),
            'weekly' => $start->addWeeks($n),
            'yearly' => $start->addYearsNoOverflow($n),
            default => $start->addMonthsNoOverflow($n),
        };

        $n = match ($budget->period) {
            'daily' => (int) $start->diffInDays($today),
            'weekly' => (int) floor($start->diffInDays($today) / 7),
            'yearly' => $today->year - $start->year,
            default => $months,
        };

        if ($nth($n)->gt($today)) {
            $n--;
        }

        $n = max($n, 0);

        return [$nth($n), $nth($n + 1)->subDay()];
    }

    /**
     * @return array<int, int>
     */
    private function countedCategories(Budget $budget): array
    {
        $children = $budget->include_subcategories
            ? $budget->category?->children()->orderBy('id')->pluck('id')->all() ?? []
            : [];

        return [$budget->category_id, ...$children];
    }
}
