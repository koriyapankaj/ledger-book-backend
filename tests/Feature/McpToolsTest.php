<?php

use App\Mcp\LedgerServer;
use App\Mcp\Reports\GetSummary;
use App\Mcp\Tools\AddAccount;
use App\Mcp\Tools\AddCategory;
use App\Mcp\Tools\AddTransaction;
use App\Mcp\Tools\AddTransfer;
use App\Mcp\Tools\ArchiveAccount;
use App\Mcp\Tools\ArchiveCategory;
use App\Mcp\Tools\DeleteEntry;
use App\Mcp\Tools\FindEntries;
use App\Mcp\Tools\GetEntry;
use App\Mcp\Tools\ListAccounts;
use App\Mcp\Tools\ListCategories;
use App\Mcp\Tools\RestoreAccount;
use App\Mcp\Tools\RestoreCategory;
use App\Mcp\Tools\RestoreEntry;
use App\Mcp\Tools\UpdateAccount;
use App\Mcp\Tools\UpdateCategory;
use App\Mcp\Tools\UpdateEntry;
use App\Models\Account;
use App\Models\Category;
use App\Models\Contact;
use App\Models\McpAuditLog;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    useTestPassportKeys();
    $this->travelTo('2026-12-26 12:00:00');
    $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
    auth()->setUser($this->user);

    $accounts = app(AccountService::class);
    $this->hdfc = $accounts->create(['name' => 'HDFC', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 1000]);
    $this->cash = $accounts->create(['name' => 'Cash', 'type' => 'asset', 'subtype' => 'cash', 'balance' => 200]);
    $this->food = Category::create(['name' => 'Food', 'type' => 'expense']);
    $this->groceries = Category::create(['name' => 'Groceries', 'type' => 'expense', 'parent_id' => $this->food->id]);
    $this->salary = Category::create(['name' => 'Salary', 'type' => 'income']);
});

function spend(array $overrides = []): Transaction
{
    return app(TransactionService::class)->createTransaction($overrides + [
        'type' => 'expense', 'amount' => 100, 'account_id' => test()->hdfc->id, 'category_id' => test()->groceries->id,
        'transaction_date' => '2026-12-20', 'title' => 'Vegetables',
    ]);
}

function newEntry(array $overrides = []): array
{
    return $overrides + ['type' => 'expense', 'amount' => 249.50, 'account' => 'HDFC', 'category' => 'Groceries', 'request_id' => (string) Str::uuid()];
}

// --- The list of tools

test('Claude sees every tool at once, with honest labels', function () {
    $tools = collect();
    LedgerServer::actingAs($this->user, 'api')->tools()->assertRegistered([ListAccounts::class, RestoreAccount::class]);
    $list = (new ReflectionClass(LedgerServer::class))->getDefaultProperties();

    expect($list['tools'])->toHaveCount(43)->and($list['defaultPaginationLength'])->toBeGreaterThanOrEqual(43);

    foreach ($list['tools'] as $class) {
        $definition = app($class)->toArray();
        $tools[$definition['name']] = $definition['annotations'];
        expect($definition['description'])->not->toBeEmpty();
    }

    expect($tools->keys()->all())->toBe([
        'list_accounts', 'list_categories', 'list_contacts', 'list_budgets', 'find_entries', 'get_entry',
        'get_summary', 'report', 'query_ledger',
        'add_transaction', 'add_transfer', 'lend_or_borrow', 'settle_contact', 'update_entry', 'delete_entry', 'restore_entry',
        'set_account_balance', 'add_account', 'update_account', 'archive_account', 'restore_account',
        'add_category', 'update_category', 'archive_category', 'restore_category',
        'add_contact', 'update_contact', 'archive_contact', 'restore_contact',
        'add_budget', 'update_budget', 'delete_budget', 'restore_budget',
        'list_bills', 'get_bill', 'add_bill_entry', 'update_bill_entry', 'delete_bill_entry', 'settle_bill',
        'add_bill_account', 'update_bill_account', 'archive_bill_account', 'restore_bill_account',
    ]);
    foreach ($tools as $name => $labels) {
        expect($labels['readOnlyHint'] ?? false)->toBe(Str::startsWith($name, ['list_', 'find_', 'get_', 'report', 'query_']), $name);
        expect($labels['openWorldHint'])->toBeFalse($name);
        expect($labels['destructiveHint'] ?? false)->toBe(Str::startsWith($name, ['update_', 'delete_', 'archive_', 'set_']), $name);
    }
});

// --- Reading

test('list_accounts shows balances and the total', function () {
    Account::create(['name' => 'Old bank', 'type' => 'asset', 'subtype' => 'bank_account', 'is_active' => false]);

    tool(ListAccounts::class)->assertOk()
        ->assertStructuredContentCount(2, 'accounts')
        ->assertStructuredContentPaths(['accounts.0.name' => 'Cash', 'accounts.0.balance' => 200, 'accounts.1.name' => 'HDFC', 'total' => 1200]);
    tool(ListAccounts::class, ['include_archived' => true])->assertStructuredContentCount(3, 'accounts');
});

test('list_categories gives the full names to use', function () {
    tool(ListCategories::class, ['type' => 'expense'])->assertOk()
        ->assertStructuredContentPaths(['categories.0.name' => 'Food', 'categories.1.name' => 'Food > Groceries'])
        ->assertStructuredContentCount(2, 'categories');
});

test('find_entries filters, limits and looks in the trash', function () {
    $old = spend(['transaction_date' => '2026-11-05', 'title' => 'Rice']);
    $new = spend();
    $moved = app(TransactionService::class)->createTransaction(['type' => 'transfer', 'amount' => 50, 'account_id' => $this->hdfc->id, 'to_account_id' => $this->cash->id, 'transaction_date' => '2026-12-21']);
    $gone = spend(['title' => 'Mistake']);
    app(TransactionService::class)->deleteTransaction($gone);
    $ids = fn (array $filters) => tool(FindEntries::class, $filters)->assertOk();

    $ids([])->assertStructuredContentPaths(['entries.0.id' => $moved->id, 'entries.1.id' => $new->id, 'entries.2.id' => $old->id]);
    $ids(['account' => 'cash'])->assertStructuredContentCount(1, 'entries');
    $ids(['category' => 'Food'])->assertStructuredContentCount(2, 'entries');
    $ids(['from' => '2026-12-01', 'type' => 'expense'])->assertStructuredContentCount(1, 'entries');
    $ids(['text' => 'rice'])->assertStructuredContentPath('entries.0.id', $old->id);
    $ids(['limit' => 1])->assertStructuredContentCount(1, 'entries')->assertStructuredContentPath('more', true);
    $ids(['only_trash' => true])->assertStructuredContentCount(1, 'entries')->assertStructuredContentPath('entries.0.note', 'Mistake');
    tool(FindEntries::class, ['limit' => 51])->assertHasErrors();
});

test('get_entry and get_summary', function () {
    tool(GetEntry::class, ['id' => spend()->id])->assertOk()->assertStructuredContent(fn ($json) => $json
        ->where('entry.amount', 100)->where('entry.date', '2026-12-20')->where('entry.account', 'HDFC')
        ->where('entry.category', 'Food > Groceries')->where('entry.note', 'Vegetables')->where('entry.in_trash', false)->etc());

    tool(GetSummary::class)->assertOk()->assertStructuredContentPaths(['from' => '2026-12-01', 'to' => '2026-12-31', 'expense' => 100, 'net' => -100]);
    tool(GetSummary::class, ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertStructuredContentPath('expense', 0);
    tool(GetSummary::class, ['from' => 'November'])->assertHasErrors();
});

// --- Adding

test('add_transaction saves the entry and reports the new balance', function () {
    tool(AddTransaction::class, newEntry(['note' => 'Weekly shop']))->assertOk()->assertSee('₹750.50');

    $entry = Transaction::sole();
    expect($entry)->type->toBe('expense')->amount->toBe('249.50')->title->toBe('Weekly shop')->user_id->toBe($this->user->id)
        ->and($entry->transaction_date->toDateString())->toBe('2026-12-26')
        ->and(balanceOf($this->hdfc))->toBe(750.5);
});

test('today means today in India', function () {
    $this->travelTo('2026-12-26 20:00:00'); // 27 Dec, 01:30 in India

    tool(AddTransaction::class, newEntry(['date' => '2026-12-27']))->assertOk();
    tool(AddTransaction::class, newEntry())->assertOk();
    tool(AddTransaction::class, newEntry(['date' => '2026-12-28']))->assertHasErrors();

    expect(Transaction::all()->map(fn ($entry) => $entry->transaction_date->toDateString())->unique()->all())->toBe(['2026-12-27']);
});

test('add_transaction refuses anything unclear or wrong', function (array $change, string $message) {
    Account::create(['name' => 'Old bank', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 0, 'is_active' => false]);
    Account::create(['name' => 'Card', 'type' => 'liability', 'subtype' => 'credit_card']);
    foreach (['Healthcare', 'Insurance'] as $parent) {
        Category::create(['name' => 'Health Insurance', 'type' => 'expense', 'parent_id' => Category::create(['name' => $parent, 'type' => 'expense'])->id]);
    }

    tool(AddTransaction::class, newEntry($change))->assertHasErrors([$message]);

    expect(Transaction::count())->toBe(0)->and(balanceOf($this->hdfc))->toBe(1000.0);
})->with([
    'zero' => [['amount' => 0], 'amount'],
    'three decimals' => [['amount' => 10.125], 'amount'],
    'over the limit' => [['amount' => 200000.01], '200000'],
    'more than the balance' => [['amount' => 1000.01], 'HDFC has only ₹1,000.00'],
    'unknown account' => [['account' => 'HDFC Savings'], 'list_accounts'],
    'archived account' => [['account' => 'Old bank'], 'archived'],
    'credit card' => [['account' => 'Card'], 'not supported'],
    'unknown category' => [['category' => 'Foood'], 'list_categories'],
    'income category for an expense' => [['category' => 'Salary'], 'expense'],
    'two categories with that name' => [['category' => 'Health Insurance'], 'Healthcare > Health Insurance'],
    'bad request id' => [['request_id' => '1'], 'request id'],
]);

test('the full category name settles which one is meant', function () {
    foreach (['Healthcare', 'Insurance'] as $parent) {
        Category::create(['name' => 'Health Insurance', 'type' => 'expense', 'parent_id' => Category::create(['name' => $parent, 'type' => 'expense'])->id]);
    }

    tool(AddTransaction::class, newEntry(['category' => 'insurance > health insurance']))->assertOk();

    expect(Transaction::sole()->category->parent->name)->toBe('Insurance');
});

test('a retried add does not save twice', function () {
    $entry = newEntry();

    tool(AddTransaction::class, $entry)->assertOk();
    tool(AddTransaction::class, $entry)->assertOk()->assertSee('already saved');
    tool(AddTransaction::class, ['amount' => 5] + $entry)->assertHasErrors();

    expect(Transaction::count())->toBe(1)->and(balanceOf($this->hdfc))->toBe(750.5);
});

test('add_transfer moves money between two of your accounts', function () {
    $transfer = ['from_account' => 'HDFC', 'to_account' => 'Cash', 'amount' => 300, 'request_id' => (string) Str::uuid()];

    tool(AddTransfer::class, $transfer)->assertOk()->assertSee(['₹700.00', '₹500.00']);
    tool(AddTransfer::class, ['to_account' => 'HDFC', 'request_id' => (string) Str::uuid()] + $transfer)->assertHasErrors(['different']);

    expect(Transaction::sole()->type)->toBe('transfer')->and([balanceOf($this->hdfc), balanceOf($this->cash)])->toBe([700.0, 500.0]);
});

// --- Changing, deleting and restoring entries

test('update_entry reads the entry back first and changes it only after a yes', function () {
    $id = spend()->id;
    $change = ['id' => $id, 'amount' => 150, 'category' => 'Food', 'note' => 'Fruit'];

    tool(UpdateEntry::class, $change)->assertOk()->assertSee('Nothing has changed yet')->assertStructuredContentPaths([
        'done' => false, 'current.amount' => 100, 'current.category' => 'Food > Groceries', 'after.amount' => 150, 'after.category' => 'Food', 'after.note' => 'Fruit', 'after.account' => 'HDFC',
    ]);
    tool(UpdateEntry::class, $change + ['confirm' => false])->assertStructuredContentPath('done', false);
    expect(balanceOf($this->hdfc))->toBe(900.0);

    tool(UpdateEntry::class, $change + ['confirm' => true])->assertOk()->assertStructuredContentPaths(['done' => true, 'entry.amount' => 150]);
    expect(balanceOf($this->hdfc))->toBe(850.0)->and(Transaction::find($id)->title)->toBe('Fruit');
});

test('update_entry can move an entry to another account and refuses empty or wrong changes', function () {
    $id = spend()->id;

    tool(UpdateEntry::class, ['id' => $id, 'account' => 'Cash', 'confirm' => true])->assertOk();
    expect([balanceOf($this->hdfc), balanceOf($this->cash)])->toBe([1000.0, 100.0]);

    tool(UpdateEntry::class, ['id' => $id])->assertHasErrors(['Nothing to change']);
    tool(UpdateEntry::class, ['id' => $id, 'amount' => 100, 'confirm' => true])->assertHasErrors(['Nothing to change']);
    tool(UpdateEntry::class, ['id' => $id, 'to_account' => 'HDFC', 'confirm' => true])->assertHasErrors(['no to_account']);
    tool(UpdateEntry::class, ['id' => $id, 'amount' => 201, 'confirm' => true])->assertHasErrors(['Cash has only']);
    expect(balanceOf($this->cash))->toBe(100.0);
});

test('delete_entry needs a yes and restore_entry undoes it', function () {
    $id = spend()->id;

    tool(DeleteEntry::class, ['id' => $id])->assertOk()->assertStructuredContentPaths(['done' => false, 'entry.amount' => 100, 'entry.note' => 'Vegetables']);
    expect(Transaction::count())->toBe(1);

    tool(DeleteEntry::class, ['id' => $id, 'confirm' => true])->assertOk()->assertSee('restore_entry');
    expect(Transaction::count())->toBe(0)->and(balanceOf($this->hdfc))->toBe(1000.0);
    tool(DeleteEntry::class, ['id' => $id, 'confirm' => true])->assertHasErrors(['trash']);

    tool(RestoreEntry::class, ['id' => $id])->assertOk();
    expect(Transaction::count())->toBe(1)->and(balanceOf($this->hdfc))->toBe(900.0);
    tool(RestoreEntry::class, ['id' => $id])->assertHasErrors(['not in the trash']);
});

test('entries of an archived account stay as they are', function () {
    $entry = spend(['amount' => 1000]);
    $trashed = spend(['amount' => 5, 'account_id' => $this->cash->id]);
    app(TransactionService::class)->deleteTransaction($trashed);
    $this->hdfc->update(['is_active' => false]);
    $this->cash->update(['is_active' => false]);

    tool(UpdateEntry::class, ['id' => $entry->id, 'amount' => 1, 'confirm' => true])->assertHasErrors(['archived']);
    tool(DeleteEntry::class, ['id' => $entry->id, 'confirm' => true])->assertHasErrors(['archived']);
    tool(RestoreEntry::class, ['id' => $trashed->id])->assertHasErrors(['archived']);
});

test('lending entries made in the app can be changed too', function () {
    $friend = Contact::create(['name' => 'Rahul']);
    $id = spend(['type' => 'lent', 'contact_id' => $friend->id, 'category_id' => null])->id;

    tool(UpdateEntry::class, ['id' => $id, 'amount' => 40, 'confirm' => true])->assertOk()->assertStructuredContentPath('entry.contact', 'Rahul');

    expect((float) $friend->fresh()->balance)->toBe(40.0)->and(balanceOf($this->hdfc))->toBe(960.0);
});

test('at most 10 deletes or archives an hour', function () {
    $ids = collect(range(1, 11))->map(fn () => spend(['amount' => 1])->id);

    $ids->take(10)->each(fn ($id) => tool(DeleteEntry::class, ['id' => $id, 'confirm' => true])->assertOk());
    tool(DeleteEntry::class, ['id' => $ids->last(), 'confirm' => true])->assertHasErrors(['10']);
    tool(ArchiveCategory::class, ['id' => $this->salary->id, 'confirm' => true])->assertHasErrors(['10']);
    expect(Transaction::count())->toBe(1);

    $this->travel(61)->minutes();
    tool(DeleteEntry::class, ['id' => $ids->last(), 'confirm' => true])->assertOk();
});

// --- Accounts

test('accounts can be added, changed, archived and restored', function () {
    tool(AddAccount::class, ['name' => 'Amazon gift card', 'type' => 'digital_wallet', 'opening_balance' => 500, 'opening_date' => '2026-12-01'])->assertOk()->assertSee('₹500.00');
    $account = Account::firstWhere('name', 'Amazon gift card');
    expect($account)->type->toBe('asset')->opening_balance->toBe('500.00')->and($account->opening_date->toDateString())->toBe('2026-12-01');
    tool(AddAccount::class, ['name' => 'amazon GIFT card', 'type' => 'cash'])->assertHasErrors(['already']);

    $change = ['id' => $account->id, 'name' => 'Amazon Pay', 'opening_balance' => 0];
    tool(UpdateAccount::class, $change)->assertStructuredContentPaths(['done' => false, 'current.name' => 'Amazon gift card', 'after.name' => 'Amazon Pay', 'after.balance' => 0]);
    expect($account->fresh()->name)->toBe('Amazon gift card');
    tool(UpdateAccount::class, $change + ['confirm' => true])->assertOk();
    expect($account->fresh())->name->toBe('Amazon Pay')->balance->toBe('0.00');

    tool(ArchiveAccount::class, ['id' => $account->id])->assertStructuredContentPath('done', false);
    expect($account->fresh()->is_active)->toBeTrue();
    tool(ArchiveAccount::class, ['id' => $account->id, 'confirm' => true])->assertOk();
    expect($account->fresh()->is_active)->toBeFalse()->and($account->fresh()->trashed())->toBeFalse();
    tool(RestoreAccount::class, ['id' => $account->id])->assertOk();
    expect($account->fresh()->is_active)->toBeTrue();
});

test('an account that holds money cannot be archived, even when confirmed', function () {
    tool(ArchiveAccount::class, ['id' => $this->hdfc->id])->assertHasErrors(['₹1,000.00']);
    tool(ArchiveAccount::class, ['id' => $this->hdfc->id, 'confirm' => true])->assertHasErrors(['₹1,000.00']);

    expect($this->hdfc->fresh()->is_active)->toBeTrue();
});

// --- Categories

test('categories can be added, changed, archived and restored', function () {
    tool(AddCategory::class, ['name' => 'Snacks', 'type' => 'expense', 'parent' => 'Food'])->assertOk()->assertSee('Food > Snacks');
    tool(AddCategory::class, ['name' => 'snacks', 'type' => 'expense', 'parent' => 'food'])->assertHasErrors(['already']);
    tool(AddCategory::class, ['name' => 'Bonus', 'type' => 'income', 'parent' => 'Food'])->assertHasErrors(['income']);
    $snacks = Category::firstWhere('name', 'Snacks');

    tool(UpdateCategory::class, ['id' => $snacks->id, 'name' => 'Tea'])->assertStructuredContentPaths(['done' => false, 'after.name' => 'Food > Tea']);
    tool(UpdateCategory::class, ['id' => $snacks->id, 'name' => 'Tea', 'confirm' => true])->assertOk();
    expect($snacks->fresh()->name)->toBe('Tea');

    tool(ArchiveCategory::class, ['id' => $snacks->id])->assertStructuredContentPath('done', false);
    tool(ArchiveCategory::class, ['id' => $snacks->id, 'confirm' => true])->assertOk();
    tool(AddTransaction::class, newEntry(['category' => 'Tea']))->assertHasErrors(['archived']);
    tool(RestoreCategory::class, ['id' => $snacks->id])->assertOk();
    tool(AddTransaction::class, newEntry(['category' => 'Tea']))->assertOk();
});

test('a used category keeps its type', function () {
    spend();

    tool(UpdateCategory::class, ['id' => $this->groceries->id, 'type' => 'income', 'confirm' => true])->assertHasErrors(['type']);
    tool(UpdateCategory::class, ['id' => $this->salary->id, 'type' => 'expense', 'confirm' => true])->assertOk();
});

// --- Safety

test("no tool can reach another user's records", function (string $tool, string $kind, array $extra) {
    $other = User::factory()->create();
    $owner = ['user_id' => $other->id];
    auth()->forgetUser();
    $account = Account::create($owner + ['name' => 'Secret', 'type' => 'asset', 'subtype' => 'cash', 'balance' => 0]);
    $category = Category::create($owner + ['name' => 'Private', 'type' => 'expense']);
    $entry = Transaction::create($owner + ['type' => 'expense', 'amount' => 7, 'account_id' => $account->id, 'category_id' => $category->id, 'transaction_date' => '2026-12-01']);
    $target = ['account' => $account, 'category' => $category, 'entry' => $entry][$kind];
    if (in_array($tool, [RestoreEntry::class])) {
        $entry->delete();
    }
    $before = $target->newQueryWithoutScopes()->find($target->id)->getAttributes();

    tool($tool, ['id' => $target->id, 'confirm' => true] + $extra)->assertHasErrors(['no '.$kind]);

    expect($target->newQueryWithoutScopes()->find($target->id)->getAttributes())->toBe($before);
})->with([
    [GetEntry::class, 'entry', []],
    [UpdateEntry::class, 'entry', ['amount' => 1]],
    [DeleteEntry::class, 'entry', []],
    [RestoreEntry::class, 'entry', []],
    [UpdateAccount::class, 'account', ['name' => 'Mine now']],
    [ArchiveAccount::class, 'account', []],
    [RestoreAccount::class, 'account', []],
    [UpdateCategory::class, 'category', ['name' => 'Mine now']],
    [ArchiveCategory::class, 'category', []],
    [RestoreCategory::class, 'category', []],
]);

test('names of other users are unknown', function () {
    Account::create(['user_id' => User::factory()->create()->id, 'name' => 'Secret', 'type' => 'asset', 'subtype' => 'cash', 'balance' => 500]);

    tool(AddTransaction::class, newEntry(['account' => 'Secret']))->assertHasErrors(['list_accounts']);
    tool(ListAccounts::class, ['include_archived' => true])->assertDontSee('Secret');
});

test('every call is written to the audit log with the old and new values', function () {
    $id = spend()->id;
    tool(ListAccounts::class);
    tool(UpdateEntry::class, ['id' => $id, 'amount' => 150]);
    tool(UpdateEntry::class, ['id' => $id, 'amount' => 150, 'confirm' => true]);
    tool(DeleteEntry::class, ['id' => 999, 'confirm' => true]);

    $log = McpAuditLog::orderBy('id')->get();
    expect($log->map->only(['tool', 'status'])->all())->toBe([
        ['tool' => 'list_accounts', 'status' => 'ok'],
        ['tool' => 'update_entry', 'status' => 'asked'],
        ['tool' => 'update_entry', 'status' => 'ok'],
        ['tool' => 'delete_entry', 'status' => 'refused'],
    ]);
    expect($log[2])->user_id->toBe($this->user->id)
        ->and($log[2]->arguments)->toMatchArray(['id' => $id, 'amount' => 150])
        ->and($log[2]->before['amount'])->toEqual(100)
        ->and($log[2]->after['amount'])->toEqual(150)
        ->and($log[3]->message)->toContain('no entry');
});

test('a crash saves nothing and gives no details away', function () {
    McpAuditLog::creating(fn (McpAuditLog $log) => $log->status === 'ok' ? throw new RuntimeException('secret detail') : null);

    tool(AddTransaction::class, newEntry())->assertHasErrors(['Nothing was saved'])->assertDontSee('secret detail');

    expect(Transaction::count())->toBe(0)->and(balanceOf($this->hdfc))->toBe(1000.0)
        ->and(McpAuditLog::sole()->status)->toBe('failed');
});
