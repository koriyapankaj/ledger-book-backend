<?php

use App\Mail\AccountMessage;
use App\Mail\VerifyEmailCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    $this->user = User::factory()->create(['name' => 'Old Name', 'email' => 'old@example.com']);
    Sanctum::actingAs($this->user);
});

/** Ask to change the email and return the code that was sent to the new address. */
function askForNewEmail(string $email, string $password = 'password'): string
{
    test()->postJson('/api/me/email', ['email' => $email, 'current_password' => $password])->assertOk();
    $code = null;
    Mail::assertSent(VerifyEmailCode::class, function (VerifyEmailCode $mail) use ($email, &$code) {
        $code = $mail->hasTo($email) ? $mail->code : $code;

        return $mail->hasTo($email);
    });

    return $code;
}

test('the new routes need a login', function (string $method, string $path) {
    app('auth')->forgetGuards();

    $this->json($method, "/api/{$path}")->assertUnauthorized();
})->with([['PATCH', 'me'], ['PUT', 'me/password'], ['POST', 'me/email'], ['POST', 'me/email/confirm']]);

test('a user can change their name and timezone', function () {
    $other = User::factory()->create(['name' => 'Someone Else']);

    $this->patchJson('/api/me', ['name' => 'New Name', 'timezone' => 'Europe/London'])
        ->assertOk()
        ->assertJsonPath('user.name', 'New Name')
        ->assertJsonPath('user.timezone', 'Europe/London');

    // One field alone works too, and so do the older names some browsers still use.
    $this->patchJson('/api/me', ['timezone' => 'Asia/Calcutta'])->assertOk()->assertJsonPath('user.name', 'New Name');
    $this->getJson('/api/me')->assertJsonPath('user.name', 'New Name')->assertJsonPath('user.timezone', 'Asia/Calcutta');
    expect($other->fresh()->name)->toBe('Someone Else');
});

test('wrong profile values are refused', function (array $body, string $field) {
    $this->patchJson('/api/me', $body)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect($this->user->fresh()->name)->toBe('Old Name');
})->with([
    [['name' => ''], 'name'],
    [['name' => str_repeat('a', 256)], 'name'],
    [['timezone' => 'Mars/Base'], 'timezone'],
]);

test('the profile form cannot change anything else', function () {
    $before = $this->user->fresh()->only(['email', 'password', 'google_id', 'is_active', 'email_verified_at']);

    $this->patchJson('/api/me', [
        'name' => 'New Name', 'email' => 'x@example.com', 'password' => 'Hacked12', 'google_id' => 'x',
        'is_active' => false, 'email_verified_at' => null,
    ])->assertOk();

    expect($this->user->fresh()->only(array_keys($before)))->toEqual($before);
});

test('the profile tells whether there is a password, never the password itself', function () {
    $this->getJson('/api/me')->assertJsonPath('user.has_password', true)->assertJsonMissingPath('user.password');

    $this->user->forceFill(['password' => null])->save();
    $this->getJson('/api/me')->assertJsonPath('user.has_password', false);
});

test('the email changes only after the code from the new address', function () {
    $code = askForNewEmail('new@example.com');
    expect($this->user->fresh()->email)->toBe('old@example.com');

    $this->postJson('/api/me/email/confirm', ['code' => '000000'])->assertUnprocessable()->assertJsonValidationErrors('code');
    expect($this->user->fresh()->email)->toBe('old@example.com');

    $this->postJson('/api/me/email/confirm', ['code' => $code])->assertOk()->assertJsonPath('user.email', 'new@example.com');
    expect($this->user->fresh())->email->toBe('new@example.com')->email_verified_at->not->toBeNull();

    // The old address hears about it, and the code works only once.
    Mail::assertSent(AccountMessage::class, fn (AccountMessage $mail) => $mail->hasTo('old@example.com') && str_contains($mail->heading, 'email'));
    $this->postJson('/api/me/email/confirm', ['code' => $code])->assertUnprocessable();

    app('auth')->forgetGuards();
    $this->postJson('/api/login', ['email' => 'new@example.com', 'password' => 'password'])->assertOk();
    $this->postJson('/api/login', ['email' => 'old@example.com', 'password' => 'password'])->assertUnprocessable();
});

test('changing the email needs the password and a free address', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->postJson('/api/me/email', ['email' => 'new@example.com', 'current_password' => 'wrong'])
        ->assertUnprocessable()->assertJsonValidationErrors('current_password');
    $this->postJson('/api/me/email', ['email' => 'taken@example.com', 'current_password' => 'password'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->postJson('/api/me/email', ['email' => 'old@example.com', 'current_password' => 'password'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');

    Mail::assertNothingSent();
});

test('someone who took the address in the meantime keeps it', function () {
    $code = askForNewEmail('new@example.com');
    User::factory()->create(['email' => 'new@example.com']);

    $this->postJson('/api/me/email/confirm', ['code' => $code])->assertUnprocessable();

    expect($this->user->fresh()->email)->toBe('old@example.com');
});

test('a code that another user asked for cannot move this account to their address', function () {
    // The attacker proves the address with their own account and password...
    $attacker = User::factory()->create();
    Sanctum::actingAs($attacker);
    $code = askForNewEmail('attacker@example.com');

    // ...and then tries that code with a stolen login of the user.
    Sanctum::actingAs($this->user);
    $this->postJson('/api/me/email/confirm', ['email' => 'attacker@example.com', 'code' => $code])->assertUnprocessable();

    expect($this->user->fresh()->email)->toBe('old@example.com');
});

test('a user without a password sets one before changing the email', function () {
    $this->user->forceFill(['password' => null, 'google_id' => 'g'])->save();

    $this->postJson('/api/me/email', ['email' => 'new@example.com', 'current_password' => 'anything'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.current_password.0', 'Set a password first.');
    Mail::assertNothingSent();
});

test('the code for a new address says what it is for', function () {
    $mail = new VerifyEmailCode('123456', 'Asha', isNewAddress: true);

    $mail->assertSeeInHtml('123456')->assertSeeInHtml('confirm this new email address')->assertDontSeeInHtml('finish setting up');
});

test('sign-up emails still say what they said', function () {
    $mail = new VerifyEmailCode('123456', 'Asha');

    $mail->assertHasSubject('Verify your email address - '.config('app.name'));
    $mail->assertSeeInHtml('123456')->assertSeeInHtml('Hi Asha')
        ->assertSeeInHtml('finish setting up your account')->assertSeeInHtml("didn't create an account", false);
});
