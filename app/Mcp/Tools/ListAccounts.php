<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Account;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_accounts')]
#[Description('List the accounts with their current balances, and the total the user owns, owes, and is worth. Use these exact names in other tools.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListAccounts extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $request->validate(['include_archived' => ['nullable', 'boolean']]);

        $accounts = $user->accounts()
            ->when(! $request->boolean('include_archived'), fn ($query) => $query->active())
            ->orderBy('name')
            ->get();

        // The same totals as in the app.
        $counted = $accounts->where('is_active', true)->where('include_in_total', true);
        $sum = fn (string $type): int => $counted->where('type', $type)->sum(fn (Account $account) => Money::toPaise($account->balance));

        return $this->answer([
            'accounts' => $accounts->map(Present::account(...))->all(),
            'assets' => $sum('asset') / 100,
            'liabilities' => $sum('liability') / 100,
            'total' => ($sum('asset') - $sum('liability')) / 100,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'include_archived' => $schema->boolean()->description('Also show archived accounts'),
        ];
    }
}
