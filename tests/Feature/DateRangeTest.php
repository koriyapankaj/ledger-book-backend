<?php

use App\Models\Category;
use App\Models\Contact;
use App\Models\User;
use App\Services\AccountService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-26 12:00:00'); // A Saturday
    Sanctum::actingAs(User::factory()->create(['timezone' => 'Asia/Kolkata']));
    $bank = app(AccountService::class)->create(['name' => 'Bank', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 100000]);
    $food = Category::create(['name' => 'Food', 'type' => 'expense']);

    foreach (['2024-12-31' => 1, '2025-01-01' => 2, '2025-12-31' => 4, '2026-01-01' => 8, '2026-12-01' => 16, '2026-12-21' => 32, '2026-12-26' => 64, '2026-12-31' => 128] as $date => $amount) {
        app(TransactionService::class)->createTransaction(['type' => 'expense', 'amount' => $amount, 'account_id' => $bank->id, 'category_id' => $food->id, 'transaction_date' => $date]);
    }
});

test('the list, the totals and the categories all follow the same dates', function (string $query, int $expected) {
    $list = $this->getJson("/api/transactions?per_page=50&{$query}")->assertOk()->json('transactions');
    expect(array_sum(array_column($list, 'amount')))->toEqual($expected);

    $this->getJson("/api/transactions-statistics?{$query}")->assertOk()->assertJsonPath('statistics.total_expense', $expected);
    $this->getJson("/api/transactions-spending-by-category?{$query}")->assertOk()->assertJsonPath('spending_by_category.0.total', $expected);
})->with([
    'today' => ['period=today', 64],
    'this week' => ['period=week', 96],
    'this month' => ['period=month', 240],
    'this year' => ['period=year', 248],
    'last year' => ['period=last_year', 6],
    'last year as the older app asks for it' => ['period=year&start_date=2025-01-01&end_date=2025-12-31', 6],
    'custom dates, both days included' => ['start_date=2025-12-31&end_date=2026-12-01', 28],
    'from a date' => ['start_date=2026-12-26', 192],
]);

test('today follows the clock in India', function () {
    $this->travelTo('2026-12-25 19:00:00'); // 00:30 on the 26th in India

    $this->getJson('/api/transactions-statistics?period=today')->assertJsonPath('statistics.total_expense', 64);
});

test('unreadable dates are refused', function () {
    $this->getJson('/api/transactions?start_date=soon&end_date=later')->assertUnprocessable();
});

test('contacts can be filtered by who owes whom', function () {
    Contact::create(['name' => 'Owes me', 'balance' => 10]);
    Contact::create(['name' => 'I owe', 'balance' => -10]);

    $this->getJson('/api/contacts?status=owes_you')->assertOk()->assertJsonCount(1, 'contacts')->assertJsonPath('contacts.0.name', 'Owes me');
    $this->getJson('/api/contacts?status=you_owe')->assertOk()->assertJsonCount(1, 'contacts')->assertJsonPath('contacts.0.name', 'I owe');
});
