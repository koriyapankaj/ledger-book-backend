<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Category;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('find_entries')]
#[Description('Find entries, newest first. Without filters it returns the most recent ones. Each has the id that the other entry tools need.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class FindEntries extends LedgerTool
{
    private const TYPES = ['income', 'expense', 'transfer', 'lent', 'borrowed', 'repayment_in', 'repayment_out'];

    protected function run(Request $request, User $user): ResponseFactory
    {
        $filters = $request->validate([
            'account' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', Rule::in(self::TYPES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'text' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'only_trash' => ['nullable', 'boolean'],
        ]);
        $limit = (int) ($filters['limit'] ?? 20);

        $query = $user->transactions()
            ->when($request->boolean('only_trash'), fn ($query) => $query->onlyTrashed())
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('transaction_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('transaction_date', '<=', $to))
            ->when($filters['text'] ?? null, fn ($query, $text) => $query->where(fn ($match) => $match
                ->where('title', 'like', "%{$text}%")
                ->orWhere('description', 'like', "%{$text}%")
                ->orWhere('reference_number', 'like', "%{$text}%")));

        if (isset($filters['account'])) {
            $ids = $this->matching($user->accounts()->get(), $filters['account'], 'account');
            $query->where(fn ($either) => $either->whereIn('account_id', $ids)->orWhereIn('to_account_id', $ids));
        }

        if (isset($filters['category'])) {
            $ids = $this->matching($user->categories()->with('parent')->get(), $filters['category'], 'category');
            // A parent category includes its subcategories.
            $query->whereIn('category_id', $user->categories()->whereIn('parent_id', $ids)->pluck('id')->merge($ids));
        }

        $entries = $query->orderByDesc('transaction_date')->orderByDesc('id')->limit($limit + 1)->get();

        return $this->answer([
            'entries' => $entries->take($limit)->map(Present::entry(...))->values()->all(),
            'more' => $entries->count() > $limit,
        ]);
    }

    /**
     * Archived ones count too: this only looks back.
     */
    private function matching($records, string $name, string $kind)
    {
        $ids = $records->filter(fn ($record) => $this->sameName($record->name, $name)
            || ($record instanceof Category && $this->sameName($record->path(), $name)))->pluck('id');

        return $ids->isNotEmpty() ? $ids : throw new LedgerException("There is no {$kind} named \"{$name}\".");
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'account' => $schema->string()->description('Account name; also finds transfers into it'),
            'category' => $schema->string()->description('Category name; a parent includes its subcategories'),
            'type' => $schema->string()->enum(self::TYPES),
            'from' => $schema->string()->description('First date, YYYY-MM-DD'),
            'to' => $schema->string()->description('Last date, YYYY-MM-DD'),
            'text' => $schema->string()->description('Words in the note, description or reference'),
            'limit' => $schema->integer()->min(1)->max(50)->description('How many, 20 if left out'),
            'only_trash' => $schema->boolean()->description('Look only at deleted entries'),
        ];
    }
}
