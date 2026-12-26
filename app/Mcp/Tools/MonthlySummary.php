<?php

namespace App\Mcp\Tools;

use App\Mcp\LedgerTool;
use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('monthly_summary')]
#[Description('Income, spending, what is left, transfers, and spending per category for one month.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class MonthlySummary extends LedgerTool
{
    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? substr($this->today($user), 0, 7);

        return $this->answer($this->transactions->monthlySummary($month));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'month' => $schema->string()->description('YYYY-MM, this month if left out'),
        ];
    }
}
