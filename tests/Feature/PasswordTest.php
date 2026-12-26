<?php

use App\Mail\AccountMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\AuthCode;

uses(RefreshDatabase::class);

const ALL_OPEN = ['app tokens' => 1, 'sessions' => 1, 'AI apps' => 1, 'AI app renewals' => 1];
const ALL_CLOSED = ['app tokens' => 0, 'sessions' => 0, 'AI apps' => 0, 'AI app renewals' => 0];
const FORGOT_ANSWER = 'If an account uses this email, we have sent a link to reset the password. It works for 60 minutes.';

beforeEach(function () {
    Mail::fake();
    config(['app.frontend_url' => 'https://app.test']);
    $this->user = User::factory()->create(['email' => 'user@example.com']);
});

/** Ask for a reset link and return the token in it. */
function resetToken(string $email = 'user@example.com'): string
{
    test()->postJson('/api/forgot-password', ['email' => $email])->assertOk();
    $url = null;
    Mail::assertSent(AccountMessage::class, function (AccountMessage $mail) use ($email, &$url) {
        $url = $mail->hasTo($email) && $mail->url ? $mail->url : $url;

        return $url !== null;
    });
    // Behind a #, so the token never reaches a server log.
    expect($url)->toStartWith('https://app.test/reset-password#');
    parse_str(parse_url($url, PHP_URL_FRAGMENT), $link);
    expect($link['email'])->toBe($email);

    return $link['token'];
}

function resetPassword(string $token, string $password = 'Brandnew1', string $email = 'user@example.com')
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/reset-password', [
        'email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password,
    ]);
}

function changePassword(string $token, array $body = [])
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->putJson('/api/me/password', $body + [
        'current_password' => 'password', 'password' => 'Brandnew1', 'password_confirmation' => 'Brandnew1',
    ]);
}

function canLogIn(string $password, string $email = 'user@example.com'): bool
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/login', ['email' => $email, 'password' => $password])->status() === 200;
}

function assertNoticeSent(string $email = 'user@example.com'): void
{
    Mail::assertSent(AccountMessage::class, fn (AccountMessage $mail) => $mail->hasTo($email) && $mail->heading === 'Your password was changed');
}

test('changing the password keeps this login and ends all others', function () {
    $other = User::factory()->create();
    giveLogins($other);
    $oldToken = giveLogins($this->user);
    $here = $this->user->createToken('this device')->plainTextToken;

    changePassword($here)->assertOk();

    expect(openLogins($this->user))->toBe(ALL_CLOSED);
    $this->getJson('/api/me')->assertOk();
    app('auth')->forgetGuards();
    $this->withToken($oldToken)->getJson('/api/me')->assertUnauthorized();
    expect(canLogIn('password'))->toBeFalse()
        ->and(canLogIn('Brandnew1'))->toBeTrue()
        ->and(openLogins($other))->toBe(ALL_OPEN);
    assertNoticeSent();
});

test('an AI app that is just being connected is stopped too', function () {
    $code = AuthCode::forceCreate([
        'id' => 'code', 'user_id' => $this->user->id, 'client_id' => 'any', 'revoked' => false, 'expires_at' => now()->addMinutes(10),
    ]);

    changePassword($this->user->createToken('this device')->plainTextToken)->assertOk();

    expect($code->fresh()->revoked)->toBeTrue();
});

test('a broken mail server does not break a password change', function () {
    Mail::swap(new class
    {
        public function __call($method, $arguments)
        {
            throw new RuntimeException('Mail server is down');
        }
    });

    changePassword($this->user->createToken('this device')->plainTextToken)->assertOk();

    expect(canLogIn('Brandnew1'))->toBeTrue();
});

test('the reset email has a working button', function () {
    $this->user->forceFill(['email' => 'a+b@example.com', 'name' => '<b>Asha</b>']);

    $mail = AccountMessage::resetLink($this->user, 'abc');

    expect($mail->url)->toBe('https://app.test/reset-password#token=abc&email=a%2Bb%40example.com');
    $mail->assertHasSubject('Set a new password - '.config('app.name'));
    $mail->assertSeeInHtml('href="'.e($mail->url).'"', false)->assertSeeInHtml('60 minutes')->assertDontSeeInHtml('<b>Asha</b>', false);
});

test('a wrong password change is refused and nobody is logged out', function (array $body, string $field) {
    $here = giveLogins($this->user);

    changePassword($here, $body)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(openLogins($this->user))->toBe(ALL_OPEN)->and(canLogIn('password'))->toBeTrue();
    Mail::assertNothingSent();
})->with([
    'wrong current password' => [['current_password' => 'wrong'], 'current_password'],
    'no current password' => [['current_password' => ''], 'current_password'],
    'not repeated correctly' => [['password_confirmation' => 'Other123'], 'password'],
    'too short' => [['password' => 'Ab1', 'password_confirmation' => 'Ab1'], 'password'],
    'same as before' => [['password' => 'password', 'password_confirmation' => 'password'], 'password'],
]);

test('changing the password cancels a reset link that was already sent', function () {
    $token = resetToken();
    changePassword($this->user->createToken('this device')->plainTextToken)->assertOk();

    resetPassword($token, 'Stranger1')->assertUnprocessable();

    expect(canLogIn('Brandnew1'))->toBeTrue();
});

test('guessing the current password is limited', function () {
    $here = $this->user->createToken('this device')->plainTextToken;
    foreach (range(1, 5) as $ignored) {
        changePassword($here, ['current_password' => 'wrong'])->assertUnprocessable();
    }

    changePassword($here)->assertTooManyRequests();
    // The email form asks for the same password, so it shares the limit.
    $this->postJson('/api/me/email', ['email' => 'new@example.com', 'current_password' => 'password'])->assertTooManyRequests();
});

test('forgot password answers the same for every email', function () {
    User::factory()->create(['email' => 'off@example.com', 'is_active' => false]);

    foreach (['nobody@example.com', 'off@example.com'] as $email) {
        $this->postJson('/api/forgot-password', ['email' => $email])->assertOk()->assertExactJson(['message' => FORGOT_ANSWER]);
    }
    Mail::assertNothingSent();

    $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])->assertOk()->assertExactJson(['message' => FORGOT_ANSWER]);
    Mail::assertSent(AccountMessage::class, 1);

    // Asking again within a minute sends nothing more, and says nothing about it.
    $this->postJson('/api/forgot-password', ['email' => 'user@example.com'])->assertOk()->assertExactJson(['message' => FORGOT_ANSWER]);
    Mail::assertSent(AccountMessage::class, 1);

    $this->postJson('/api/forgot-password', ['email' => 'not an email'])->assertUnprocessable();
});

test('the reset link sets a new password once and ends every login', function () {
    giveLogins($this->user);
    $token = resetToken();
    expect(DB::table('password_reset_tokens')->value('token'))->not->toBe($token);

    resetPassword($token)->assertOk()->assertJsonMissingPath('token');

    expect(openLogins($this->user))->toBe(ALL_CLOSED)
        ->and(canLogIn('password'))->toBeFalse()
        ->and(canLogIn('Brandnew1'))->toBeTrue();
    assertNoticeSent();

    resetPassword($token, 'Another12')->assertUnprocessable()->assertJsonValidationErrors('token');
    expect(canLogIn('Brandnew1'))->toBeTrue();
});

test('a wrong, old or borrowed reset link does not work', function () {
    giveLogins($this->user);
    User::factory()->create(['email' => 'victim@example.com']);
    $token = resetToken();

    resetPassword('wrong-token')->assertUnprocessable()->assertJsonValidationErrors('token');
    resetPassword($token, email: 'victim@example.com')->assertUnprocessable()->assertJsonValidationErrors('token');
    resetPassword($token, email: 'nobody@example.com')->assertUnprocessable()->assertJsonValidationErrors('token');
    resetPassword($token, 'short')->assertUnprocessable()->assertJsonValidationErrors('password');

    $this->travel(61)->minutes();
    resetPassword($token)->assertUnprocessable()->assertJsonValidationErrors('token');

    expect(openLogins($this->user))->toBe(ALL_OPEN)->and(canLogIn('password'))->toBeTrue();
});

test('a deactivated user cannot use a reset link', function () {
    $token = resetToken();
    $this->user->update(['is_active' => false]);

    resetPassword($token)->assertUnprocessable()->assertJsonValidationErrors('token');
});

test('a reset link proves the email of an account that was never verified', function () {
    $this->user->forceFill(['email_verified_at' => null])->save();

    resetPassword(resetToken())->assertOk();

    expect($this->user->fresh()->email_verified_at)->not->toBeNull()
        ->and(canLogIn('password'))->toBeFalse()
        ->and(canLogIn('Brandnew1'))->toBeTrue();
});

test('a Google user without a password sets one through the emailed link', function () {
    $this->user->forceFill(['password' => null, 'google_id' => 'google-id'])->save();
    $here = $this->user->createToken('this device')->plainTextToken;

    // A login alone is not enough: someone could be using a stolen one.
    changePassword($here, ['current_password' => 'anything'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.current_password.0', 'You have no password yet. Use the link we email you to set one.');

    resetPassword(resetToken())->assertOk();
    expect(canLogIn('Brandnew1'))->toBeTrue();

    // Google keeps working next to it.
    config(['services.google.client_id' => 'google-client']);
    Http::fake(['oauth2.googleapis.com/*' => Http::response([
        'sub' => 'google-id', 'email' => 'user@example.com', 'aud' => 'google-client', 'iss' => 'accounts.google.com', 'email_verified' => 'true',
    ])]);
    app('auth')->forgetGuards();
    $this->postJson('/api/auth/google', ['id_token' => 'x'])->assertOk()->assertJsonPath('user.has_password', true);
    expect(canLogIn('Brandnew1'))->toBeTrue();
});

test('reset endpoints are limited', function (string $path) {
    foreach (range(1, 5) as $ignored) {
        expect($this->postJson("/api/{$path}", ['email' => 'user@example.com'])->status())->not->toBe(429);
    }

    $this->postJson("/api/{$path}", ['email' => 'user@example.com'])->assertTooManyRequests();
})->with(['forgot-password', 'reset-password']);
