<?php

use App\Exceptions\LedgerException;
use App\Models\Category;
use App\Models\Contact;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\CategoryService;
use App\Services\TransactionService;
use App\Support\DateRange;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user);

    $this->ledger = app(TransactionService::class);
    $this->accounts = app(AccountService::class);
    $this->bank = $this->accounts->create(['name' => 'Bank', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 1000]);
    $this->cash = $this->accounts->create(['name' => 'Cash', 'type' => 'asset', 'subtype' => 'cash', 'balance' => 200]);
    $this->friend = Contact::create(['name' => 'Friend']);
    $this->food = Category::create(['name' => 'Food', 'type' => 'expense']);
});

function entry(string $type, array $overrides = []): array
{
    return $overrides + [
        'type' => $type,
        'amount' => 100,
        'account_id' => test()->bank->id,
        'to_account_id' => $type === 'transfer' ? test()->cash->id : null,
        'category_id' => in_array($type, ['income', 'expense']) ? test()->food->id : null,
        'contact_id' => in_array($type, ['lent', 'borrowed', 'repayment_in', 'repayment_out']) ? test()->friend->id : null,
        'transaction_date' => '2026-12-26',
    ];
}

function balances(): array
{
    return [(float) test()->bank->fresh()->balance, (float) test()->cash->fresh()->balance, (float) test()->friend->fresh()->balance];
}

// --- Transactions

test('restoring a deleted transaction applies its balances again', function (string $type) {
    $transaction = $this->ledger->createTransaction(entry($type));
    $after = balances();
    $this->ledger->deleteTransaction($transaction);
    expect(balances())->toBe([1000.0, 200.0, 0.0]);

    $restored = $this->ledger->restoreTransaction($transaction->fresh());

    expect(balances())->toBe($after)->and($restored->trashed())->toBeFalse();
})->with(['income', 'expense', 'transfer', 'lent', 'borrowed', 'repayment_in', 'repayment_out']);

test('deleting or restoring twice does not count twice', function () {
    $transaction = $this->ledger->createTransaction(entry('expense'));
    $stale = Transaction::find($transaction->id);
    $this->ledger->deleteTransaction($transaction);
    expect(fn () => $this->ledger->deleteTransaction($stale))->toThrow(ModelNotFoundException::class);
    expect(balances()[0])->toBe(1000.0);

    $this->ledger->restoreTransaction($transaction);
    expect(fn () => $this->ledger->restoreTransaction($stale))->toThrow(ModelNotFoundException::class);
    expect(balances()[0])->toBe(900.0);
});

test('a transaction whose account was deleted cannot be restored', function () {
    $transaction = $this->ledger->createTransaction(entry('expense'));
    $this->ledger->deleteTransaction($transaction);
    $this->bank->delete();

    expect(fn () => $this->ledger->restoreTransaction($transaction))->toThrow(LedgerException::class);
    expect(Transaction::onlyTrashed()->count())->toBe(1);
});

test('an update that leaves the entry incomplete is refused and changes nothing', function (string $type, string $field) {
    $id = $this->ledger->createTransaction(entry('income'))->id;

    $this->putJson("/api/transactions/{$id}", ['type' => $type, 'category_id' => null])
        ->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(balances())->toBe([1100.0, 200.0, 0.0])->and(Transaction::find($id)->type)->toBe('income');
})->with([['transfer', 'to_account_id'], ['lent', 'contact_id'], ['expense', 'category_id']]);

test('fields that no longer apply are cleared when the type changes', function () {
    $transaction = $this->ledger->createTransaction(entry('transfer'));

    $this->ledger->updateTransaction($transaction, ['type' => 'expense', 'category_id' => $this->food->id]);

    expect($transaction->fresh()->to_account_id)->toBeNull()->and(balances())->toBe([900.0, 200.0, 0.0]);
});

test('paise add up exactly', function () {
    foreach (range(1, 10) as $ignored) {
        $this->ledger->createTransaction(entry('expense', ['amount' => 0.10]));
    }

    expect($this->bank->fresh()->balance)->toBe('999.00');
});

test('the same request id saves only one entry', function () {
    $data = entry('expense', ['request_id' => (string) Str::uuid()]);

    $first = $this->ledger->createTransaction($data);
    $second = $this->ledger->createTransaction($data);

    expect($second->id)->toBe($first->id)
        ->and($second->wasRecentlyCreated)->toBeFalse()
        ->and(balances()[0])->toBe(900.0);
    expect(fn () => $this->ledger->createTransaction(['amount' => 5] + $data))->toThrow(LedgerException::class);
});

test('a change locks the ledger of the user before reading anything', function () {
    // Two calls at once would otherwise deadlock or be rejected by MariaDB.
    DB::enableQueryLog();
    $this->ledger->createTransaction(entry('expense', ['request_id' => (string) Str::uuid()]));

    expect(DB::getQueryLog()[0]['query'])->toContain('users');
});

test('spending more than the account holds can be refused', function () {
    expect(fn () => $this->ledger->createTransaction(entry('expense', ['amount' => 1000.01]), allowNegative: false))
        ->toThrow(LedgerException::class, 'Bank has only ₹1,000.00');
    expect(Transaction::count())->toBe(0)->and(balances()[0])->toBe(1000.0);
});

test('the summary splits income, spending and transfers', function () {
    $snacks = Category::create(['name' => 'Snacks', 'type' => 'expense', 'parent_id' => $this->food->id]);
    $this->ledger->createTransaction(entry('income', ['amount' => 500]));
    $this->ledger->createTransaction(entry('expense', ['amount' => 120.50]));
    $this->ledger->createTransaction(entry('expense', ['amount' => 30, 'category_id' => $snacks->id]));
    $this->ledger->createTransaction(entry('transfer', ['amount' => 50]));
    $this->ledger->createTransaction(entry('expense', ['transaction_date' => '2026-11-30']));
    $this->ledger->deleteTransaction($this->ledger->createTransaction(entry('expense', ['amount' => 999])));

    expect($this->ledger->summary(new DateRange('2026-12-01', '2026-12-31')))->toBe([
        'income' => 500.0,
        'expense' => 150.5,
        'net' => 349.5,
        'transfers' => 50.0,
        'spending_by_category' => [
            ['category' => 'Food', 'total' => 120.5, 'entries' => 1],
            ['category' => 'Food > Snacks', 'total' => 30.0, 'entries' => 1],
        ],
    ]);
});

// --- Accounts

test('the opening balance is kept and the balance follows it', function () {
    $this->ledger->createTransaction(entry('expense'));
    expect($this->bank->fresh())->opening_balance->toBe('1000.00')->balance->toBe('900.00');

    $this->accounts->update($this->bank, ['opening_balance' => 1500, 'opening_date' => '2026-12-01']);

    expect($this->bank->fresh())->opening_balance->toBe('1500.00')->balance->toBe('1400.00')
        ->and($this->bank->fresh()->opening_date->toDateString())->toBe('2026-12-01');
});

test('correcting the balance in the app moves the opening balance with it', function () {
    $this->ledger->createTransaction(entry('expense'));

    $this->putJson("/api/accounts/{$this->bank->id}", ['name' => 'Bank', 'balance' => 950])
        ->assertOk()->assertJsonPath('account.balance', 950)->assertJsonPath('account.opening_balance', 1050);
});

test('existing accounts get their opening balance worked out from their history', function () {
    $this->ledger->createTransaction(entry('expense'));
    $this->ledger->createTransaction(entry('transfer', ['amount' => 25]));
    $this->ledger->deleteTransaction($this->ledger->createTransaction(entry('income')));
    DB::table('accounts')->update(['opening_balance' => 0]);

    (require database_path('migrations/2026_12_26_100000_add_opening_balance_and_request_id.php'))->backfillOpeningBalances();

    expect($this->bank->fresh()->opening_balance)->toBe('1000.00')
        ->and($this->cash->fresh()->opening_balance)->toBe('200.00');
});

test('an account that holds money cannot be archived', function () {
    expect(fn () => $this->accounts->archive($this->bank))->toThrow(LedgerException::class, '₹1,000.00');
    expect($this->bank->fresh()->is_active)->toBeTrue();

    $this->ledger->createTransaction(entry('transfer', ['amount' => 1000]));
    $this->accounts->archive($this->bank);
    expect($this->bank->fresh()->is_active)->toBeFalse();

    $this->accounts->restore($this->bank);
    expect($this->bank->fresh()->is_active)->toBeTrue();
});

test('an account that only received transfers cannot be deleted', function () {
    $this->ledger->createTransaction(entry('transfer'));

    $this->deleteJson("/api/accounts/{$this->cash->id}")->assertUnprocessable();

    expect($this->cash->fresh()->trashed())->toBeFalse();
});

// --- Categories

test('a category with active subcategories cannot be archived', function () {
    $categories = app(CategoryService::class);
    $snacks = Category::create(['name' => 'Snacks', 'type' => 'expense', 'parent_id' => $this->food->id]);

    expect(fn () => $categories->archive($this->food))->toThrow(LedgerException::class, 'Snacks');
    $categories->archive($snacks);
    $categories->archive($this->food);
    expect(fn () => $categories->restore($snacks))->toThrow(LedgerException::class, 'Food');
    $categories->restore($this->food);
    $categories->restore($snacks);

    expect($snacks->fresh()->is_active)->toBeTrue();
});

test('archived subcategories are left out when the app asks for active ones', function () {
    Category::create(['name' => 'Snacks', 'type' => 'expense', 'parent_id' => $this->food->id, 'is_active' => false]);

    $this->getJson('/api/categories?active_only=1&parent_only=1')->assertJsonCount(0, 'categories.0.children');
    $this->getJson('/api/categories?parent_only=1')->assertJsonCount(1, 'categories.0.children');
});
