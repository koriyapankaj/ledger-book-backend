<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('delete_budget')]
#[Description('Move one budget to the trash. Entries are not touched, and it can be restored. Without confirm it deletes nothing and reads the budget back.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteBudget extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate(['id' => ['required', 'integer'], 'confirm' => ['nullable', 'boolean']]);
        $budget = $this->budgetById($user, $data['id']);
        $current = Present::budget($budget);

        if (! $this->confirmed($request)) {
            return $this->askFirst('This budget would be deleted.', ['budget' => $current]);
        }

        $this->countRemoval($user);
        $budget->delete();

        return $this->done("The budget for {$current['category']} is in the trash. restore_budget with id {$budget->id} brings it back.", ['budget' => $current], before: $current);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Budget id from list_budgets')->required(),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this'),
        ];
    }
}
