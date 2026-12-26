<?php

use App\Mcp\Tools\AddAccount;
use App\Mcp\Tools\AddBudget;
use App\Mcp\Tools\AddCategory;
use App\Mcp\Tools\AddContact;
use App\Mcp\Tools\AddTransaction;
use App\Mcp\Tools\ArchiveContact;
use App\Mcp\Tools\DeleteBudget;
use App\Mcp\Tools\DeleteEntry;
use App\Mcp\Tools\FindEntries;
use App\Mcp\Tools\LendOrBorrow;
use App\Mcp\Tools\ListAccounts;
use App\Mcp\Tools\ListBudgets;
use App\Mcp\Tools\ListContacts;
use App\Mcp\Tools\RestoreBudget;
use App\Mcp\Tools\RestoreContact;
use App\Mcp\Tools\SetAccountBalance;
use App\Mcp\Tools\SettleContact;
use App\Mcp\Tools\UpdateAccount;
use App\Mcp\Tools\UpdateBudget;
use App\Mcp\Tools\UpdateCategory;
use App\Mcp\Tools\UpdateContact;
use App\Mcp\Tools\UpdateEntry;
use App\Models\Account;
use App\Models\Budget;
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

    $this->bank = app(AccountService::class)->create(['name' => 'HDFC', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 10000]);
    $this->cash = app(AccountService::class)->create(['name' => 'Cash', 'type' => 'asset', 'subtype' => 'cash', 'balance' => 100]);
    $this->food = Category::create(['name' => 'Food', 'type' => 'expense']);
    $this->snacks = Category::create(['name' => 'Snacks', 'type' => 'expense', 'parent_id' => $this->food->id]);
    $this->salary = Category::create(['name' => 'Salary', 'type' => 'income']);
    $this->rahul = Contact::create(['name' => 'Rahul']);
});

function record(string $type, float $amount, array $extra = []): Transaction
{
    return app(TransactionService::class)->createTransaction($extra + [
        'type' => $type, 'amount' => $amount, 'account_id' => test()->bank->id, 'transaction_date' => '2026-12-26',
        'category_id' => $type === 'income' ? test()->salary->id : test()->food->id,
        'to_account_id' => test()->cash->id, 'contact_id' => test()->rahul->id,
    ]);
}

function requestId(): array
{
    return ['request_id' => (string) Str::uuid()];
}

function owed(): float
{
    return (float) test()->rahul->fresh()->balance;
}

// --- "Set my cash to 90"

test('a balance can be set to an exact amount with an adjustment entry', function (int|float $target, string $type, int|float $difference) {
    $call = ['account' => 'cash', 'balance' => $target];

    tool(SetAccountBalance::class, $call)->assertOk()->assertStructuredContentPaths([
        'done' => false, 'balance_now' => 100, 'balance_after' => $target, 'adjustment.type' => $type, 'adjustment.amount' => $difference,
    ]);
    expect(Transaction::count())->toBe(0);

    tool(SetAccountBalance::class, $call + ['confirm' => true])->assertOk()->assertStructuredContentPath('balance', $target);

    $entry = Transaction::sole();
    expect(balanceOf($this->cash))->toEqual($target)
        ->and($entry)->type->toBe($type)->title->toBe('Balance adjustment')
        ->and((float) $entry->amount)->toEqual($difference)
        ->and($entry->category->name)->toBe('Balance adjustment')
        ->and($this->cash->fresh()->opening_balance)->toBe('100.00');
})->with([
    'less than it shows' => [90, 'expense', 10],
    'more than it shows' => [250.75, 'income', 150.75],
    'empty' => [0, 'expense', 100],
]);

test('setting a balance twice adjusts once, and it can be undone', function () {
    $call = ['account' => 'Cash', 'balance' => 90, 'confirm' => true];
    tool(SetAccountBalance::class, $call)->assertOk();
    tool(SetAccountBalance::class, $call)->assertOk()->assertSee('already');
    expect(Transaction::count())->toBe(1);

    tool(DeleteEntry::class, ['id' => Transaction::sole()->id, 'confirm' => true])->assertOk();
    expect(balanceOf($this->cash))->toBe(100.0);

    // The category is made once and reused.
    tool(SetAccountBalance::class, ['account' => 'Cash', 'balance' => 80, 'note' => 'Counted my wallet', 'confirm' => true])->assertOk();
    expect(Category::where('name', 'Balance adjustment')->count())->toBe(1)->and(Transaction::sole()->title)->toBe('Counted my wallet');
    tool(SetAccountBalance::class, ['account' => 'Cash', 'balance' => -5, 'confirm' => true])->assertHasErrors();
});

test('the balance is exact even if money moved between the question and the yes', function () {
    tool(SetAccountBalance::class, ['account' => 'Cash', 'balance' => 90]);
    record('expense', 30, ['account_id' => $this->cash->id]);

    tool(SetAccountBalance::class, ['account' => 'Cash', 'balance' => 90, 'confirm' => true])->assertOk();
    expect(balanceOf($this->cash))->toBe(90.0);
});

// --- Contacts

test('contacts can be added, changed, archived and restored', function () {
    tool(AddContact::class, ['name' => 'Priya', 'phone' => '98765', 'email' => 'p@example.com', 'notes' => 'Office'])->assertOk();
    $priya = Contact::firstWhere('name', 'Priya');
    expect($priya)->phone->toBe('98765')->email->toBe('p@example.com')->notes->toBe('Office');
    tool(AddContact::class, ['name' => ' PRIYA '])->assertHasErrors(['already']);

    tool(UpdateContact::class, ['id' => $priya->id, 'phone' => '111', 'notes' => ''])->assertStructuredContentPaths(['done' => false, 'current.phone' => '98765', 'after.phone' => '111']);
    tool(UpdateContact::class, ['id' => $priya->id, 'phone' => '111', 'notes' => '', 'confirm' => true])->assertOk();
    expect($priya->fresh())->phone->toBe('111')->notes->toBeNull()->email->toBe('p@example.com');

    tool(ArchiveContact::class, ['id' => $priya->id, 'confirm' => true])->assertOk();
    expect($priya->fresh()->is_active)->toBeFalse();
    tool(LendOrBorrow::class, ['type' => 'lent', 'contact' => 'Priya', 'account' => 'HDFC', 'amount' => 1] + requestId())->assertHasErrors(['archived']);
    tool(RestoreContact::class, ['id' => $priya->id])->assertOk();
    expect($priya->fresh()->is_active)->toBeTrue();
});

test('a contact with open money cannot be archived', function () {
    record('lent', 50);

    tool(ArchiveContact::class, ['id' => $this->rahul->id, 'confirm' => true])->assertHasErrors(['₹50.00']);
    expect($this->rahul->fresh()->is_active)->toBeTrue();
});

// --- Lend, borrow, settle, who owes whom

test('lending, part payment and settling', function () {
    tool(LendOrBorrow::class, ['type' => 'lent', 'contact' => 'rahul', 'account' => 'HDFC', 'amount' => 500, 'note' => 'Lunch'] + requestId())
        ->assertOk()->assertSee('Rahul owes you ₹500.00');
    expect([balanceOf($this->bank), owed()])->toBe([9500.0, 500.0]);

    tool(SettleContact::class, ['contact' => 'Rahul', 'account' => 'Cash', 'amount' => 200] + requestId())->assertOk()->assertSee('₹300.00');
    expect([balanceOf($this->cash), owed()])->toBe([300.0, 300.0]);

    tool(SettleContact::class, ['contact' => 'Rahul', 'account' => 'Cash', 'amount' => 300.01] + requestId())->assertHasErrors(['only ₹300.00']);
    tool(SettleContact::class, ['contact' => 'Rahul', 'account' => 'Cash'] + requestId())->assertOk()->assertSee('settled');
    expect([balanceOf($this->cash), owed()])->toBe([600.0, 0.0])->and(Transaction::latest('id')->first()->type)->toBe('repayment_in');
    tool(SettleContact::class, ['contact' => 'Rahul', 'account' => 'Cash'] + requestId())->assertHasErrors(['nothing to settle']);
});

test('borrowing and paying back', function () {
    tool(LendOrBorrow::class, ['type' => 'borrowed', 'contact' => 'Rahul', 'account' => 'Cash', 'amount' => 400] + requestId())->assertOk()->assertSee('You owe Rahul ₹400.00');

    tool(SettleContact::class, ['contact' => 'Rahul', 'account' => 'HDFC'] + requestId())->assertOk();

    expect([balanceOf($this->cash), balanceOf($this->bank), owed()])->toBe([500.0, 9600.0, 0.0])
        ->and(Transaction::latest('id')->first()->type)->toBe('repayment_out');
});

test('a repeated settle or loan does not count twice', function () {
    $loan = ['type' => 'lent', 'contact' => 'Rahul', 'account' => 'HDFC', 'amount' => 500] + requestId();
    tool(LendOrBorrow::class, $loan);
    tool(LendOrBorrow::class, $loan)->assertOk()->assertSee('already saved');
    $settle = ['contact' => 'Rahul', 'account' => 'HDFC'] + requestId();
    tool(SettleContact::class, $settle)->assertOk();
    tool(SettleContact::class, $settle)->assertOk()->assertSee('already saved');

    expect(Transaction::count())->toBe(2)->and(owed())->toBe(0.0);
});

test('lending more than the account holds is refused', function () {
    tool(LendOrBorrow::class, ['type' => 'lent', 'contact' => 'Rahul', 'account' => 'Cash', 'amount' => 101] + requestId())->assertHasErrors(['Cash has only']);
});

test('list_contacts tells who owes whom', function () {
    $priya = Contact::create(['name' => 'Priya']);
    Contact::create(['name' => 'Amit']);
    record('lent', 500);
    record('borrowed', 200, ['contact_id' => $priya->id]);

    tool(ListContacts::class)->assertOk()->assertStructuredContentCount(3, 'contacts')->assertStructuredContentPaths([
        'contacts.0.name' => 'Rahul', 'contacts.0.balance' => 500, 'contacts.0.status' => 'owes you',
        'contacts.1.name' => 'Priya', 'contacts.1.balance' => -200, 'contacts.1.status' => 'you owe',
        'owed_to_you' => 500, 'you_owe' => 200, 'net' => 300,
    ]);
    tool(ListContacts::class, ['only_open' => true])->assertStructuredContentCount(2, 'contacts');
});

test('entries can be found by contact and by named period', function () {
    record('lent', 5);
    record('expense', 7, ['transaction_date' => '2026-12-01']);

    tool(FindEntries::class, ['contact' => 'rahul'])->assertStructuredContentCount(1, 'entries')->assertStructuredContentPath('entries.0.contact', 'Rahul');
    tool(FindEntries::class, ['period' => 'today'])->assertStructuredContentCount(1, 'entries');
    tool(FindEntries::class, ['period' => 'month'])->assertStructuredContentCount(2, 'entries');
});

// --- Editing everything about an entry

test('description and reference can be saved, changed and cleared', function () {
    tool(AddTransaction::class, ['type' => 'expense', 'amount' => 10, 'account' => 'HDFC', 'category' => 'Food', 'description' => 'Long story', 'reference' => 'UPI-1'] + requestId())
        ->assertOk()->assertStructuredContentPaths(['entry.description' => 'Long story', 'entry.reference' => 'UPI-1']);
    $id = Transaction::sole()->id;

    tool(UpdateEntry::class, ['id' => $id, 'description' => '', 'reference' => 'UPI-2', 'confirm' => true])->assertOk();
    expect(Transaction::sole())->description->toBeNull()->reference_number->toBe('UPI-2');
});

test('the type of an entry can change, and balances follow', function (string $from, array $change, array $balances) {
    $id = record($from, 100)->id;

    tool(UpdateEntry::class, ['id' => $id] + $change)->assertOk()->assertStructuredContentPaths(['done' => false, 'after.type' => $change['type']]);
    tool(UpdateEntry::class, ['id' => $id, 'confirm' => true] + $change)->assertOk();

    expect([balanceOf($this->bank), balanceOf($this->cash), owed()])->toBe($balances)->and(Transaction::sole()->type)->toBe($change['type']);
})->with([
    'expense was really a loan' => ['expense', ['type' => 'lent', 'contact' => 'Rahul'], [9900.0, 100.0, 100.0]],
    'expense was really a transfer' => ['expense', ['type' => 'transfer', 'to_account' => 'Cash'], [9900.0, 200.0, 0.0]],
    'transfer was really spending' => ['transfer', ['type' => 'expense', 'category' => 'Snacks'], [9900.0, 100.0, 0.0]],
    'lent was really borrowed' => ['lent', ['type' => 'borrowed'], [10100.0, 100.0, -100.0]],
    'expense was really income' => ['expense', ['type' => 'income', 'category' => 'Salary'], [10100.0, 100.0, 0.0]],
]);

test('a change of type asks for what is missing and hides what no longer applies', function () {
    $id = record('expense', 100)->id;

    tool(UpdateEntry::class, ['id' => $id, 'type' => 'lent', 'confirm' => true])->assertHasErrors(['contact']);
    tool(UpdateEntry::class, ['id' => $id, 'type' => 'transfer', 'confirm' => true])->assertHasErrors(['to_account']);
    tool(UpdateEntry::class, ['id' => $id, 'type' => 'income', 'confirm' => true])->assertHasErrors(['income category']);
    tool(UpdateEntry::class, ['id' => $id, 'type' => 'transfer', 'to_account' => 'HDFC', 'confirm' => true])->assertHasErrors(['different']);
    tool(UpdateEntry::class, ['id' => $id, 'type' => 'lent', 'contact' => 'Rahul'])->assertStructuredContentMissingPath('after.category');
    expect(balanceOf($this->bank))->toBe(9900.0);
});

test('the contact of a loan can be corrected', function () {
    $priya = Contact::create(['name' => 'Priya']);
    $id = record('lent', 60)->id;

    tool(UpdateEntry::class, ['id' => $id, 'contact' => 'Priya', 'confirm' => true])->assertOk();

    expect(owed())->toBe(0.0)->and((float) $priya->fresh()->balance)->toBe(60.0);
});

// --- All fields of accounts and categories

test('every account field can be set and changed', function () {
    tool(AddAccount::class, ['name' => 'Axis', 'type' => 'bank_account', 'bank_name' => 'Axis Bank', 'account_number' => '**12', 'color' => '#112233', 'notes' => 'Salary account', 'include_in_total' => false])->assertOk();
    $axis = Account::firstWhere('name', 'Axis');
    expect($axis)->bank_name->toBe('Axis Bank')->account_number->toBe('**12')->color->toBe('#112233')->notes->toBe('Salary account')->include_in_total->toBeFalse();

    tool(UpdateAccount::class, ['id' => $axis->id, 'notes' => '', 'color' => '#445566', 'include_in_total' => true, 'confirm' => true])->assertOk();
    expect($axis->fresh())->notes->toBeNull()->color->toBe('#445566')->include_in_total->toBeTrue()->bank_name->toBe('Axis Bank');
    tool(UpdateAccount::class, ['id' => $axis->id, 'color' => 'red', 'confirm' => true])->assertHasErrors(['color']);

    tool(ListAccounts::class)->assertStructuredContentPaths(['assets' => 10100, 'liabilities' => 0, 'total' => 10100]);
});

test('every category field can be set and changed, including its parent', function () {
    tool(AddCategory::class, ['name' => 'Pets', 'type' => 'expense', 'icon' => 'heart', 'color' => '#112233', 'order' => 4, 'description' => 'Dog'])->assertOk();
    $pets = Category::firstWhere('name', 'Pets');
    expect($pets)->icon->toBe('heart')->color->toBe('#112233')->order->toBe(4)->description->toBe('Dog');

    tool(UpdateCategory::class, ['id' => $pets->id, 'icon' => 'home', 'order' => 1, 'description' => '', 'parent' => 'Food', 'confirm' => true])->assertOk();
    expect($pets->fresh())->icon->toBe('home')->order->toBe(1)->description->toBeNull()->parent_id->toBe($this->food->id);
    tool(UpdateCategory::class, ['id' => $pets->id, 'parent' => '', 'confirm' => true])->assertOk();
    expect($pets->fresh()->parent_id)->toBeNull();

    tool(UpdateCategory::class, ['id' => $this->food->id, 'parent' => 'Pets', 'confirm' => true])->assertHasErrors(['subcategories']);
    tool(UpdateCategory::class, ['id' => $pets->id, 'icon' => 'dragon', 'confirm' => true])->assertHasErrors(['icon']);
});

// --- Budgets

test('a recurring budget can be made and shows what is left', function () {
    record('expense', 300, ['transaction_date' => '2026-12-05']);
    record('expense', 200, ['category_id' => $this->snacks->id]);
    record('expense', 999, ['transaction_date' => '2026-11-30']);

    tool(AddBudget::class, ['category' => 'Food', 'amount' => 800])->assertOk()->assertStructuredContentPaths([
        'budget.category' => 'Food', 'budget.repeats' => 'monthly', 'budget.includes_subcategories' => true,
        'budget.spent' => 500, 'budget.left' => 300, 'budget.from' => '2026-12-01', 'budget.to' => '2026-12-31', 'budget.resets_on' => '2027-01-01',
    ]);
    tool(ListBudgets::class)->assertOk()->assertStructuredContentPath('budgets.0.left', 300);

    $this->travelTo('2027-01-01 12:00:00');
    tool(ListBudgets::class, ['category' => 'food'])->assertStructuredContentPaths(['budgets.0.spent' => 0, 'budgets.0.left' => 800]);
});

test('weekly, yearly and one-time budgets', function () {
    tool(AddBudget::class, ['category' => 'Food', 'amount' => 100, 'period' => 'weekly'])->assertStructuredContentPath('budget.from', '2026-12-21');
    tool(AddBudget::class, ['category' => 'Food', 'amount' => 100, 'period' => 'yearly'])->assertStructuredContentPath('budget.from', '2026-01-01');
    tool(AddBudget::class, ['category' => 'Snacks', 'amount' => 100, 'start_date' => '2026-12-24', 'end_date' => '2027-01-02'])
        ->assertStructuredContentPaths(['budget.repeats' => 'no, runs once', 'budget.to' => '2027-01-02', 'budget.includes_subcategories' => false]);
});

test('add_budget refuses what makes no sense', function () {
    tool(AddBudget::class, ['category' => 'Food', 'amount' => 800])->assertOk();

    tool(AddBudget::class, ['category' => 'Food', 'amount' => 900])->assertHasErrors(['already']);
    tool(AddBudget::class, ['category' => 'Salary', 'amount' => 900])->assertHasErrors(['expense']);
    tool(AddBudget::class, ['category' => 'Snacks', 'amount' => 0])->assertHasErrors(['amount']);
    tool(AddBudget::class, ['category' => 'Snacks', 'amount' => 5, 'start_date' => '2026-12-10', 'end_date' => '2026-12-09'])->assertHasErrors(['end date']);
    expect(Budget::count())->toBe(1);
});

test('a budget can be changed, paused, deleted and restored', function () {
    tool(AddBudget::class, ['category' => 'Food', 'amount' => 800]);
    $id = Budget::sole()->id;

    tool(UpdateBudget::class, ['id' => $id, 'amount' => 1000])->assertStructuredContentPaths(['done' => false, 'current.amount' => 800, 'after.amount' => 1000, 'after.left' => 1000]);
    expect(Budget::sole()->amount)->toBe('800.00');
    tool(UpdateBudget::class, ['id' => $id, 'amount' => 1000, 'period' => 'weekly', 'include_subcategories' => false, 'confirm' => true])
        ->assertStructuredContentPaths(['budget.amount' => 1000, 'budget.repeats' => 'weekly', 'budget.from' => '2026-12-21', 'budget.includes_subcategories' => false]);
    tool(UpdateBudget::class, ['id' => $id, 'end_date' => '2026-12-31', 'confirm' => true])->assertStructuredContentPath('budget.repeats', 'no, runs once');
    tool(UpdateBudget::class, ['id' => $id, 'end_date' => '', 'active' => false, 'confirm' => true])->assertStructuredContentPaths(['budget.repeats' => 'weekly', 'budget.active' => false]);
    tool(UpdateBudget::class, ['id' => $id, 'active' => false])->assertHasErrors(['Nothing to change']);
    tool(ListBudgets::class)->assertStructuredContentCount(0, 'budgets');
    tool(ListBudgets::class, ['include_inactive' => true])->assertStructuredContentCount(1, 'budgets');

    tool(DeleteBudget::class, ['id' => $id])->assertStructuredContentPath('done', false);
    tool(DeleteBudget::class, ['id' => $id, 'confirm' => true])->assertOk();
    expect(Budget::count())->toBe(0);
    tool(ListBudgets::class, ['only_trash' => true])->assertStructuredContentPath('budgets.0.id', $id);
    tool(RestoreBudget::class, ['id' => $id])->assertOk();
    expect(Budget::count())->toBe(1);
});

// --- Safety

test("the new tools cannot reach another user's records", function (string $tool, string $kind, array $extra) {
    $owner = ['user_id' => User::factory()->create()->id];
    auth()->forgetUser();
    $contact = Contact::create($owner + ['name' => 'Stranger']);
    $category = Category::create($owner + ['name' => 'Private', 'type' => 'expense']);
    $budget = Budget::create($owner + ['category_id' => $category->id, 'amount' => 5, 'period' => 'monthly', 'start_date' => '2026-12-01']);
    $target = ['contact' => $contact, 'budget' => $budget][$kind];
    if ($tool === RestoreBudget::class) {
        $budget->delete();
    }
    $before = $target->newQueryWithoutScopes()->find($target->id)->getAttributes();

    tool($tool, ['id' => $target->id, 'confirm' => true] + $extra)->assertHasErrors(['no '.$kind]);

    expect($target->newQueryWithoutScopes()->find($target->id)->getAttributes())->toBe($before);
})->with([
    [UpdateContact::class, 'contact', ['name' => 'Mine']],
    [ArchiveContact::class, 'contact', []],
    [RestoreContact::class, 'contact', []],
    [UpdateBudget::class, 'budget', ['amount' => 1]],
    [DeleteBudget::class, 'budget', []],
    [RestoreBudget::class, 'budget', []],
]);

test("another user's contacts and budgets are never shown", function () {
    $owner = ['user_id' => User::factory()->create()->id];
    auth()->forgetUser();
    Contact::create($owner + ['name' => 'Stranger', 'balance' => 77]);
    Budget::create($owner + ['category_id' => $this->food->id, 'amount' => 5, 'period' => 'monthly', 'start_date' => '2026-12-01']);

    tool(ListContacts::class, ['include_archived' => true])->assertDontSee('Stranger')->assertStructuredContentPath('owed_to_you', 0);
    tool(ListBudgets::class, ['include_inactive' => true])->assertStructuredContentCount(0, 'budgets');
    tool(LendOrBorrow::class, ['type' => 'lent', 'contact' => 'Stranger', 'account' => 'HDFC', 'amount' => 1] + requestId())->assertHasErrors(['list_contacts']);
});

test('deleting budgets and archiving contacts share the hourly limit', function () {
    config(['mcp.removals_per_hour' => 1]);
    tool(AddBudget::class, ['category' => 'Food', 'amount' => 800]);
    tool(DeleteBudget::class, ['id' => Budget::sole()->id, 'confirm' => true])->assertOk();

    tool(ArchiveContact::class, ['id' => $this->rahul->id, 'confirm' => true])->assertHasErrors(['an hour']);
    expect(McpAuditLog::where('status', 'refused')->count())->toBe(1);
});
