<?php

use App\Mcp\Reports\GetSummary;
use App\Mcp\Reports\QueryLedger;
use App\Mcp\Reports\Report;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Contact;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    useTestPassportKeys();
    $this->travelTo('2026-12-26 12:00:00');
    $make = function (User $user, string $prefix, float $factor) {
        auth()->setUser($user);
        $accounts = app(AccountService::class);
        $bank = $accounts->create(['name' => $prefix.'HDFC', 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 10000]);
        $cash = $accounts->create(['name' => $prefix.'Cash', 'type' => 'asset', 'subtype' => 'cash', 'balance' => 1000]);
        $food = Category::create(['name' => $prefix.'Food', 'type' => 'expense']);
        $snacks = Category::create(['name' => $prefix.'Snacks', 'type' => 'expense', 'parent_id' => $food->id]);
        $fuel = Category::create(['name' => $prefix.'Fuel', 'type' => 'expense']);
        $salary = Category::create(['name' => $prefix.'Salary', 'type' => 'income']);
        $friend = Contact::create(['name' => $prefix.'Rahul']);
        Budget::create(['category_id' => $food->id, 'amount' => 500, 'period' => 'monthly', 'start_date' => '2026-12-01', 'include_subcategories' => true]);
        foreach ([
            ['expense', 100.10, '2026-12-01', $bank, ['category_id' => $food->id, 'title' => 'Rice']],
            ['expense', 50.20, '2026-12-05', $cash, ['category_id' => $snacks->id, 'title' => 'Chips']],
            ['expense', 200, '2026-12-26', $bank, ['category_id' => $fuel->id]],
            ['expense', 70, '2025-12-31', $cash, ['category_id' => $fuel->id]],
            ['income', 5000, '2026-12-01', $bank, ['category_id' => $salary->id]],
            ['transfer', 300, '2026-12-02', $bank, ['to_account_id' => $cash->id]],
            ['lent', 80, '2026-12-03', $cash, ['contact_id' => $friend->id]],
        ] as [$type, $amount, $date, $account, $extra]) {
            app(TransactionService::class)->createTransaction($extra + ['type' => $type, 'amount' => $amount * $factor, 'transaction_date' => $date, 'account_id' => $account->id]);
        }
    };
    $make(User::factory()->create(), 'Other ', 7);
    $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
    $make($this->user, '', 1);
});

function sql(string $sql)
{
    return tool(QueryLedger::class, ['sql' => $sql]);
}

test('get_summary covers any named period or exact dates', function (array $when, int|float $expense, int|float $income) {
    tool(GetSummary::class, $when)->assertOk()->assertStructuredContentPaths(['expense' => $expense, 'income' => $income]);
})->with([
    'this month if nothing is said' => [[], 350.3, 5000],
    'today' => [['period' => 'today'], 200, 0],
    'week' => [['period' => 'week'], 200, 0],
    'year' => [['period' => 'year'], 350.3, 5000],
    'last year' => [['period' => 'last_year'], 70, 0],
    'exact dates' => [['from' => '2025-12-31', 'to' => '2026-12-01'], 170.1, 5000],
]);

test('report groups spending in every way', function (string $by, array $expected) {
    $found = [];
    tool(Report::class, ['group_by' => $by, 'period' => 'month'])->assertStructuredContent(function ($json) use (&$found) {
        $found = collect($json->toArray()['rows'])->pluck('total', 'group')->all();
        $json->etc();
    });

    expect($found)->toEqual($expected);
})->with([
    'category' => ['category', ['Fuel' => 200, 'Food' => 100.1, 'Food > Snacks' => 50.2]],
    'main category' => ['main_category', ['Fuel' => 200, 'Food' => 150.3]],
    'account' => ['account', ['HDFC' => 300.1, 'Cash' => 50.2]],
    'day' => ['day', ['2026-12-01' => 100.1, '2026-12-05' => 50.2, '2026-12-26' => 200]],
    'week' => ['week', ['2026-11-30' => 150.3, '2026-12-21' => 200]],
    'month' => ['month', ['2026-12' => 350.3]],
    'weekday' => ['weekday', ['Tuesday' => 100.1, 'Saturday' => 250.2]],
]);

test('report filters by account, category, contact, type, amount and words', function (array $filters, int|float $total, int $entries) {
    tool(Report::class, $filters)->assertOk()->assertStructuredContentPaths(['total' => $total, 'entries' => $entries]);
})->with([
    'account' => [['account' => 'cash'], 50.2, 1],
    'category with its subcategories' => [['category' => 'Food'], 150.3, 2],
    'contact' => [['contact' => 'Rahul', 'types' => ['lent']], 80, 1],
    'income' => [['types' => ['income']], 5000, 1],
    'all time' => [['category' => 'Fuel', 'period' => 'all'], 270, 2],
    'large ones' => [['min_amount' => 100], 300.1, 2],
    'words' => [['text' => 'chip'], 50.2, 1],
]);

test('report also gives the average and the largest', function () {
    tool(Report::class, ['group_by' => 'account'])->assertStructuredContentPaths([
        'rows.0.group' => 'HDFC', 'rows.0.entries' => 2, 'rows.0.average' => 150.05, 'rows.0.largest' => 200,
    ]);
});

test('query_ledger answers any question about the own data', function () {
    sql("select main_category, round(sum(amount), 2) as total from entries where type = 'expense' and date >= '2026-12-01' group by 1 order by 2 desc")
        ->assertOk()->assertStructuredContentPaths(['columns' => ['main_category', 'total'], 'rows' => [['Fuel', 200], ['Food', 150.3]]]);
    sql('select a.name, a.balance, count(e.id) from accounts a left join entries e on e.account = a.name group by a.name order by a.name')
        ->assertStructuredContentPath('rows.0', ['Cash', 1099.8, 3]);
    sql("select strftime('%m', date) m, sum(amount) over (order by date) from entries where type = 'expense' limit 1")->assertOk();
    sql('select name, balance from contacts')->assertStructuredContentPath('rows', [['Rahul', 80]]);
    sql('select category, spent, remaining, resets_on from budgets')->assertStructuredContentPath('rows', [['Food', 150.3, 349.7, '2027-01-01']]);
    sql('select today from info')->assertStructuredContentPath('rows', [['2026-12-26']]);
});

test('query_ledger holds nothing of other users', function () {
    foreach (['accounts', 'categories', 'contacts', 'entries', 'budgets'] as $table) {
        sql("select * from {$table}")->assertOk()->assertDontSee('Other');
    }
    sql('select count(*) from entries')->assertStructuredContentPath('rows', [[7]]);
    sql('select * from users')->assertHasErrors(['no such table']);
    sql('select password from entries')->assertHasErrors(['no such column']);
});

test('query_ledger can only read', function (string $attack) {
    $before = DB::table('transactions')->get()->toArray();

    sql($attack)->assertHasErrors();

    expect(DB::table('transactions')->get()->toArray())->toEqual($before);
})->with([
    'delete from entries',
    'update accounts set balance = 0',
    "insert into contacts (name) values ('x')",
    'drop table entries',
    'create table x (y)',
    "attach database '/tmp/ledger-attack.sqlite' as x",
    'pragma table_info(entries)',
    'vacuum',
    'begin',
    "select load_extension('x')",
    "select writefile('/tmp/x', 'y')",
    'select length(randomblob(900000000))',
    'with recursive n(x) as (select 1 union all select x + 1 from n) select count(*) from n',
    '',
]);

test('query_ledger returns a limited number of rows', function () {
    sql('select a.id from entries a, entries b, entries c')->assertOk()->assertStructuredContentCount(200, 'rows')->assertStructuredContentPath('more', true);
});

test('reports leave the ledger as it was', function () {
    $before = [Transaction::count(), DB::table('accounts')->sum('balance')];

    tool(Report::class);
    tool(GetSummary::class);
    sql('select 1');

    expect([Transaction::count(), DB::table('accounts')->sum('balance')])->toEqual($before);
});
