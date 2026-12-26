<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.google.client_id' => 'google-client']);
});

/** Log in to the app with Google, as the owner of this email address. */
function loginWithGoogle(string $email, string $sub = 'google-id')
{
    Http::fake(['oauth2.googleapis.com/*' => Http::response([
        'sub' => $sub, 'email' => $email, 'name' => 'Google Name', 'aud' => 'google-client',
        'iss' => 'https://accounts.google.com', 'email_verified' => 'true',
    ])]);
    app('auth')->forgetGuards();

    return test()->postJson('/api/auth/google', ['id_token' => 'x']);
}

/** Give the user an app token, a browser session and a connected AI app. Returns the app token. */
function giveLogins(User $user): string
{
    DB::table('sessions')->insert([
        'id' => Str::random(40), 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp,
    ]);

    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('AI app', ['https://claude.ai/callback'], confidential: false);
    $token = Token::forceCreate([
        'id' => Str::random(80), 'user_id' => $user->id, 'client_id' => $client->id,
        'scopes' => ['mcp:use'], 'revoked' => false, 'expires_at' => now()->addHour(),
    ]);
    RefreshToken::forceCreate([
        'id' => Str::random(80), 'access_token_id' => $token->id, 'revoked' => false, 'expires_at' => now()->addMonth(),
    ]);

    return $user->createToken('old')->plainTextToken;
}

/** How many logins of each kind still work. */
function openLogins(User $user): array
{
    return [
        'app tokens' => $user->tokens()->where('name', 'old')->count(),
        'sessions' => DB::table('sessions')->where('user_id', $user->id)->count(),
        'AI apps' => Token::where('user_id', $user->id)->where('revoked', false)->count(),
        'AI app renewals' => RefreshToken::where('revoked', false)->count(),
    ];
}

test('a new user is logged in at the first Google sign-up', function () {
    $response = loginWithGoogle('new@example.com')
        ->assertOk()
        ->assertJsonPath('user.email', 'new@example.com')
        ->assertJsonPath('user.is_active', true);

    app('auth')->forgetGuards();
    $this->withToken($response->json('token'))->getJson('/api/me')->assertOk();

    $user = User::sole();
    expect($user->password)->toBeNull()
        ->and($user->google_id)->toBe('google-id')
        ->and($user->email_verified_at)->not->toBeNull();
});

test('a password set by someone who never verified the email stops working after the owner uses Google', function () {
    $user = User::factory()->unverified()->create();
    $oldToken = giveLogins($user);

    $newToken = loginWithGoogle($user->email)->assertOk()->json('token');

    expect($user->fresh())
        ->password->toBeNull()
        ->remember_token->toBeNull()
        ->google_id->toBe('google-id')
        ->email_verified_at->not->toBeNull();
    expect(openLogins($user))->toBe(['app tokens' => 0, 'sessions' => 0, 'AI apps' => 0, 'AI app renewals' => 0]);

    // The stranger is out: in the app, on the login page for AI apps, and with an old token.
    app('auth')->forgetGuards();
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertUnprocessable();
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
    $this->assertGuest('web');
    $this->withToken($oldToken)->getJson('/api/me')->assertUnauthorized();

    // The owner is in.
    app('auth')->forgetGuards();
    $this->withToken($newToken)->getJson('/api/me')->assertOk()->assertJsonPath('user.email', $user->email);
});

test('only the account being linked is logged out', function () {
    $other = User::factory()->create();
    giveLogins($other);
    $user = User::factory()->unverified()->create();

    loginWithGoogle($user->email)->assertOk();

    expect(openLogins($other))->toBe(['app tokens' => 1, 'sessions' => 1, 'AI apps' => 1, 'AI app renewals' => 1])
        ->and($other->fresh()->password)->not->toBeNull();
});

test('a verified user keeps the password and stays logged in after using Google', function () {
    $user = User::factory()->create();
    $oldToken = giveLogins($user);

    // The first time links the account, the second finds it by its Google id.
    foreach (range(1, 2) as $ignored) {
        loginWithGoogle($user->email)->assertOk();

        expect(openLogins($user))->toBe(['app tokens' => 1, 'sessions' => 1, 'AI apps' => 1, 'AI app renewals' => 1]);
        app('auth')->forgetGuards();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        app('auth')->forgetGuards();
        $this->withToken($oldToken)->getJson('/api/me')->assertOk();
    }

    expect($user->fresh()->google_id)->toBe('google-id')
        ->and(User::count())->toBe(1);
});

test('a deactivated user still cannot log in with Google', function (array $state) {
    $user = User::factory()->create(['is_active' => false] + $state);

    loginWithGoogle($user->email)
        ->assertForbidden()
        ->assertJsonPath('message', 'Your account has been deactivated. Please contact support.')
        ->assertJsonMissingPath('token');
})->with([
    'linked before' => [['google_id' => 'google-id', 'password' => null]],
    'never verified' => [['email_verified_at' => null]],
]);
