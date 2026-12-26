<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Budget;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_budgets')]
#[Description('Every budget with what is spent, what is left, the current period and when it resets.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListBudgets extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'category' => ['nullable', 'string', 'max:255'],
            'include_inactive' => ['nullable', 'boolean'],
            'only_trash' => ['nullable', 'boolean'],
        ]);

        $budgets = $user->budgets()
            ->when($request->boolean('only_trash'), fn ($query) => $query->onlyTrashed())
            ->when(! $request->boolean('include_inactive') && ! $request->boolean('only_trash'), fn ($query) => $query->active())
            ->when($data['category'] ?? null, fn ($query, $name) => $query->where('category_id', $this->categoryByName($user, $name, 'expense')->id))
            ->orderBy('id')
            ->get()
            ->map(fn (Budget $budget) => Present::budget($budget))
            // A one-time budget that is over is history, like an inactive one.
            ->when(! $request->boolean('include_inactive') && ! $request->boolean('only_trash'), fn ($all) => $all->where('status', '!=', 'ended'));

        return $this->answer(['budgets' => $budgets->values()->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->description('Only the budgets of this category'),
            'include_inactive' => $schema->boolean()->description('Also show paused and ended budgets'),
            'only_trash' => $schema->boolean()->description('Look only at deleted budgets'),
        ];
    }
}
