<?php

namespace App\Mcp\Tools;

use App\Exceptions\LedgerException;
use App\Mcp\LedgerTool;
use App\Mcp\Present;
use App\Models\User;
use App\Services\BudgetService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('update_budget')]
#[Description('Change one budget, pause it or start it again. Without confirm it changes nothing and reads back the budget as it is and as it would become.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class UpdateBudget extends LedgerTool
{
    public function __construct(private readonly BudgetService $budgets) {}

    protected function run(Request $request, User $user): ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'category' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999'],
            'period' => ['nullable', Rule::in(['daily', 'weekly', 'monthly', 'yearly'])],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'include_subcategories' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
        ]);
        $budget = $this->budgetById($user, $data['id']);
        $current = Present::budget($budget);

        $budget->fill(array_filter([
            'category_id' => isset($data['category']) ? $this->categoryByName($user, $data['category'], 'expense')->id : null,
            'amount' => $data['amount'] ?? null,
            'period' => $data['period'] ?? null,
            'start_date' => $data['start_date'] ?? null,
            'include_subcategories' => $data['include_subcategories'] ?? null,
            'is_active' => $data['active'] ?? null,
        ], fn (mixed $value): bool => $value !== null) + $this->texts($data, ['end_date' => 'end_date']));

        // Another rhythm starts with the current week, month or year.
        if ($budget->isDirty('period') && ! isset($data['start_date'])) {
            $budget->start_date = $this->budgets->firstDayOf($budget->period)->toDateString();
        }

        if (! $budget->isDirty()) {
            throw new LedgerException('Nothing to change: pass at least one field with a new value.');
        }

        if ($budget->end_date && $budget->end_date->lte($budget->start_date)) {
            throw new LedgerException('The end date must be after the start date.');
        }

        $after = Present::budget($budget);

        if (! $this->confirmed($request)) {
            return $this->askFirst('This is the budget now and after the change.', ['current' => $current, 'after' => $after]);
        }

        $budget->save();

        return $this->done("The budget for {$after['category']} was changed.", ['budget' => $after], $current, $after);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Budget id from list_budgets')->required(),
            'category' => $schema->string()->description('Another expense category'),
            'amount' => $schema->number()->min(0.01)->description('New amount in rupees'),
            'period' => $schema->string()->enum(['daily', 'weekly', 'monthly', 'yearly'])->description('How often it starts again'),
            'start_date' => $schema->string()->description('YYYY-MM-DD; resets count from this day'),
            'end_date' => $schema->string()->description('YYYY-MM-DD makes it run once; an empty text makes it recurring'),
            'include_subcategories' => $schema->boolean(),
            'active' => $schema->boolean()->description('false pauses the budget, true starts it again'),
            'confirm' => $schema->boolean()->description('true only after the user said yes to exactly this'),
        ];
    }
}
