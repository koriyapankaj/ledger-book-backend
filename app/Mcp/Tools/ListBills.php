<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\BillAccount;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_bills')]
#[Description('Monthly bills: things taken daily and paid together later, like milk. For each one the unit, the rate and how much is due, also by month.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class ListBills extends LedgerTool
{
    protected function run(Request $request, User $user): ResponseFactory
    {
        $request->validate(['include_archived' => ['nullable', 'boolean']]);

        $bills = $user->billAccounts()
            ->with(['rates', 'unpaidEntries'])
            ->when(! $request->boolean('include_archived'), fn ($query) => $query->active())
            ->orderBy('name')
            ->get()
            ->map(fn (BillAccount $bill) => Present::bill($bill));

        return $this->answer([
            'total_due' => $bills->sum(fn (array $bill) => Money::toPaise($bill['due'])) / 100,
            'bills' => $bills->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'include_archived' => $schema->boolean()->description('Also show archived bill accounts'),
        ];
    }
}
