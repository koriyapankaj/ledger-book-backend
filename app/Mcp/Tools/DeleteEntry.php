<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('delete_entry')]
#[Description('Move one entry to the trash and undo its effect on the balance. It can be restored. Without confirm it deletes nothing and reads the entry back.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteEntry extends LedgerTool
{
    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $entry = $this->entry($user, $data['id']);
        $this->ensureAccountsOpen($entry);
        $current = Present::entry($entry);

        if (! $this->confirmed($request)) {
            return $this->askFirst('This entry would move to the trash.', ['entry' => $current]);
        }

        $this->countRemoval($user);
        $this->transactions->deleteTransaction($entry);

        return $this->done("Entry {$entry->id} is in the trash. restore_entry with this id brings it back.", ['entry' => $current], before: $current);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Entry id from find_entries')->required(),
            'confirm' => $schema->boolean()->description('true only after the user said yes to deleting exactly this entry'),
        ];
    }
}
