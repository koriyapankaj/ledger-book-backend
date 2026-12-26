<?php

use App\Models\EmailVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function storeVerificationCode(User $user, string $code): void
{
    EmailVerification::create([
        'email' => $user->email,
        'code' => Hash::make($code),
        'attempts' => 0,
        'expires_at' => now()->addMinutes(10),
        'last_sent_at' => now(),
    ]);
}

test('an already verified email cannot be used to log in without a valid code', function () {
    $user = User::factory()->create();

    $this->postJson('/api/email/verify-code', ['email' => $user->email, 'code' => '000000'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('code')
        ->assertJsonMissingPath('token');

    expect($user->tokens()->count())->toBe(0);
});

test('a code cannot be used a second time to log in', function () {
    $user = User::factory()->unverified()->create();
    storeVerificationCode($user, '123456');

    $this->postJson('/api/email/verify-code', ['email' => $user->email, 'code' => '123456'])->assertOk();

    $this->postJson('/api/email/verify-code', ['email' => $user->email, 'code' => '123456'])
        ->assertUnprocessable()
        ->assertJsonMissingPath('token');

    expect($user->tokens()->count())->toBe(1);
});

test('a correct code verifies the email and logs the user in', function () {
    $user = User::factory()->unverified()->create();
    storeVerificationCode($user, '123456');

    $this->postJson('/api/email/verify-code', ['email' => $user->email, 'code' => '123456'])
        ->assertOk()
        ->assertJsonStructure(['token', 'user' => ['id', 'email']]);

    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

test('a wrong code does not verify the email or log the user in', function () {
    $user = User::factory()->unverified()->create();
    storeVerificationCode($user, '123456');

    $this->postJson('/api/email/verify-code', ['email' => $user->email, 'code' => '654321'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('code');

    expect($user->fresh()->email_verified_at)->toBeNull()
        ->and($user->tokens()->count())->toBe(0);
});
