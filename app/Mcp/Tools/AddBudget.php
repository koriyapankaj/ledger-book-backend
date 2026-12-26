<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\Budget;
use App\Models\User;
use App\Services\BudgetService;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('add_budget')]
#[Description('Create a spending budget for an expense category. Without an end date it is recurring: it starts again every day, week, month or year.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class AddBudget extends LedgerTool
{
    public function __construct(private readonly BudgetService $budgets) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'category' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999'],
            'period' => ['nullable', Rule::in(['daily', 'weekly', 'monthly', 'yearly'])],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'include_subcategories' => ['nullable', 'boolean'],
        ]);
        $category = $this->categoryByName($user, $data['category'], 'expense');
        $period = $data['period'] ?? 'monthly';
        $start = $data['start_date'] ?? $this->budgets->firstDayOf($period)->toDateString();
        $end = ($data['end_date'] ?? '') ?: null;

        if ($end !== null && $end <= $start) {
            throw new LedgerException('The end date must be after the start date.');
        }

        $same = $end === null ? $user->budgets()->active()->whereNull('end_date')->where(['category_id' => $category->id, 'period' => $period])->first() : null;

        if ($same) {
            throw new LedgerException("There is already a {$period} budget of ".Money::format($same->amount)." for {$category->path()}. Use update_budget with id {$same->id} to change it.");
        }

        $budget = Budget::create([
            'category_id' => $category->id,
            'amount' => $data['amount'],
            'period' => $period,
            'start_date' => $start,
            'end_date' => $end,
            'include_subcategories' => $data['include_subcategories'] ?? $category->hasChildren(),
        ])->refresh();
        $saved = Present::budget($budget);

        return $this->done(
            "Added a budget of {$this->describe($saved)}. ".Money::format($saved['spent']).' is spent already, '.Money::format($saved['left']).' is left.',
            ['budget' => $saved],
            after: $saved,
        );
    }

    private function describe(array $budget): string
    {
        $when = isset($budget['resets_on']) ? "repeating {$budget['repeats']} from {$budget['from']}" : "from {$budget['from']} to {$budget['to']}";

        return Money::format($budget['amount'])." for {$budget['category']}".($budget['includes_subcategories'] ? ' with its subcategories' : '').", {$when}";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->description('Exact expense category from list_categories')->required(),
            'amount' => $schema->number()->min(0.01)->description('Rupees for each period')->required(),
            'period' => $schema->string()->enum(['daily', 'weekly', 'monthly', 'yearly'])->description('How often it starts again, monthly if left out'),
            'start_date' => $schema->string()->description('YYYY-MM-DD; the current week, month or year if left out. Resets count from this day, e.g. the 25th for payday'),
            'end_date' => $schema->string()->description('YYYY-MM-DD, only for a budget that runs once, e.g. a trip'),
            'include_subcategories' => $schema->boolean()->description('Count subcategories too; yes if left out and there are any'),
        ];
    }
}
