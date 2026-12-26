<?php

namespace App\Mcp\Reports;

use App\Mcp\FiltersEntries;
use App\Mcp\LedgerTool;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('report')]
#[Description('Add up entries and group them: spending by category, account, contact, day, week, month or weekday, for any dates and filters. Counts expenses unless other types are given. Each row has the total, number of entries, average and largest.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class Report extends LedgerTool
{
    use FiltersEntries;

    private const GROUPS = ['category', 'main_category', 'account', 'contact', 'type', 'day', 'week', 'month', 'year', 'weekday'];

    protected function run(Request $request, User $user): ResponseFactory
    {
        $filters = $request->validate($this->filterRules() + [
            'types' => ['nullable', 'array'],
            'types.*' => [Rule::in(self::TYPES)],
            'group_by' => ['nullable', Rule::in(self::GROUPS)],
        ]);
        $range = $this->range($filters, 'month');
        $types = ($filters['types'] ?? []) ?: ['expense'];
        $withDeleted = fn ($query) => $query->withTrashed();

        $entries = $this->filter($user->transactions(), $user, $filters, $range)
            ->whereIn('type', $types)
            ->with(['account' => $withDeleted, 'contact' => $withDeleted, 'category' => fn ($query) => $query->withTrashed()->with('parent')])
            ->orderBy('transaction_date')
            ->get();
        $groups = isset($filters['group_by'])
            ? $entries->groupBy(fn (Transaction $entry) => $this->group($entry, $filters['group_by']))
                ->map(fn (Collection $group, string $name) => ['group' => $name] + $this->figures($group))
            : collect();

        // Dates stay in order; everything else starts with the largest.
        $byDate = in_array($filters['group_by'] ?? null, ['day', 'week', 'month', 'year'], true);

        return $this->answer([
            'from' => $range->from,
            'to' => $range->to,
            'types' => $types,
            ...$this->figures($entries),
            'rows' => $groups->unless($byDate, fn (Collection $rows) => $rows->sortByDesc('total'))->values()->all(),
        ]);
    }

    private function group(Transaction $entry, string $by): string
    {
        return match ($by) {
            'category' => $entry->category?->path(),
            'main_category' => $entry->category?->parent->name ?? $entry->category?->name,
            'account' => $entry->account?->name,
            'contact' => $entry->contact?->name,
            'type' => $entry->type,
            'day' => $entry->transaction_date->toDateString(),
            'week' => $entry->transaction_date->startOfWeek()->toDateString(),
            'month' => $entry->transaction_date->format('Y-m'),
            'year' => $entry->transaction_date->format('Y'),
            'weekday' => $entry->transaction_date->format('l'),
        } ?? 'none';
    }

    private function figures(Collection $entries): array
    {
        $amounts = $entries->map(fn (Transaction $entry) => Money::toPaise($entry->amount));

        return [
            'total' => $amounts->sum() / 100,
            'entries' => $amounts->count(),
            'average' => round(($amounts->avg() ?? 0) / 100, 2),
            'largest' => ($amounts->max() ?? 0) / 100,
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'group_by' => $schema->string()->enum(self::GROUPS)->description('One row for each of these; leave out for the total only. Weeks are named by their Monday'),
            'types' => $schema->array()->items($schema->string()->enum(self::TYPES))->description('Kinds of entries, ["expense"] if left out'),
        ] + $this->filterSchema($schema, 'month');
    }
}
