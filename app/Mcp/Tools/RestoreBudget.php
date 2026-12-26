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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('restore_budget')]
#[Description('Bring one deleted budget back from the trash.')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RestoreBudget extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $budget = $this->budgetById($user, $request->validate(['id' => ['required', 'integer']])['id'], inTrash: true);
        $budget->restore();
        $saved = Present::budget($budget);

        return $this->done("The budget for {$saved['category']} is back.", ['budget' => $saved], after: $saved);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Budget id from list_budgets with only_trash')->required(),
        ];
    }
}
