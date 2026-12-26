<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('restore_account')]
#[Description('Bring one archived account back so new entries can use it.')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RestoreAccount extends LedgerTool
{
    public function __construct(private readonly AccountService $accounts) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $account = $this->accountById($user, $request->validate(['id' => ['required', 'integer']])['id']);
        $current = Present::account($account);

        if ($account->is_active) {
            throw new LedgerException("{$account->name} is not archived.");
        }

        $after = Present::account($this->accounts->restore($account));

        return $this->done("{$account->name} is back.", ['account' => $after], $current, $after);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Account id from list_accounts with include_archived')->required(),
        ];
    }
}
