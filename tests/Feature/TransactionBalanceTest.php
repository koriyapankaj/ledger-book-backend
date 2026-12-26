<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\Contact;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user);

    $this->bank = Account::create(['name' => 'Bank', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 1000]);
    $this->cash = Account::create(['name' => 'Cash', 'type' => 'asset', 'subtype' => 'cash', 'balance' => 200]);
    $this->friend = Contact::create(['name' => 'Friend']);
    $this->food = Category::create(['name' => 'Food', 'type' => 'expense']);
});

function transactionPayload(string $type, float $amount = 100): array
{
    return [
        'type' => $type,
        'amount' => $amount,
        'account_id' => test()->bank->id,
        'to_account_id' => $type === 'transfer' ? test()->cash->id : null,
        'category_id' => in_array($type, ['income', 'expense']) ? test()->food->id : null,
        'contact_id' => in_array($type, ['lent', 'borrowed', 'repayment_in', 'repayment_out']) ? test()->friend->id : null,
        'transaction_date' => '2026-12-26',
    ];
}

function expectBalances(float $bank, float $cash, float $friend): void
{
    expect((float) test()->bank->fresh()->balance)->toBe($bank)
        ->and((float) test()->cash->fresh()->balance)->toBe($cash)
        ->and((float) test()->friend->fresh()->balance)->toBe($friend);
}

dataset('transaction effects', [
    // type => [type, bank, cash, friend]
    'income' => ['income', 1100.0, 200.0, 0.0],
    'expense' => ['expense', 900.0, 200.0, 0.0],
    'transfer' => ['transfer', 900.0, 300.0, 0.0],
    'lent' => ['lent', 900.0, 200.0, 100.0],
    'borrowed' => ['borrowed', 1100.0, 200.0, -100.0],
    'repayment_in' => ['repayment_in', 1100.0, 200.0, -100.0],
    'repayment_out' => ['repayment_out', 900.0, 200.0, 100.0],
]);

test('creating a transaction updates balances', function (string $type, float $bank, float $cash, float $friend) {
    $this->postJson('/api/transactions', transactionPayload($type))->assertCreated();

    expectBalances($bank, $cash, $friend);
})->with('transaction effects');

test('deleting a transaction restores balances', function (string $type) {
    $id = $this->postJson('/api/transactions', transactionPayload($type))->json('transaction.id');

    $this->deleteJson("/api/transactions/{$id}")->assertOk();

    expectBalances(1000.0, 200.0, 0.0);
    expect(Transaction::find($id))->toBeNull()
        ->and(Transaction::withTrashed()->find($id))->not->toBeNull();
})->with('transaction effects');

test('changing the amount applies only the new amount', function () {
    $id = $this->postJson('/api/transactions', transactionPayload('expense'))->json('transaction.id');

    $this->putJson("/api/transactions/{$id}", ['amount' => 250.50])->assertOk();

    expectBalances(749.5, 200.0, 0.0);
});

test('changing an expense to a transfer moves the money instead', function () {
    $id = $this->postJson('/api/transactions', transactionPayload('expense'))->json('transaction.id');

    $this->putJson("/api/transactions/{$id}", transactionPayload('transfer'))->assertOk();

    expectBalances(900.0, 300.0, 0.0);
});
