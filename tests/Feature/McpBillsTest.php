<?php

use App\Mcp\Reports\GetSummary;
use App\Mcp\Reports\QueryLedger;
use App\Mcp\Tools\AddBillAccount;
use App\Mcp\Tools\AddBillEntry;
use App\Mcp\Tools\ArchiveBillAccount;
use App\Mcp\Tools\ArchiveCategory;
use App\Mcp\Tools\DeleteBillEntry;
use App\Mcp\Tools\DeleteEntry;
use App\Mcp\Tools\GetBill;
use App\Mcp\Tools\GetEntry;
use App\Mcp\Tools\ListBills;
use App\Mcp\Tools\RestoreBillAccount;
use App\Mcp\Tools\RestoreEntry;
use App\Mcp\Tools\SettleBill;
use App\Mcp\Tools\UpdateBillAccount;
use App\Mcp\Tools\UpdateBillEntry;
use App\Mcp\Tools\UpdateCategory;
use App\Mcp\Tools\UpdateEntry;
use App\Models\BillAccount;
use App\Models\BillEntry;
use App\Models\Category;
use App\Models\McpAuditLog;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\BillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    useTestPassportKeys();
    $this->travelTo('2027-01-03 12:00:00');
    $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
    auth()->setUser($this->user);

    $this->bank = app(AccountService::class)->create(['name' => 'HDFC', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 5000]);
    $this->cash = app(AccountService::class)->create(['name' => 'Cash', 'type' => 'asset', 'subtype' => 'cash', 'balance' => 100]);
    $this->milk = Category::create(['name' => 'Milk', 'type' => 'expense']);
    $this->bill = app(BillService::class)->create(['name' => 'Ramesh Milk', 'category_id' => $this->milk->id, 'unit' => 'litre', 'rate' => 70]);
});

function milkOn(string $date, float $quantity): BillEntry
{
    return app(BillService::class)->addEntry(test()->bill, ['entry_date' => $date, 'quantity' => $quantity]);
}

function openBill(): float
{
    return app(BillService::class)->due(test()->bill->fresh())['due'];
}

function payMilk(array $overrides = []): array
{
    return $overrides + ['bill' => 'ramesh milk', 'account' => 'HDFC', 'request_id' => (string) Str::uuid()];
}

// --- Daily entries

test('a day is recorded by voice and is not an expense', function () {
    tool(AddBillEntry::class, ['bill' => 'ramesh milk', 'quantity' => 0.5])->assertOk()
        ->assertSee('Saved 0.5 litre for 3 Jan 2027')
        ->assertStructuredContentPaths(['entry.date' => '2027-01-03', 'entry.amount' => 35, 'bill.due' => 35]);

    expect(Transaction::count())->toBe(0)->and(balanceOf($this->bank))->toBe(5000.0);
    tool(GetSummary::class)->assertStructuredContentPath('expense', 0);
});

test('a forgotten day can be recorded later, a future one cannot', function () {
    tool(AddBillEntry::class, ['bill' => 'Ramesh Milk', 'quantity' => 1, 'date' => '2027-01-01'])->assertOk()->assertSee('1 Jan 2027');
    tool(AddBillEntry::class, ['bill' => 'Ramesh Milk', 'quantity' => 1, 'date' => '2027-01-04'])->assertHasErrors(['date']);

    expect(openBill())->toBe(70.0);
});

test('the same day is not counted twice', function () {
    $half = ['bill' => 'Ramesh Milk', 'quantity' => 0.5];
    tool(AddBillEntry::class, $half);

    tool(AddBillEntry::class, $half)->assertHasErrors(['already has 0.5 litre on 3 Jan 2027', 'update_bill_entry']);
    expect(openBill())->toBe(35.0);
});

test('an unpaid day of the past is changed and deleted only after a yes', function () {
    milkOn('2026-12-20', 0.5);
    milkOn('2027-01-02', 1);
    $change = ['bill' => 'Ramesh Milk', 'date' => '2026-12-20', 'quantity' => 1.5];

    tool(UpdateBillEntry::class, $change)->assertOk()->assertStructuredContentPaths(['done' => false, 'current.amount' => 35, 'after.amount' => 105]);
    expect(openBill())->toBe(105.0);
    tool(UpdateBillEntry::class, $change + ['confirm' => true])->assertOk()->assertStructuredContentPath('bill.due', 175);

    tool(UpdateBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-20', 'new_date' => '2026-12-21', 'note' => 'Guests', 'confirm' => true])
        ->assertStructuredContentPaths(['entry.date' => '2026-12-21', 'entry.note' => 'Guests', 'entry.quantity' => 1.5]);
    tool(UpdateBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-21', 'new_date' => '2027-01-02'])->assertHasErrors(['already has 1 litre']);
    tool(UpdateBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-21', 'quantity' => 1.5])->assertHasErrors(['Nothing to change']);

    tool(DeleteBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-21'])->assertStructuredContentPaths(['done' => false, 'entry.amount' => 105]);
    expect(openBill())->toBe(175.0);
    tool(DeleteBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-21', 'confirm' => true])->assertOk()->assertStructuredContentPath('bill.due', 70);
    tool(DeleteBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-21', 'confirm' => true])->assertHasErrors(['no entry for Ramesh Milk on 21 Dec 2026']);
});

test('a preview saves nothing', function () {
    $day = milkOn('2026-12-20', 0.5);
    $before = $day->fresh()->getAttributes();

    tool(UpdateBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-20', 'quantity' => 2, 'new_date' => '2026-12-22']);
    tool(DeleteBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-20']);
    tool(UpdateBillAccount::class, ['id' => $this->bill->id, 'rate' => 80, 'rate_from' => '2026-12-01', 'name' => 'Other']);
    tool(SettleBill::class, payMilk());

    expect($day->fresh()->getAttributes())->toBe($before)->and($this->bill->fresh()->name)->toBe('Ramesh Milk')
        ->and($this->bill->rates()->count())->toBe(1)->and(Transaction::count())->toBe(0);
});

// --- Looking

test('list_bills says what is due', function () {
    milkOn('2026-12-31', 1);
    milkOn('2027-01-02', 0.5);

    tool(ListBills::class)->assertOk()->assertStructuredContentPaths([
        'total_due' => 105,
        'bills.0.name' => 'Ramesh Milk',
        'bills.0.rate' => 70,
        'bills.0.due' => 105,
        'bills.0.due_months' => [['month' => '2026-12', 'days' => 1, 'quantity' => 1, 'amount' => 70], ['month' => '2027-01', 'days' => 1, 'quantity' => 0.5, 'amount' => 35]],
    ]);
});

test('get_bill shows the days of a month and the ones without an entry', function () {
    milkOn('2026-12-29', 1);
    milkOn('2026-12-31', 0.5);
    milkOn('2027-01-02', 1);

    tool(GetBill::class, ['bill' => 'Ramesh Milk'])->assertStructuredContentPaths([
        'month' => '2027-01', 'total.days' => 1, 'entries.0.date' => '2027-01-02', 'days_without_entry' => ['2027-01-01', '2027-01-03'],
    ]);
    tool(GetBill::class, ['bill' => 'Ramesh Milk', 'month' => '2026-12'])->assertStructuredContentPaths([
        'total' => ['days' => 2, 'quantity' => 1.5, 'amount' => 105], 'entries.1.quantity' => 0.5, 'days_without_entry' => ['2026-12-30'],
    ]);
    tool(GetBill::class, ['bill' => 'Tiffin'])->assertHasErrors(['no bill account named', 'list_bills']);
});

// --- Bill accounts and rates

test('a bill account can be added, changed, archived and restored', function () {
    Category::create(['name' => 'Papers', 'type' => 'expense']);
    tool(AddBillAccount::class, ['name' => 'City Times', 'category' => 'papers', 'unit' => 'copy', 'rate' => 6])->assertOk()
        ->assertStructuredContentPaths(['bill.rate' => 6, 'bill.unit' => 'copy', 'bill.category' => 'Papers']);
    tool(AddBillAccount::class, ['name' => 'city times', 'category' => 'Papers', 'unit' => 'copy', 'rate' => 6])->assertHasErrors(['already a bill account']);
    $id = BillAccount::firstWhere('name', 'City Times')->id;

    tool(UpdateBillAccount::class, ['id' => $id, 'name' => 'Sunday Times', 'category' => 'Milk', 'unit' => 'paper', 'notes' => 'Only Sundays', 'confirm' => true])
        ->assertOk()->assertStructuredContentPaths(['bill.name' => 'Sunday Times', 'bill.category' => 'Milk', 'bill.unit' => 'paper', 'bill.notes' => 'Only Sundays']);
    tool(UpdateBillAccount::class, ['id' => $id])->assertHasErrors(['Nothing to change']);

    tool(ArchiveBillAccount::class, ['id' => $id])->assertStructuredContentPath('done', false);
    tool(ArchiveBillAccount::class, ['id' => $id, 'confirm' => true])->assertOk();
    tool(ListBills::class)->assertDontSee('Sunday Times');
    tool(ListBills::class, ['include_archived' => true])->assertSee('Sunday Times');
    tool(AddBillEntry::class, ['bill' => 'Sunday Times', 'quantity' => 1])->assertHasErrors(['archived']);
    tool(RestoreBillAccount::class, ['id' => $id])->assertOk();
    tool(AddBillEntry::class, ['bill' => 'Sunday Times', 'quantity' => 1])->assertOk();
});

test('a bill account with money due cannot be archived', function () {
    milkOn('2027-01-01', 1);

    tool(ArchiveBillAccount::class, ['id' => $this->bill->id])->assertHasErrors(['₹70.00 due']);
});

test('a new rate counts from its day', function () {
    milkOn('2026-12-15', 1);
    milkOn('2026-12-16', 1);
    milkOn('2026-12-17', 1);
    $change = ['id' => $this->bill->id, 'rate' => 75, 'rate_from' => '2026-12-16'];

    tool(UpdateBillAccount::class, $change)->assertStructuredContentPaths(['done' => false, 'days_that_change' => 2, 'due_now' => 210, 'due_after' => 220]);
    tool(UpdateBillAccount::class, $change + ['confirm' => true])->assertOk()->assertStructuredContentPaths(['bill.rate' => 75, 'bill.due' => 220]);

    // Today if no day is given, and "start" corrects the first rate.
    tool(UpdateBillAccount::class, ['id' => $this->bill->id, 'rate' => 80, 'confirm' => true])->assertOk()->assertStructuredContentPaths(['bill.rate' => 80, 'bill.due' => 220]);
    tool(UpdateBillAccount::class, ['id' => $this->bill->id, 'rate' => 60, 'rate_from' => 'start', 'confirm' => true])->assertOk()->assertStructuredContentPath('bill.due', 210);
    tool(UpdateBillAccount::class, ['id' => $this->bill->id, 'rate_from' => '2026-12-01'])->assertHasErrors(['rate']);
    tool(UpdateBillAccount::class, ['id' => $this->bill->id, 'rate' => 60, 'rate_from' => 'soon'])->assertHasErrors(['rate from']);
});

// --- Settling

test('settle_bill reads the total back, then makes one expense', function () {
    milkOn('2026-12-30', 1);
    milkOn('2026-12-31', 0.5);
    milkOn('2027-01-02', 1);

    $call = payMilk();
    tool(SettleBill::class, $call)->assertOk()->assertSee('amount: 105')->assertStructuredContentPaths([
        'done' => false, 'pays.amount' => 105, 'pays.days' => 2, 'pays.up_to' => '2026-12-31', 'account' => 'HDFC', 'date' => '2027-01-03', 'left_due' => 70,
    ]);
    tool(SettleBill::class, $call + ['confirm' => true])->assertHasErrors(['amount']);
    tool(SettleBill::class, $call + ['confirm' => true, 'amount' => 100])->assertHasErrors(['The total is now ₹105.00']);
    expect(Transaction::count())->toBe(0);

    tool(SettleBill::class, $call + ['confirm' => true, 'amount' => 105])->assertOk()
        ->assertSee('Paid ₹105.00')
        ->assertStructuredContentPaths(['entry.amount' => 105, 'entry.category' => 'Milk', 'bill.due' => 70, 'account_balance' => 4895]);
    expect(balanceOf($this->bank))->toBe(4895.0);

    // The same call again, because the answer got lost.
    tool(SettleBill::class, $call + ['confirm' => true, 'amount' => 105])->assertOk()->assertSee('already saved');
    expect(Transaction::count())->toBe(1)->and(balanceOf($this->bank))->toBe(4895.0);
});

test('settle_bill can pay until another day and on another date', function () {
    milkOn('2026-12-31', 1);
    milkOn('2027-01-01', 1);

    tool(SettleBill::class, payMilk(['up_to' => '2027-01-01', 'date' => '2027-01-02', 'confirm' => true, 'amount' => 140]))->assertOk()
        ->assertStructuredContentPaths(['entry.date' => '2027-01-02', 'bill.due' => 0]);
});

test('settle_bill refuses what cannot be paid', function () {
    tool(SettleBill::class, payMilk())->assertHasErrors(['Nothing is due']);

    milkOn('2026-12-31', 2);
    tool(SettleBill::class, payMilk(['account' => 'Cash', 'confirm' => true, 'amount' => 140]))->assertHasErrors(['Cash has only']);
    config(['mcp.max_amount' => 100]);
    tool(SettleBill::class, payMilk())->assertHasErrors(['more than ₹100.00', 'app']);
    expect(Transaction::count())->toBe(0);
});

test('settled days are locked and the payment can be undone', function () {
    milkOn('2026-12-31', 1);
    tool(SettleBill::class, payMilk(['confirm' => true, 'amount' => 70]))->assertOk();
    $id = Transaction::sole()->id;

    tool(UpdateBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-31', 'quantity' => 2])->assertHasErrors(['already settled']);
    tool(DeleteBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2026-12-31'])->assertHasErrors(['already settled']);
    tool(UpdateEntry::class, ['id' => $id, 'amount' => 60])->assertHasErrors(['total of the days']);
    tool(UpdateEntry::class, ['id' => $id, 'account' => 'Cash'])->assertOk()->assertStructuredContentPath('after.account', 'Cash');
    tool(GetEntry::class, ['id' => $id])->assertStructuredContentPaths(['entry.pays_bill' => 'Ramesh Milk', 'entry.bill_days' => [['date' => '2026-12-31', 'quantity' => 1, 'unit' => 'litre', 'rate' => 70, 'amount' => 70, 'paid_on' => '2027-01-03']]]);

    tool(DeleteEntry::class, ['id' => $id])->assertSee('days it paid would be due again');
    tool(DeleteEntry::class, ['id' => $id, 'confirm' => true])->assertOk()->assertSee('settle_bill')->assertDontSee('restore_entry');
    expect(openBill())->toBe(70.0)->and(balanceOf($this->bank))->toBe(5000.0);
    tool(RestoreEntry::class, ['id' => $id])->assertHasErrors(['Settle the bill again']);
});

test('a category that a bill uses keeps its type and stays active', function () {
    tool(ArchiveCategory::class, ['id' => $this->milk->id, 'confirm' => true])->assertHasErrors(['Ramesh Milk']);
    tool(UpdateCategory::class, ['id' => $this->milk->id, 'type' => 'income', 'confirm' => true])->assertHasErrors(['type']);
});

// --- Questions and safety

test('query_ledger knows the bills of this user only', function () {
    milkOn('2026-12-31', 1.5);
    milkOn('2027-01-02', 1);
    tool(SettleBill::class, payMilk(['confirm' => true, 'amount' => 105]));
    $other = User::factory()->create();
    auth()->setUser($other);
    $theirs = app(BillService::class)->create(['name' => 'Secret Milk', 'category_id' => null, 'unit' => 'litre', 'rate' => 1]);
    app(BillService::class)->addEntry($theirs, ['entry_date' => '2027-01-01', 'quantity' => 9]);
    auth()->setUser($this->user);

    tool(QueryLedger::class, ['sql' => 'select name, category, unit, rate, due, archived from bills'])
        ->assertOk()->assertStructuredContentPath('rows', [['Ramesh Milk', 'Milk', 'litre', 70, 70, 0]]);
    tool(QueryLedger::class, ['sql' => 'select bill, date, quantity, amount, paid_on from bill_entries order by date'])
        ->assertStructuredContentPath('rows', [['Ramesh Milk', '2026-12-31', 1.5, 105, '2027-01-03'], ['Ramesh Milk', '2027-01-02', 1, 70, null]]);
});

test("no bill tool can reach another user's bills", function (string $tool, array $arguments) {
    $other = User::factory()->create();
    auth()->setUser($other);
    $theirs = app(BillService::class)->create(['name' => 'Secret Milk', 'category_id' => null, 'unit' => 'litre', 'rate' => 1]);
    $day = app(BillService::class)->addEntry($theirs, ['entry_date' => '2027-01-01', 'quantity' => 9]);
    auth()->setUser($this->user);
    $seen = fn () => [BillAccount::withoutGlobalScopes()->find($theirs->id)->getAttributes(), BillEntry::withoutGlobalScopes()->find($day->id)->getAttributes()];
    $before = $seen();

    tool($tool, array_map(fn ($value) => $value === 'ID' ? $theirs->id : $value, $arguments) + ['confirm' => true])->assertHasErrors(['no bill account']);

    expect($seen())->toBe($before);
    tool(ListBills::class, ['include_archived' => true])->assertDontSee('Secret');
})->with([
    [GetBill::class, ['bill' => 'Secret Milk']],
    [AddBillEntry::class, ['bill' => 'Secret Milk', 'quantity' => 1]],
    [UpdateBillEntry::class, ['bill' => 'Secret Milk', 'date' => '2027-01-01', 'quantity' => 1]],
    [DeleteBillEntry::class, ['bill' => 'Secret Milk', 'date' => '2027-01-01']],
    [SettleBill::class, ['bill' => 'Secret Milk', 'account' => 'HDFC', 'amount' => 9, 'request_id' => '0b8f1a52-6f0e-4c1c-9d5e-0f5a3f1f7a11']],
    [UpdateBillAccount::class, ['id' => 'ID', 'name' => 'Mine']],
    [ArchiveBillAccount::class, ['id' => 'ID']],
    [RestoreBillAccount::class, ['id' => 'ID']],
]);

test('bill changes are written to the audit log and share the hourly limit', function () {
    config(['mcp.removals_per_hour' => 1]);
    milkOn('2027-01-01', 1);
    milkOn('2027-01-02', 1);
    tool(DeleteBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2027-01-01', 'confirm' => true])->assertOk();

    expect(McpAuditLog::sole())->tool->toBe('delete_bill_entry')->status->toBe('ok')->before->toMatchArray(['date' => '2027-01-01', 'amount' => 70]);
    tool(DeleteBillEntry::class, ['bill' => 'Ramesh Milk', 'date' => '2027-01-02', 'confirm' => true])->assertHasErrors(['an hour']);
});
