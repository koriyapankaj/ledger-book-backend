<?php

use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-26 12:00:00');
    Sanctum::actingAs(User::factory()->create(['timezone' => 'Asia/Kolkata']));
    $this->bank = app(AccountService::class)->create(['name' => 'Bank', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 100000]);
    $this->food = Category::create(['name' => 'Food', 'type' => 'expense']);
    $this->snacks = Category::create(['name' => 'Snacks', 'type' => 'expense', 'parent_id' => $this->food->id]);
});

function spendOn(string $date, float $amount, ?Category $category = null): Transaction
{
    return app(TransactionService::class)->createTransaction([
        'type' => 'expense', 'amount' => $amount, 'account_id' => test()->bank->id,
        'category_id' => ($category ?? test()->food)->id, 'transaction_date' => $date,
    ]);
}

function budget(array $overrides = []): Budget
{
    return Budget::create($overrides + [
        'category_id' => test()->food->id, 'amount' => 1000, 'period' => 'monthly', 'start_date' => '2026-01-01',
    ])->refresh();
}

function showBudget(Budget $budget): array
{
    return test()->getJson("/api/budgets/{$budget->id}")->assertOk()->json('budget');
}

test('a recurring budget starts again every period', function (string $period, string $start, string $from, string $to, string $resets) {
    $budget = budget(['period' => $period, 'start_date' => $start]);
    $dayBefore = fn (string $date) => date('Y-m-d', strtotime("$date -1 day"));
    spendOn($dayBefore($from), 500);
    spendOn($from, 100);
    spendOn($to, 50.25);
    spendOn($resets, 900);

    expect(showBudget($budget))->toMatchArray([
        'is_recurring' => true, 'status' => 'current',
        'current_period_start' => $from, 'current_period_end' => $to, 'resets_on' => $resets,
        'spent_amount' => 150.25, 'remaining_amount' => 849.75, 'percentage_used' => 15.0, 'is_over_budget' => false,
    ]);
})->with([
    'monthly from the 1st' => ['monthly', '2026-01-01', '2026-12-01', '2026-12-31', '2027-01-01'],
    'monthly from payday' => ['monthly', '2026-03-25', '2026-12-25', '2027-01-24', '2027-01-25'],
    'weekly from a Monday' => ['weekly', '2026-12-07', '2026-12-21', '2026-12-27', '2026-12-28'],
    'yearly' => ['yearly', '2025-04-01', '2026-04-01', '2027-03-31', '2027-04-01'],
]);

test('a daily budget starts again every day', function () {
    $budget = budget(['period' => 'daily', 'start_date' => '2026-12-01']);
    spendOn('2026-12-25', 500);
    spendOn('2026-12-26', 40);

    expect(showBudget($budget))->toMatchArray(['spent_amount' => 40, 'current_period_start' => '2026-12-26', 'current_period_end' => '2026-12-26', 'resets_on' => '2026-12-27']);
});

test('the new month begins at midnight in India', function () {
    $budget = budget();
    spendOn('2026-12-20', 300);

    $this->travelTo('2026-12-31 18:00:00'); // 23:30 in India
    expect(showBudget($budget)['spent_amount'])->toEqual(300);
    $this->travelTo('2026-12-31 19:00:00'); // 00:30 on 1 January
    expect(showBudget($budget))->toMatchArray(['spent_amount' => 0, 'current_period_start' => '2027-01-01']);
});

test('a budget that starts on the 31st copes with short months', function (string $today, string $from, string $to) {
    $budget = budget(['start_date' => '2026-01-31']);
    $this->travelTo("$today 12:00:00");

    expect(showBudget($budget))->toMatchArray(['current_period_start' => $from, 'current_period_end' => $to]);
})->with([
    ['2026-02-27', '2026-01-31', '2026-02-27'],
    ['2026-02-28', '2026-02-28', '2026-03-30'],
    ['2026-03-31', '2026-03-31', '2026-04-29'],
]);

test('a budget with an end date runs once over all its days', function () {
    $trip = budget(['start_date' => '2026-11-15', 'end_date' => '2027-01-10', 'amount' => 500]);
    spendOn('2026-11-14', 9);
    spendOn('2026-11-15', 200);
    spendOn('2026-12-20', 350);

    expect(showBudget($trip))->toMatchArray([
        'is_recurring' => false, 'status' => 'current', 'resets_on' => null,
        'current_period_start' => '2026-11-15', 'current_period_end' => '2027-01-10',
        'spent_amount' => 550, 'remaining_amount' => -50, 'percentage_used' => 110, 'is_over_budget' => true,
    ]);
});

test('budgets say whether they are upcoming, current or ended', function () {
    expect(showBudget(budget(['start_date' => '2027-01-01'])))->toMatchArray(['status' => 'upcoming', 'spent_amount' => 0, 'current_period_start' => '2027-01-01']);
    expect(showBudget(budget(['start_date' => '2026-10-01', 'end_date' => '2026-10-31']))['status'])->toBe('ended');
    expect(showBudget(budget(['start_date' => '2026-12-01', 'end_date' => '2026-12-26']))['status'])->toBe('current');

    $this->getJson('/api/budgets?current_only=1')->assertJsonCount(1, 'budgets');
});

test('subcategories count only when asked for', function () {
    spendOn('2026-12-05', 100);
    spendOn('2026-12-06', 30, $this->snacks);

    expect(showBudget(budget())['spent_amount'])->toEqual(100);
    expect(showBudget(budget(['include_subcategories' => true])))->toMatchArray([
        'spent_amount' => 130, 'counted_category_ids' => [$this->food->id, $this->snacks->id],
    ]);
});

test('deleted expenses and other kinds of entries do not count', function () {
    app(TransactionService::class)->deleteTransaction(spendOn('2026-12-05', 100));
    app(TransactionService::class)->createTransaction([
        'type' => 'income', 'amount' => 70, 'account_id' => $this->bank->id, 'category_id' => $this->food->id, 'transaction_date' => '2026-12-05',
    ]);

    expect(showBudget(budget())['spent_amount'])->toEqual(0);
});

test('budgets are sent in the form the app can show and edit', function () {
    $sent = $this->postJson('/api/budgets', [
        'category_id' => $this->food->id, 'amount' => 1500.5, 'period' => 'monthly', 'start_date' => '2026-12-01', 'end_date' => null, 'include_subcategories' => true,
    ])->assertCreated()->json('budget');

    expect($sent)->toMatchArray(['amount' => 1500.5, 'start_date' => '2026-12-01', 'end_date' => null, 'is_active' => true, 'include_subcategories' => true])
        ->and($sent['category'])->toMatchArray(['name' => 'Food', 'has_children' => true]);
    $this->getJson('/api/budgets')->assertOk()->assertJsonPath('budgets.0.start_date', '2026-12-01')->assertJsonPath('budgets.0.amount', 1500.5);
});

test('a budget needs an expense category', function () {
    $salary = Category::create(['name' => 'Salary', 'type' => 'income']);

    $this->postJson('/api/budgets', ['category_id' => $salary->id, 'amount' => 1, 'period' => 'monthly', 'start_date' => '2026-12-01'])
        ->assertUnprocessable()->assertJsonValidationErrors('category_id');
    $this->putJson('/api/budgets/'.budget()->id, ['category_id' => $salary->id])
        ->assertUnprocessable()->assertJsonValidationErrors('category_id');
});

test('the end date is checked even when only one of the dates changes', function () {
    $budget = budget(['start_date' => '2026-12-01', 'end_date' => '2026-12-31']);
    $url = "/api/budgets/{$budget->id}";

    $this->putJson($url, ['end_date' => '2026-11-30'])->assertUnprocessable()->assertJsonValidationErrors('end_date');
    $this->putJson($url, ['start_date' => '2027-01-15'])->assertUnprocessable()->assertJsonValidationErrors('end_date');
    $this->putJson($url, ['end_date' => '2027-01-15'])->assertOk()->assertJsonPath('budget.end_date', '2027-01-15');
    $this->putJson($url, ['end_date' => null])->assertOk()->assertJsonPath('budget.is_recurring', true);
    $this->putJson($url, ['amount' => 5])->assertOk()->assertJsonPath('budget.amount', 5);
});

test('a budget is still shown after its category was deleted', function () {
    $budget = budget(['category_id' => $this->snacks->id]);
    $this->snacks->delete();

    expect(showBudget($budget)['category']['name'])->toBe('Snacks');
});
