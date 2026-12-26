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
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('archive_account')]
#[Description('Archive one empty account, also when the user says "delete": it is hidden for new entries, its history stays, and it can be restored. Refused while it holds money. Without confirm it changes nothing and reads the account back.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class ArchiveAccount extends LedgerTool
{
    public function __construct(private readonly AccountService $accounts) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $account = $this->accountById($user, $data['id']);
        $current = Present::account($account);

        if (! $account->is_active) {
            throw new LedgerException("{$account->name} is already archived.");
        }

        if (! $this->confirmed($request)) {
            // Say no right away rather than after the user has agreed.
            $this->accounts->ensureEmpty($account);

            return $this->askFirst('This account would be archived.', ['account' => $current]);
        }

        $this->countRemoval($user);
        $after = Present::account($this->accounts->archive($account));

        return $this->done("{$account->name} is archived. restore_account with id {$account->id} brings it back.", ['account' => $after], $current, $after);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Account id from list_accounts')->required(),
            'confirm' => $schema->boolean()->description('true only after the user said yes to archiving exactly this account'),
        ];
    }
}
