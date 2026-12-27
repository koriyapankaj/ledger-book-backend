<?php

namespace App\Mcp\Reports;

use App\Mcp\LedgerTool;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('query_ledger')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class QueryLedger extends LedgerTool
{
    public function description(): string
    {
        $tables = collect(LedgerCopy::TABLES)->map(fn (string $columns, string $table) => "{$table}({$columns})")->implode("\n");

        return <<<TEXT
            Answer any question the other reports cannot, with one SQLite SELECT on a private read-only copy of the user's ledger. Prefer get_summary, report, list_budgets and list_contacts when they fit.

            {$tables}

            entries leaves out the trash. type is income, expense, transfer, lent, borrowed, repayment_in or repayment_out; amount is always positive. For a transfer the money goes from account to to_account. category is a full name such as "Food > Groceries" and main_category is "Food". Contacts with a positive balance owe the user. bills are things taken daily and paid together later, such as milk; bill_entries are their days, not expenses, and paid_on is empty while a day is due. The payment of a bill is a normal expense in entries. Dates are YYYY-MM-DD texts: use strftime() to group them and (select today from info) instead of 'now'. Join tables by name. At most 200 rows come back, so add up in SQL. Recursive queries are not possible.
            TEXT;
    }

    public function shouldRegister(): bool
    {
        return LedgerCopy::isAvailable();
    }

    protected function run(Request $request, User $user): ResponseFactory
    {
        $sql = $request->validate(['sql' => ['required', 'string', 'max:4000']])['sql'];

        return $this->answer((new LedgerCopy($user))->ask($sql));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'sql' => $schema->string()->description('One SQLite SELECT statement')->required(),
        ];
    }
}
