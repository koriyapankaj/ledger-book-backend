<?php

namespace App\Mcp\Reports;

use App\Mcp\FiltersEntries;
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

#[Name('get_summary')]
#[Description('Income, spending, what is left, transfers, and spending per category for a period or between two dates.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class GetSummary extends LedgerTool
{
    use FiltersEntries;

    public function __construct(private readonly TransactionService $transactions) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $filters = $request->validate(array_intersect_key($this->filterRules(), array_flip(['period', 'from', 'to'])));
        $range = $this->range($filters, 'month');

        return $this->answer(['from' => $range->from, 'to' => $range->to] + $this->transactions->summary($range));
    }

    public function schema(JsonSchema $schema): array
    {
        return array_intersect_key($this->filterSchema($schema, 'month'), array_flip(['period', 'from', 'to']));
    }
}
