<?php

namespace App\Mcp;

use App\Exceptions\LedgerException;
use App\Models\Category;
use App\Models\User;
use App\Support\DateRange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * The filters that finding entries and reporting on them have in common.
 */
trait FiltersEntries
{
    protected const TYPES = ['income', 'expense', 'transfer', 'lent', 'borrowed', 'repayment_in', 'repayment_out'];

    protected function filterRules(): array
    {
        return [
            'period' => ['nullable', Rule::in([...DateRange::NAMES, 'all'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'account' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'contact' => ['nullable', 'string', 'max:255'],
            'text' => ['nullable', 'string', 'max:100'],
            'min_amount' => ['nullable', 'numeric'],
            'max_amount' => ['nullable', 'numeric'],
        ];
    }

    protected function filterSchema(JsonSchema $schema, string $defaultPeriod): array
    {
        return [
            'period' => $schema->string()->enum([...DateRange::NAMES, 'all'])->description("Named period; {$defaultPeriod} if no dates are given. Weeks start on Monday"),
            'from' => $schema->string()->description('First day, YYYY-MM-DD; wins over period'),
            'to' => $schema->string()->description('Last day, YYYY-MM-DD; wins over period'),
            'account' => $schema->string()->description('Account name; also finds transfers into it'),
            'category' => $schema->string()->description('Category name; a main category includes its subcategories'),
            'contact' => $schema->string()->description('Contact name'),
            'text' => $schema->string()->description('Words in the note, description or reference'),
            'min_amount' => $schema->number()->description('Only entries of at least this many rupees'),
            'max_amount' => $schema->number()->description('Only entries of at most this many rupees'),
        ];
    }

    protected function range(array $filters, string $defaultPeriod): DateRange
    {
        return isset($filters['from']) || isset($filters['to'])
            ? new DateRange($filters['from'] ?? null, $filters['to'] ?? null)
            : DateRange::named($filters['period'] ?? $defaultPeriod);
    }

    protected function filter(HasMany $entries, User $user, array $filters, DateRange $range): HasMany
    {
        $entries->within($range)
            ->when($filters['min_amount'] ?? null, fn (Builder $query, $amount) => $query->where('amount', '>=', $amount))
            ->when($filters['max_amount'] ?? null, fn (Builder $query, $amount) => $query->where('amount', '<=', $amount))
            ->when($filters['text'] ?? null, fn (Builder $query, $text) => $query->where(fn (Builder $match) => $match
                ->where('title', 'like', "%{$text}%")
                ->orWhere('description', 'like', "%{$text}%")
                ->orWhere('reference_number', 'like', "%{$text}%")));

        if (isset($filters['account'])) {
            $ids = $this->matching($user->accounts()->get(), $filters['account'], 'account');
            $entries->where(fn (Builder $either) => $either->whereIn('account_id', $ids)->orWhereIn('to_account_id', $ids));
        }

        if (isset($filters['category'])) {
            $ids = $this->matching($user->categories()->with('parent')->get(), $filters['category'], 'category');
            $entries->whereIn('category_id', $user->categories()->whereIn('parent_id', $ids)->pluck('id')->merge($ids));
        }

        if (isset($filters['contact'])) {
            $entries->whereIn('contact_id', $this->matching($user->contacts()->get(), $filters['contact'], 'contact'));
        }

        return $entries;
    }

    /**
     * Archived ones count too: this only looks back.
     */
    private function matching(Collection $records, string $name, string $kind): Collection
    {
        $ids = $records->filter(fn ($record) => $this->sameName($record->name, $name)
            || ($record instanceof Category && $this->sameName($record->path(), $name)))->pluck('id');

        if ($ids->isEmpty()) {
            $list = ['account' => 'list_accounts', 'category' => 'list_categories', 'contact' => 'list_contacts'][$kind];

            throw new LedgerException("There is no {$kind} named \"{$name}\". Use {$list} and pass an exact name.");
        }

        return $ids;
    }
}
