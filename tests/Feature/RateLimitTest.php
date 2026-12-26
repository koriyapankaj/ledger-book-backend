<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

test('login is blocked after 5 tries a minute for the same email', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $ignored) {
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
    }

    $this->postJson('/api/login', ['email' => strtoupper($user->email), 'password' => 'password'])->assertTooManyRequests();
    $this->travel(61)->seconds();
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
});

test('login is blocked after 20 tries a minute from one address across emails', function () {
    foreach (range(1, 20) as $i) {
        $this->postJson('/api/login', ['email' => "user{$i}@example.com", 'password' => 'wrong'])->assertUnprocessable();
    }

    $this->postJson('/api/login', ['email' => 'user21@example.com', 'password' => 'wrong'])->assertTooManyRequests();
});

test('sign-up and code endpoints are limited', function (string $path, array $body, int $allowed) {
    foreach (range(1, $allowed) as $ignored) {
        expect($this->postJson("/api/{$path}", $body)->status())->not->toBe(429);
    }

    $this->postJson("/api/{$path}", $body)->assertTooManyRequests();
})->with([
    ['register', [], 5],
    ['auth/google', [], 20],
    ['email/verify-code', ['email' => 'a@example.com', 'code' => '000000'], 5],
    ['email/resend-code', ['email' => 'a@example.com'], 5],
]);

test('logged-in requests are limited per user', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/accounts')->assertOk()->assertHeader('X-RateLimit-Limit', 120);
});
