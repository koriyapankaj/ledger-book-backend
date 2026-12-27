<?php

use App\Models\Account;
use App\Models\BillAccount;
use App\Models\BillEntry;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Contact;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** Create one of everything for a user. */
function ledgerFor(User $user, string $prefix): array
{
    $owner = ['user_id' => $user->id];
    $account = Account::create($owner + ['name' => "$prefix bank", 'type' => 'asset', 'subtype' => 'bank_account', 'balance' => 1000]);
    $category = Category::create($owner + ['name' => "$prefix food", 'type' => 'expense']);
    $contact = Contact::create($owner + ['name' => "$prefix friend"]);
    $bill = BillAccount::create($owner + ['name' => "$prefix milk", 'category_id' => $category->id, 'unit' => 'litre']);
    $bill->rates()->create($owner + ['rate' => 70]);

    return [
        'accounts' => $account,
        'categories' => $category,
        'contacts' => $contact,
        'transactions' => Transaction::create($owner + [
            'type' => 'expense', 'amount' => 100, 'account_id' => $account->id,
            'category_id' => $category->id, 'transaction_date' => '2026-12-26', 'title' => "$prefix lunch",
        ]),
        'budgets' => Budget::create($owner + [
            'category_id' => $category->id, 'amount' => 500, 'period' => 'monthly', 'start_date' => '2026-12-01',
        ]),
        'bill-accounts' => $bill,
        'bill-entries' => BillEntry::create($owner + [
            'bill_account_id' => $bill->id, 'entry_date' => '2026-12-25', 'quantity' => 1, 'rate' => 70, 'amount' => 70,
        ]),
    ];
}

beforeEach(function () {
    $this->theirs = ledgerFor(User::factory()->create(), 'their');
    $this->user = User::factory()->create();
    $this->mine = ledgerFor($this->user, 'my');
    Sanctum::actingAs($this->user);
});

test("another user's records cannot be read, changed or deleted", function (string $resource, array $change) {
    $record = $this->theirs[$resource];
    $before = $record->fresh()->withoutRelations()->getAttributes();
    $url = "/api/{$resource}/{$record->id}";

    $this->getJson($url)->assertNotFound();
    $this->putJson($url, $change)->assertNotFound();
    $this->deleteJson($url)->assertNotFound();

    expect($record->newQueryWithoutScopes()->find($record->id)->getAttributes())->toBe($before);
})->with([
    'account' => ['accounts', ['name' => 'hacked', 'balance' => 0]],
    'category' => ['categories', ['name' => 'hacked']],
    'contact' => ['contacts', ['name' => 'hacked']],
    'transaction' => ['transactions', ['amount' => 1]],
    'budget' => ['budgets', ['amount' => 1]],
]);

test("another user's bills cannot be reached", function () {
    $bill = $this->theirs['bill-accounts'];
    $day = $this->theirs['bill-entries'];
    $before = $day->fresh()->getAttributes();

    $this->getJson("/api/bill-accounts/{$bill->id}")->assertNotFound();
    $this->putJson("/api/bill-accounts/{$bill->id}", ['name' => 'hacked'])->assertNotFound();
    $this->deleteJson("/api/bill-accounts/{$bill->id}")->assertNotFound();
    $this->postJson("/api/bill-accounts/{$bill->id}/rates", ['rate' => 1])->assertNotFound();
    $this->getJson("/api/bill-accounts/{$bill->id}/entries")->assertNotFound();
    $this->postJson("/api/bill-accounts/{$bill->id}/entries", ['entry_date' => '2026-12-26', 'quantity' => 1])->assertNotFound();
    $this->getJson("/api/bill-accounts/{$bill->id}/settlement")->assertNotFound();
    $this->postJson("/api/bill-accounts/{$bill->id}/settle", ['account_id' => $this->mine['accounts']->id, 'up_to' => '2026-12-26', 'payment_date' => '2026-12-26', 'expected_amount' => 70])->assertNotFound();
    $this->putJson("/api/bill-entries/{$day->id}", ['quantity' => 9])->assertNotFound();
    $this->deleteJson("/api/bill-entries/{$day->id}")->assertNotFound();

    expect(BillEntry::withoutGlobalScopes()->find($day->id)->getAttributes())->toBe($before)
        ->and($this->getJson('/api/bill-accounts')->json('bill_accounts'))->toHaveCount(1);
});

test("a bill cannot use another user's category or account", function () {
    $url = "/api/bill-accounts/{$this->mine['bill-accounts']->id}";
    $new = ['name' => 'Papers', 'unit' => 'copy', 'rate' => 6, 'category_id' => $this->theirs['categories']->id];

    $this->postJson('/api/bill-accounts', $new)->assertUnprocessable()->assertJsonValidationErrors('category_id');
    $this->putJson($url, ['category_id' => $new['category_id']])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    $this->postJson("{$url}/settle", ['account_id' => $this->theirs['accounts']->id, 'up_to' => '2026-12-26', 'payment_date' => '2026-12-26', 'expected_amount' => 70])
        ->assertUnprocessable()->assertJsonValidationErrors('account_id');
});

test("a new transaction cannot point at another user's records", function (string $field, string $resource, string $type) {
    $payload = [
        'type' => $type, 'amount' => 10, 'transaction_date' => '2026-12-26',
        'account_id' => $this->mine['accounts']->id,
        'category_id' => $this->mine['categories']->id,
        'contact_id' => $this->mine['contacts']->id,
        $field => $this->theirs[$resource]->id,
    ];

    $this->postJson('/api/transactions', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    ['account_id', 'accounts', 'expense'],
    ['to_account_id', 'accounts', 'transfer'],
    ['category_id', 'categories', 'expense'],
    ['contact_id', 'contacts', 'lent'],
]);

test("an existing transaction cannot be moved to another user's records", function (string $field, string $resource) {
    $this->putJson("/api/transactions/{$this->mine['transactions']->id}", [$field => $this->theirs[$resource]->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    ['account_id', 'accounts'],
    ['to_account_id', 'accounts'],
    ['category_id', 'categories'],
    ['contact_id', 'contacts'],
]);

test('a deleted account cannot be used for a new transaction', function () {
    $closed = Account::create(['name' => 'Closed', 'type' => 'asset', 'subtype' => 'cash']);
    $closed->delete();

    $this->postJson('/api/transactions', [
        'type' => 'expense', 'amount' => 10, 'transaction_date' => '2026-12-26',
        'account_id' => $closed->id, 'category_id' => $this->mine['categories']->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('account_id');
});

test("a category cannot be placed under another user's category", function () {
    $theirs = $this->theirs['categories']->id;

    $this->postJson('/api/categories', ['name' => 'Snacks', 'type' => 'expense', 'parent_id' => $theirs])
        ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    $this->putJson("/api/categories/{$this->mine['categories']->id}", ['parent_id' => $theirs])
        ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
});

test('the owner filter works for any login guard, not only Sanctum', function () {
    // Stands in for an OAuth guard such as Passport's.
    Auth::viaRequest('fake-oauth', fn (Request $request) => User::find($request->header('X-User')));
    config(['auth.guards.oauth-test' => ['driver' => 'fake-oauth', 'provider' => 'users']]);
    Route::middleware('auth:oauth-test')->get('/oauth-test', fn () => [
        'accounts' => Account::pluck('name'),
        'transactions' => Transaction::pluck('title'),
    ]);
    $this->app['auth']->forgetGuards();

    $this->getJson('/oauth-test', ['X-User' => $this->user->id])
        ->assertOk()
        ->assertExactJson(['accounts' => ['my bank'], 'transactions' => ['my lunch']]);
});

test("the model layer refuses to change another user's record even without the filter", function (string $action) {
    $theirs = Account::withoutUserScope()->find($this->theirs['accounts']->id);

    expect(fn () => $action === 'delete' ? $theirs->delete() : $theirs->update(['name' => 'hacked']))
        ->toThrow(AuthorizationException::class);
})->with(['update', 'delete']);

test('a record cannot be handed over to another user', function () {
    expect(fn () => $this->mine['accounts']->update(['user_id' => $this->theirs['accounts']->user_id]))
        ->toThrow(AuthorizationException::class);
});
