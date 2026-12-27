<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_entry')]
#[Description('Show one entry in full, also when it is in the trash.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class GetEntry extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $id = $request->validate(['id' => ['required', 'integer']])['id'];

        $entry = $user->transactions()->withTrashed()->find($id)
            ?? throw new LedgerException("There is no entry with id {$id} in your ledger. Use find_entries to get the right id.");

        $days = $entry->billEntries()->with(['billAccount', 'transaction'])->get()->map(Present::billEntry(...))->all();

        return $this->answer(['entry' => Present::entry($entry) + ($days ? ['bill_days' => $days] : [])]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Entry id from find_entries')->required(),
        ];
    }
}
