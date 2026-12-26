<?php

use App\Mcp\LedgerServer;
use App\Models\Account;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Passport needs a key pair; tests make their own instead of using real ones.
 */
function useTestPassportKeys(): void
{
    static $keys = null;

    if ($keys === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $private);
        $keys = ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
    }

    config(['passport.private_key' => $keys['private'], 'passport.public_key' => $keys['public']]);
}

/** Call an MCP tool as test()->user. */
function tool(string $tool, array $arguments = []): TestResponse
{
    return LedgerServer::actingAs(test()->user, 'api')->tool($tool, $arguments);
}

function balanceOf(Account $account): float
{
    return (float) Account::withoutGlobalScopes()->find($account->id)->balance;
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
        'AI app renewals' => RefreshToken::whereIn('access_token_id', Token::where('user_id', $user->id)->pluck('id'))->where('revoked', false)->count(),
    ];
}
