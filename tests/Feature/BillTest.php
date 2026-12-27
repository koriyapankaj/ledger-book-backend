<?php

use App\Models\BillAccount;
use App\Models\BillEntry;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\CategoryService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2027-01-03 12:00:00');
    $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
    Sanctum::actingAs($this->user);

    $this->bank = app(AccountService::class)->create(['name' => 'Bank', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 5000]);
    $this->cash = app(AccountService::class)->create(['name' => 'Cash', 'type' => 'asset', 'subtype' => 'cash', 'balance' => 100]);
    $this->milk = Category::create(['name' => 'Milk', 'type' => 'expense']);
    $this->salary = Category::create(['name' => 'Salary', 'type' => 'income']);
    $this->bill = addBill();
});

function addBill(array $overrides = []): BillAccount
{
    $id = test()->postJson('/api/bill-accounts', $overrides + [
        'name' => 'Ramesh Milk', 'category_id' => test()->milk->id, 'unit' => 'litre', 'rate' => 70,
    ])->assertCreated()->json('bill_account.id');

    return BillAccount::find($id);
}

/** Record one day through the API, as the app does. */
function took(string $date, float $quantity, ?BillAccount $bill = null): BillEntry
{
    $bill ??= test()->bill;
    $id = test()->postJson("/api/bill-accounts/{$bill->id}/entries", ['entry_date' => $date, 'quantity' => $quantity])
        ->assertCreated()->json('entry.id');

    return BillEntry::find($id);
}

function due(?BillAccount $bill = null): float
{
    return (float) test()->getJson('/api/bill-accounts/'.($bill ?? test()->bill)->id)->json('bill_account.due');
}

function settle(array $overrides = [])
{
    return test()->postJson('/api/bill-accounts/'.test()->bill->id.'/settle', $overrides + [
        'account_id' => test()->bank->id, 'up_to' => '2026-12-31', 'payment_date' => '2027-01-03',
        'expected_amount' => test()->getJson('/api/bill-accounts/'.test()->bill->id.'/settlement?up_to='.($overrides['up_to'] ?? '2026-12-31'))->json('settlement.amount'),
    ]);
}

function changeRate(float $rate, ?string $from)
{
    return test()->postJson('/api/bill-accounts/'.test()->bill->id.'/rates', ['rate' => $rate, 'effective_from' => $from]);
}

// --- Bill accounts

test('a bill account keeps its unit, category and rate', function () {
    $this->getJson('/api/bill-accounts')->assertOk()
        ->assertJsonPath('total_due', 0)
        ->assertJsonPath('bill_accounts.0.name', 'Ramesh Milk')
        ->assertJsonPath('bill_accounts.0.unit', 'litre')
        ->assertJsonPath('bill_accounts.0.rate', 70)
        ->assertJsonPath('bill_accounts.0.category.name', 'Milk')
        ->assertJsonPath('bill_accounts.0.is_active', true);
});

test('a bill account needs a name, a unit, a rate and an expense category', function (array $change, string $field) {
    $this->postJson('/api/bill-accounts', $change + ['name' => 'Papers', 'category_id' => $this->milk->id, 'unit' => 'copy', 'rate' => 6])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['name' => ''], 'name'],
    [['unit' => ''], 'unit'],
    [['rate' => 0], 'rate'],
    [['rate' => 1.234], 'rate'],
    [['category_id' => null], 'category_id'],
]);

test('an income category cannot be used', function () {
    $this->postJson('/api/bill-accounts', ['name' => 'Papers', 'category_id' => $this->salary->id, 'unit' => 'copy', 'rate' => 6])
        ->assertUnprocessable()->assertJsonValidationErrors('category_id');
});

test('two bill accounts cannot have the same name', function () {
    $papers = addBill(['name' => 'Papers']);

    $this->postJson('/api/bill-accounts', ['name' => ' ramesh  MILK', 'category_id' => $this->milk->id, 'unit' => 'litre', 'rate' => 70])
        ->assertUnprocessable()->assertJsonPath('message', 'There is already a bill account named Ramesh Milk.');
    $this->putJson("/api/bill-accounts/{$papers->id}", ['name' => 'Ramesh Milk'])->assertUnprocessable();
    $this->putJson("/api/bill-accounts/{$papers->id}", ['name' => 'papers'])->assertOk();
});

test('a bill account can be changed without touching its days', function () {
    took('2027-01-02', 0.5);

    $this->putJson("/api/bill-accounts/{$this->bill->id}", ['name' => 'Suresh Milk', 'unit' => 'packet', 'notes' => 'Comes at 7'])
        ->assertOk()->assertJsonPath('bill_account.name', 'Suresh Milk')->assertJsonPath('bill_account.unit', 'packet');

    expect(due())->toBe(35.0);
});

test('a bill account with money due cannot be archived or deleted', function () {
    $day = took('2027-01-02', 1);
    $url = "/api/bill-accounts/{$this->bill->id}";

    $this->putJson($url, ['is_active' => false])->assertUnprocessable()
        ->assertJsonPath('message', 'Ramesh Milk still has ₹70.00 due. Settle it first, then archive it.');
    $this->deleteJson($url)->assertUnprocessable();

    $this->deleteJson("/api/bill-entries/{$day->id}")->assertOk();
    $this->putJson($url, ['is_active' => false])->assertOk();
    $this->getJson('/api/bill-accounts?active_only=1')->assertJsonCount(0, 'bill_accounts');
    $this->getJson('/api/bill-accounts')->assertJsonCount(1, 'bill_accounts');
    $this->postJson("{$url}/entries", ['entry_date' => '2027-01-03', 'quantity' => 1])->assertUnprocessable();

    $this->putJson($url, ['is_active' => true])->assertOk();
    $this->deleteJson($url)->assertOk();
    $this->getJson($url)->assertNotFound();
});

// --- Daily entries

test('due is the sum of the days, split by month', function () {
    took('2026-12-30', 0.5);
    took('2026-12-31', 1);
    took('2027-01-01', 1.25);

    $this->getJson("/api/bill-accounts/{$this->bill->id}")->assertOk()
        ->assertJsonPath('bill_account.due', 192.5)
        ->assertJsonPath('bill_account.due_months', [
            ['month' => '2026-12', 'days' => 2, 'quantity' => 1.5, 'amount' => 105],
            ['month' => '2027-01', 'days' => 1, 'quantity' => 1.25, 'amount' => 87.5],
        ]);
    $this->getJson('/api/bill-accounts')->assertJsonPath('total_due', 192.5);
});

test('daily entries touch no balance, total, budget or transaction', function () {
    $this->travelTo('2026-12-28 12:00:00');
    Budget::create(['category_id' => $this->milk->id, 'amount' => 500, 'period' => 'monthly', 'start_date' => '2026-12-01']);
    $see = fn () => collect(['/api/me', '/api/accounts', '/api/accounts-summary', '/api/transactions', '/api/transactions-statistics', '/api/transactions-spending-by-category', '/api/budgets', '/api/contacts-summary'])
        ->map(fn (string $url) => $this->getJson($url)->assertOk()->json())->all();
    $before = $see();

    took('2026-12-27', 2);
    took('2026-12-28', 1.5);

    expect($see())->toBe($before)->and(Transaction::count())->toBe(0);
});

test('a forgotten day can be added later, but not a future one', function () {
    took('2027-01-01', 0.5);
    took('2026-11-15', 1);

    $this->postJson("/api/bill-accounts/{$this->bill->id}/entries", ['entry_date' => '2027-01-04', 'quantity' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('entry_date');
    expect(due())->toBe(105.0);
});

test('today is the day in India, not on the server', function () {
    $this->travelTo('2027-01-03 20:00:00'); // 01:30 on the 4th in India

    took('2027-01-04', 1);

    expect(due())->toBe(70.0);
});

test('a quantity must be more than nothing', function (mixed $quantity) {
    $this->postJson("/api/bill-accounts/{$this->bill->id}/entries", ['entry_date' => '2027-01-02', 'quantity' => $quantity])
        ->assertUnprocessable()->assertJsonValidationErrors('quantity');
})->with([0, -1, 0.0005, '', 'one', 100000]);

test('each day has one entry with its total', function () {
    took('2027-01-02', 0.5);

    $this->postJson("/api/bill-accounts/{$this->bill->id}/entries", ['entry_date' => '2027-01-02', 'quantity' => 1])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Ramesh Milk already has 0.5 litre on 2 Jan 2027. There is one entry for each day, so change that one to the total of the day.');

    // Another vendor on the same day is fine, and so is a day that was deleted before.
    took('2027-01-02', 1, addBill(['name' => 'Papers', 'unit' => 'copy', 'rate' => 6]));
    $this->deleteJson('/api/bill-entries/'.BillEntry::firstWhere('quantity', 0.5)->id)->assertOk();
    took('2027-01-02', 2);
    expect(due())->toBe(140.0);
});

test('an unpaid day of the past can be changed and deleted', function () {
    $day = took('2026-12-20', 0.5);
    took('2026-12-21', 1);

    $this->putJson("/api/bill-entries/{$day->id}", ['quantity' => 1.5, 'note' => 'Guests'])->assertOk()
        ->assertJsonPath('entry.amount', 105)->assertJsonPath('entry.note', 'Guests');
    expect(due())->toBe(175.0);

    $this->putJson("/api/bill-entries/{$day->id}", ['entry_date' => '2026-12-21'])->assertUnprocessable();
    $this->putJson("/api/bill-entries/{$day->id}", ['entry_date' => '2026-12-19'])->assertOk()->assertJsonPath('entry.entry_date', '2026-12-19');
    $this->putJson("/api/bill-entries/{$day->id}", ['entry_date' => '2027-01-04'])->assertUnprocessable();

    $this->deleteJson("/api/bill-entries/{$day->id}")->assertOk();
    expect(due())->toBe(70.0);
});

test('the days of one month are listed with their total', function () {
    took('2026-11-30', 1);
    took('2026-12-01', 0.5);
    took('2026-12-31', 1);

    $this->getJson("/api/bill-accounts/{$this->bill->id}/entries?month=2026-12")->assertOk()
        ->assertJsonPath('month', '2026-12')
        ->assertJsonPath('total', ['days' => 2, 'quantity' => 1.5, 'amount' => 105])
        ->assertJsonPath('entries.0.entry_date', '2026-12-31')
        ->assertJsonPath('entries.1', fn (array $day) => $day['quantity'] === 0.5 && $day['rate'] === 70 && $day['amount'] === 35 && $day['paid_on'] === null);
    $this->getJson("/api/bill-accounts/{$this->bill->id}/entries")->assertJsonPath('month', '2027-01')->assertJsonCount(0, 'entries');
    $this->getJson("/api/bill-accounts/{$this->bill->id}/entries?month=2026-13")->assertUnprocessable();
});

test('paise are rounded for each day', function () {
    changeRate(33.33, null);

    took('2027-01-01', 0.25);  // 8.3325
    took('2027-01-02', 0.333); // 11.09889

    expect(due())->toBe(19.43);
});

// --- Rates

test('a new rate counts from its day, older days keep the old one even if unpaid', function () {
    took('2026-12-15', 1);
    took('2026-12-16', 1);
    took('2026-12-20', 0.5);

    changeRate(75, '2026-12-16')->assertOk()->assertJsonPath('bill_account.rate', 75)->assertJsonPath('changed_days', 2);

    expect(BillEntry::orderBy('entry_date')->pluck('amount')->all())->toBe(['70.00', '75.00', '37.50']);
});

test('a forgotten day gets the rate of that day', function () {
    changeRate(75, '2026-12-16');

    expect(took('2026-12-10', 1)->amount)->toBe('70.00')->and(took('2026-12-16', 1)->amount)->toBe('75.00');
});

test('a day that moves across a rate change gets the other rate', function () {
    changeRate(75, '2026-12-16');
    $day = took('2026-12-20', 1);

    $this->putJson("/api/bill-entries/{$day->id}", ['entry_date' => '2026-12-10'])->assertOk()->assertJsonPath('entry.amount', 70);
});

test('a wrong rate can be corrected', function () {
    took('2026-12-10', 1);
    changeRate(57, '2026-12-05');
    changeRate(75, '2026-12-05')->assertOk();
    expect(due())->toBe(75.0);

    // Without a date it is the rate from the start.
    changeRate(72, null)->assertOk()->assertJsonPath('changed_days', 0);
    expect(due())->toBe(75.0)->and(took('2026-12-01', 1)->amount)->toBe('72.00');

    $this->getJson("/api/bill-accounts/{$this->bill->id}")->assertJsonPath('bill_account.rates', [
        ['rate' => 72, 'effective_from' => null],
        ['rate' => 75, 'effective_from' => '2026-12-05'],
    ]);
});

test('a rate can be set for a day to come', function () {
    changeRate(80, '2027-02-01')->assertOk()->assertJsonPath('bill_account.rate', 70);

    $this->travelTo('2027-02-01 12:00:00');
    $this->getJson('/api/bill-accounts')->assertJsonPath('bill_accounts.0.rate', 80);
});

test('a rate must be more than nothing', function (mixed $rate) {
    $this->postJson("/api/bill-accounts/{$this->bill->id}/rates", ['rate' => $rate, 'effective_from' => '2027-01-01'])
        ->assertUnprocessable()->assertJsonValidationErrors('rate');
})->with([0, -5, '', 7.123]);

// --- Settling

test('settling makes one expense for the total, on the payment day', function () {
    changeRate(75, '2026-12-16');
    took('2026-12-01', 0.5);
    took('2026-12-15', 1);
    took('2026-12-31', 1.5);
    took('2027-01-02', 1);

    $this->getJson("/api/bill-accounts/{$this->bill->id}/settlement?up_to=2026-12-31")->assertOk()
        ->assertJsonPath('settlement', [
            'up_to' => '2026-12-31', 'from' => '2026-12-01', 'to' => '2026-12-31', 'days' => 3, 'quantity' => 3, 'amount' => 217.5,
            'rates' => [['rate' => 70, 'days' => 2, 'quantity' => 1.5, 'amount' => 105], ['rate' => 75, 'days' => 1, 'quantity' => 1.5, 'amount' => 112.5]],
        ]);

    settle()->assertCreated()->assertJsonPath('transaction.amount', 217.5);

    $payment = Transaction::sole();
    expect($payment)->type->toBe('expense')
        ->amount->toBe('217.50')
        ->account_id->toBe($this->bank->id)
        ->category_id->toBe($this->milk->id)
        ->title->toBe('Ramesh Milk: 1 Dec 2026 to 31 Dec 2026')
        ->description->toBe('3 days, 3 litre: 1.5 litre at ₹70.00, 1.5 litre at ₹75.00')
        ->and($payment->transaction_date->toDateString())->toBe('2027-01-03')
        ->and(balanceOf($this->bank))->toBe(4782.5)
        ->and(due())->toBe(75.0);

    // The expense counts in January, not on the days in December.
    $this->getJson('/api/transactions-statistics?period=month')->assertJsonPath('statistics.total_expense', 217.5);
    $this->getJson('/api/transactions-statistics?period=last_year')->assertJsonPath('statistics.total_expense', 0);
});

test('the bill runs until the end of last month unless nothing is open there', function () {
    took('2027-01-02', 1);
    $url = "/api/bill-accounts/{$this->bill->id}/settlement";
    $this->getJson($url)->assertJsonPath('settlement.up_to', '2027-01-03')->assertJsonPath('settlement.amount', 70);

    took('2026-11-30', 1);
    took('2026-12-05', 1);
    $this->getJson($url)->assertJsonPath('settlement.up_to', '2026-12-31')->assertJsonPath('settlement.amount', 140)->assertJsonPath('settlement.from', '2026-11-30');
});

test('a settled bill cannot be paid twice', function () {
    took('2026-12-31', 1);
    settle()->assertCreated();

    settle(['expected_amount' => 70])->assertUnprocessable()->assertJsonPath('message', 'Nothing is due for Ramesh Milk until 31 Dec 2026.');
    expect(Transaction::count())->toBe(1)->and(balanceOf($this->bank))->toBe(4930.0);
});

test('settling is refused if the total is not the one the user saw', function () {
    took('2026-12-30', 1);
    took('2026-12-31', 1);

    settle(['expected_amount' => 70])->assertUnprocessable()
        ->assertJsonPath('message', 'The total is now ₹140.00, not ₹70.00. Check the days and settle again.');
    expect(Transaction::count())->toBe(0)->and(due())->toBe(140.0);
});

test('settling needs enough money in an active account of the user', function () {
    took('2026-12-31', 2);

    settle(['account_id' => $this->cash->id])->assertUnprocessable()->assertJsonPath('message', 'Cash has only ₹100.00, which is not enough for this.');
    expect(due())->toBe(140.0);

    $card = app(AccountService::class)->create(['name' => 'Card', 'type' => 'liability', 'subtype' => 'credit_card', 'balance' => 9000]);
    settle(['account_id' => $card->id])->assertJsonValidationErrors('account_id');
    $this->bank->update(['is_active' => false]);
    settle()->assertJsonValidationErrors('account_id');
    settle(['account_id' => $this->cash->id, 'payment_date' => '2027-01-04'])->assertJsonValidationErrors('payment_date');
    expect(Transaction::count())->toBe(0);
});

test('settled days are locked', function () {
    $day = took('2026-12-31', 1);
    settle()->assertCreated();

    $this->putJson("/api/bill-entries/{$day->id}", ['quantity' => 2])->assertUnprocessable()
        ->assertJsonPath('message', '31 Dec 2026 is already settled, so it cannot change. To correct it, delete the payment in Transactions, correct the day and settle again.');
    $this->deleteJson("/api/bill-entries/{$day->id}")->assertUnprocessable();
    changeRate(90, null)->assertJsonPath('changed_days', 0);

    expect($day->fresh())->quantity->toBe('1.000')->amount->toBe('70.00')->isPaid()->toBeTrue();
    $this->getJson("/api/bill-accounts/{$this->bill->id}/entries?month=2026-12")->assertJsonPath('entries.0.paid_on', '2027-01-03');
});

test('a day forgotten in a settled month can still be added and is due', function () {
    took('2026-12-31', 1);
    settle()->assertCreated();

    took('2026-12-30', 0.5);

    expect(due())->toBe(35.0);
    $this->postJson("/api/bill-accounts/{$this->bill->id}/entries", ['entry_date' => '2026-12-31', 'quantity' => 1])
        ->assertUnprocessable()->assertJsonPath('message', 'Ramesh Milk already has 1 litre on 31 Dec 2026. That day is already settled.');
});

test('the payment shows its days, other transactions look as before', function () {
    took('2026-12-30', 1);
    took('2026-12-31', 0.5);
    settle()->assertCreated();
    $id = Transaction::sole()->id;

    $this->getJson('/api/transactions')->assertJsonPath('transactions.0.bill', ['id' => $this->bill->id, 'name' => 'Ramesh Milk', 'unit' => 'litre']);
    $this->getJson("/api/transactions/{$id}")
        ->assertJsonPath('transaction.bill.entries.0.entry_date', '2026-12-30')
        ->assertJsonPath('transaction.bill.entries.1.amount', 35)
        ->assertJsonCount(2, 'transaction.bill.entries');

    $plain = $this->postJson('/api/transactions', ['type' => 'expense', 'amount' => 5, 'account_id' => $this->bank->id, 'category_id' => $this->milk->id, 'transaction_date' => '2027-01-03'])->json('transaction');
    expect($plain)->not->toHaveKey('bill');
});

test('deleting the payment makes the days due again', function () {
    $day = took('2026-12-31', 1);
    settle()->assertCreated();
    $payment = Transaction::sole();

    $this->deleteJson("/api/transactions/{$payment->id}")->assertOk();
    expect(balanceOf($this->bank))->toBe(5000.0)->and(due())->toBe(70.0);

    // Restoring it as well would count the days twice.
    expect(fn () => app(TransactionService::class)->restoreTransaction($payment->fresh()))->toThrow('Settle the bill again instead');
    expect(balanceOf($this->bank))->toBe(5000.0);

    $this->putJson("/api/bill-entries/{$day->id}", ['quantity' => 2])->assertOk();
    settle()->assertCreated();
    expect(balanceOf($this->bank))->toBe(4860.0)->and(due())->toBe(0.0);
});

test('a payment keeps its amount and type, the rest can change', function () {
    took('2026-12-31', 1);
    settle()->assertCreated();
    $url = '/api/transactions/'.Transaction::sole()->id;
    // The app always sends every field.
    $same = ['type' => 'expense', 'amount' => 70, 'account_id' => $this->bank->id, 'category_id' => $this->milk->id, 'transaction_date' => '2027-01-03'];

    $this->putJson($url, ['amount' => 60] + $same)->assertUnprocessable();
    $this->putJson($url, ['type' => 'income'] + $same)->assertUnprocessable();
    expect(balanceOf($this->bank))->toBe(4930.0);

    $this->putJson($url, ['account_id' => $this->cash->id, 'transaction_date' => '2027-01-02', 'title' => 'Milkman'] + $same)->assertOk()
        ->assertJsonPath('transaction.title', 'Milkman')->assertJsonPath('transaction.bill.name', 'Ramesh Milk');
    expect(balanceOf($this->bank))->toBe(5000.0)->and(balanceOf($this->cash))->toBe(30.0)->and(due())->toBe(0.0);
});

test('nobody can turn a normal transaction into a bill payment', function () {
    $id = $this->postJson('/api/transactions', [
        'type' => 'expense', 'amount' => 5, 'account_id' => $this->bank->id, 'category_id' => $this->milk->id,
        'transaction_date' => '2027-01-03', 'bill_account_id' => $this->bill->id,
    ])->json('transaction.id');
    $this->putJson("/api/transactions/{$id}", ['bill_account_id' => $this->bill->id]);

    expect(Transaction::find($id)->bill_account_id)->toBeNull();
});

test('the payment of an archived bill cannot be deleted', function () {
    took('2026-12-31', 1);
    settle()->assertCreated();
    $this->putJson("/api/bill-accounts/{$this->bill->id}", ['is_active' => false])->assertOk();

    // Its days would be due again on a bill account that is hidden.
    $this->deleteJson('/api/transactions/'.Transaction::sole()->id)->assertUnprocessable()
        ->assertJsonPath('message', 'This paid Ramesh Milk, which is archived. Restore that bill account first.');
    expect(balanceOf($this->bank))->toBe(4930.0);
});

test('a budget on the category counts the payment', function () {
    Budget::create(['category_id' => $this->milk->id, 'amount' => 500, 'period' => 'monthly', 'start_date' => '2026-12-01']);
    took('2026-12-31', 1);
    settle()->assertCreated();

    $this->getJson('/api/budgets')->assertJsonPath('budgets.0.spent_amount', 70);
});

// --- Categories

test('a category that a bill account uses cannot be archived, deleted or become income', function () {
    $url = "/api/categories/{$this->milk->id}";
    $message = 'Milk is used by the bill account Ramesh Milk. Choose another category there first.';

    $this->deleteJson($url)->assertUnprocessable()->assertJsonPath('message', $message);
    $this->putJson($url, ['is_active' => false])->assertUnprocessable()->assertJsonPath('message', $message);
    $this->putJson($url, ['type' => 'income'])->assertUnprocessable()->assertJsonPath('message', $message);
    expect(fn () => app(CategoryService::class)->archive($this->milk))->toThrow($message);
    $this->putJson($url, ['name' => 'Dairy', 'type' => 'expense', 'is_active' => true])->assertOk();

    $other = Category::create(['name' => 'Food', 'type' => 'expense']);
    $this->putJson("/api/bill-accounts/{$this->bill->id}", ['category_id' => $other->id])->assertOk();
    $this->putJson($url, ['is_active' => false])->assertOk();
    $this->deleteJson($url)->assertOk();
});

test('settling needs a category that can still be used', function () {
    took('2026-12-31', 1);
    $this->milk->update(['is_active' => false]); // As if it was archived before this rule

    settle()->assertUnprocessable()->assertJsonPath('message', 'The category of Ramesh Milk is archived. Choose another one for this bill account first.');
    expect(Transaction::count())->toBe(0);
});
