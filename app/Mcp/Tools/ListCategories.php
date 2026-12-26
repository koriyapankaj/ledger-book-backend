<?php

namespace App\Mcp\Tools;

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

#[Name('list_categories')]
#[Description('List the categories. Use these exact names in other tools. "Food > Groceries" means Groceries inside Food.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListCategories extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $request->validate([
            'type' => ['nullable', Rule::in(['income', 'expense'])],
            'include_archived' => ['nullable', 'boolean'],
        ]);

        $categories = $user->categories()->with('parent')
            ->when($request->get('type'), fn ($query, $type) => $query->where('type', $type))
            ->when(! $request->boolean('include_archived'), fn ($query) => $query->active())
            ->get();

        return $this->answer([
            'categories' => $categories->map(Present::category(...))->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(['income', 'expense'])->description('Only this kind'),
            'include_archived' => $schema->boolean()->description('Also show archived categories'),
        ];
    }
}
