<?php

namespace App\Mcp\Tools;

use App\Mcp\FiltersEntries;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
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
    use FiltersEntries;

    protected function run(Request $request, User $user): ResponseFactory
    {
        $filters = $request->validate($this->filterRules() + [
            'type' => ['nullable', Rule::in(self::TYPES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'only_trash' => ['nullable', 'boolean'],
        ]);
        $limit = (int) ($filters['limit'] ?? 20);

        $entries = $this->filter($user->transactions(), $user, $filters, $this->range($filters, 'all'))
            ->when($request->boolean('only_trash'), fn ($query) => $query->onlyTrashed())
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->orderByDesc('transaction_date')->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        return $this->answer([
            'entries' => $entries->take($limit)->map(Present::entry(...))->values()->all(),
            'more' => $entries->count() > $limit,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->filterSchema($schema, 'all') + [
            'type' => $schema->string()->enum(self::TYPES),
            'limit' => $schema->integer()->min(1)->max(50)->description('How many, 20 if left out'),
            'only_trash' => $schema->boolean()->description('Look only at deleted entries'),
        ];
    }
}
