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
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('restore_entry')]
#[Description('Bring one deleted entry back from the trash and apply it to the balance again. find_entries with only_trash shows what is there.')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RestoreEntry extends LedgerTool
{
    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $entry = $this->entry($user, $request->validate(['id' => ['required', 'integer']])['id'], inTrash: true);
        $this->ensureAccountsOpen($entry);

        $restored = Present::entry($this->transactions->restoreTransaction($entry));

        return $this->done("Entry {$entry->id} is back.", ['entry' => $restored], after: $restored);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Id of the entry in the trash')->required(),
        ];
    }
}
