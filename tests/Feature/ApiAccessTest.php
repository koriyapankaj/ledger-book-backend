<?php

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('login returns a token that opens protected routes', function () {
    $user = User::factory()->create();

    $token = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
        ->assertOk()
        ->json('token');

    $this->withToken($token)->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('user.email', $user->email);
});

test('protected routes reject requests without a token', function () {
    $this->getJson('/api/accounts')->assertUnauthorized();
});

test('an unverified user cannot log in', function () {
    $user = User::factory()->unverified()->create();

    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
        ->assertForbidden()
        ->assertJsonPath('requires_verification', true);
});

test('users only see their own accounts', function () {
    $other = User::factory()->create();
    $hidden = Account::create(['user_id' => $other->id, 'name' => 'Other', 'type' => 'asset', 'subtype' => 'cash']);

    Sanctum::actingAs(User::factory()->create());
    Account::create(['name' => 'Mine', 'type' => 'asset', 'subtype' => 'cash']);

    $this->getJson('/api/accounts')
        ->assertOk()
        ->assertJsonCount(1, 'accounts')
        ->assertJsonPath('accounts.0.name', 'Mine');

    $this->getJson("/api/accounts/{$hidden->id}")->assertNotFound();
});

test('list and report endpoints respond', function (string $path) {
    Sanctum::actingAs(User::factory()->create());
    $category = Category::create(['name' => 'Food', 'type' => 'expense']);
    Budget::create(['category_id' => $category->id, 'amount' => 500, 'period' => 'monthly', 'start_date' => '2026-12-01']);

    $this->getJson("/api/{$path}")->assertOk();
})->with([
    'accounts', 'accounts-summary', 'categories', 'contacts', 'contacts-summary', 'budgets',
    'transactions', 'transactions?period=month&search=a', 'transactions-statistics', 'transactions-spending-by-category',
]);
