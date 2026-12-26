<?php

use App\Models\Account;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\Token;

uses(RefreshDatabase::class);

const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

beforeEach(function () {
    useTestPassportKeys();
    $this->user = User::factory()->create();
    $this->verifier = Str::random(64);
});

function registerClient(string $redirect = CLAUDE_CALLBACK)
{
    return test()->postJson('/oauth/register', [
        'client_name' => 'Claude', 'redirect_uris' => [$redirect],
        'grant_types' => ['authorization_code', 'refresh_token'], 'token_endpoint_auth_method' => 'none',
    ]);
}

function authorizeUrl(string $clientId, array $overrides = []): string
{
    return '/oauth/authorize?'.http_build_query($overrides + [
        'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => CLAUDE_CALLBACK,
        'scope' => 'mcp:use', 'state' => 'the-state', 'resource' => url('/mcp'),
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', test()->verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]);
}

/** Log in on the backend page, approve, and return the authorization code. */
function approveAndGetCode(string $clientId): string
{
    test()->get(authorizeUrl($clientId))->assertRedirect(route('login'));
    $back = test()->post('/login', ['email' => test()->user->email, 'password' => 'password'])->assertRedirect()->headers->get('Location');
    expect($back)->toStartWith(url('/oauth/authorize').'?')->toContain($clientId);

    $page = test()->get(authorizeUrl($clientId))->assertOk()->assertSee('Claude')->assertSee(test()->user->email);
    preg_match('/name="auth_token" value="([^"]+)"/', $page->getContent(), $match);

    $location = test()->post('/oauth/authorize', ['auth_token' => $match[1], 'client_id' => $clientId, 'state' => ''])
        ->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith(CLAUDE_CALLBACK.'?');
    parse_str(parse_url($location, PHP_URL_QUERY), $query);
    expect($query['state'])->toBe('the-state');

    return $query['code'];
}

function tokenRequest(array $body)
{
    app('auth')->forgetGuards();

    return test()->post('/oauth/token', $body, ['Accept' => 'application/json']);
}

function exchange(string $clientId, string $code, ?string $verifier = null)
{
    return tokenRequest([
        'grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => CLAUDE_CALLBACK,
        'code' => $code, 'code_verifier' => $verifier ?? test()->verifier,
    ]);
}

function callMcp(?string $token, string $method = 'tools/list', array $params = [])
{
    app('auth')->forgetGuards();

    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], array_filter([
        'Authorization' => $token ? "Bearer {$token}" : null, 'Accept' => 'application/json, text/event-stream',
    ]));
}

test('an unauthenticated call points Claude to the login details', function () {
    callMcp(null)->assertUnauthorized()->assertHeader(
        'WWW-Authenticate',
        'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"',
    );

    // Also when a client forgets to ask for JSON: never a redirect to the login page.
    $this->post('/mcp')->assertUnauthorized();
});

test('discovery describes the server, PKCE and registration', function () {
    $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJson([
        'resource' => url('/mcp'), 'authorization_servers' => [url('/')], 'scopes_supported' => ['mcp:use'],
    ]);
    $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJson([
        'issuer' => url('/'),
        'authorization_endpoint' => url('/oauth/authorize'),
        'token_endpoint' => url('/oauth/token'),
        'registration_endpoint' => url('/oauth/register'),
        'code_challenge_methods_supported' => ['S256'],
    ]);
});

test('Claude can connect, use the tools and refresh its token', function () {
    $clientId = registerClient()->assertCreated()->assertJsonPath('token_endpoint_auth_method', 'none')->json('client_id');

    $tokens = exchange($clientId, approveAndGetCode($clientId))->assertOk()->json();
    expect($tokens['expires_in'])->toBeLessThanOrEqual(3600)->toBeGreaterThan(3500);
    callMcp($tokens['access_token'])->assertOk()->assertJsonPath('result.tools.0.name', 'list_accounts');

    $fresh = tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId])
        ->assertOk()->json();
    callMcp($fresh['access_token'])->assertOk();

    // Rotation: the old pair stops working.
    callMcp($tokens['access_token'])->assertUnauthorized();
    tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
});

test('a connected user reaches only their own data', function () {
    Account::create(['user_id' => $this->user->id, 'name' => 'My bank', 'type' => 'asset', 'subtype' => 'bank_account']);
    Account::create(['user_id' => User::factory()->create()->id, 'name' => 'Their bank', 'type' => 'asset', 'subtype' => 'bank_account']);
    $clientId = registerClient()->json('client_id');
    $token = exchange($clientId, approveAndGetCode($clientId))->json('access_token');

    $text = callMcp($token, 'tools/call', ['name' => 'list_accounts', 'arguments' => (object) []])->assertOk()->json('result.content.0.text');

    expect($text)->toContain('My bank')->not->toContain('Their bank');
});

test('app tokens do not open the MCP server and MCP tokens do not open the app API', function () {
    callMcp($this->user->createToken('app')->plainTextToken)->assertUnauthorized();

    $clientId = registerClient()->json('client_id');
    $token = exchange($clientId, approveAndGetCode($clientId))->json('access_token');
    app('auth')->forgetGuards();
    $this->flushSession();
    $this->getJson('/api/accounts', ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
});

test('the user can cancel or switch to another account on the approval page', function () {
    $clientId = registerClient()->json('client_id');
    $this->actingAs($this->user, 'web');
    $approval = url(authorizeUrl($clientId));
    preg_match('/name="auth_token" value="([^"]+)"/', $this->get($approval)->assertOk()->getContent(), $match);

    $this->post('/logout', [], ['Referer' => $approval])->assertRedirect(route('login'));
    $this->assertGuest('web');
    $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])->assertRedirect($approval);

    preg_match('/name="auth_token" value="([^"]+)"/', $this->get($approval)->getContent(), $match);
    $back = $this->delete('/oauth/authorize', ['auth_token' => $match[1]])->assertRedirect()->headers->get('Location');
    expect($back)->toStartWith(CLAUDE_CALLBACK)->toContain('error=access_denied');
    expect(Token::count())->toBe(0);
});

test('only known apps can register', function (string $redirect, bool $allowed) {
    registerClient($redirect)->assertStatus($allowed ? 201 : 400);
})->with([
    'Claude' => [CLAUDE_CALLBACK, true],
    'Claude Code' => ['http://localhost:3118/callback', true],
    'Claude Code by address' => ['http://127.0.0.1:3118/callback', true],
    'look-alike host' => ['https://claude.ai.evil.com/api/mcp/auth_callback', false],
    'unknown host' => ['https://evil.com/callback', false],
    'remote plain http' => ['http://claude.ai/api/mcp/auth_callback', false],
]);

test('PKCE is required and checked', function () {
    $clientId = registerClient()->json('client_id');
    exchange($clientId, approveAndGetCode($clientId), Str::random(64))->assertStatus(400);

    $this->get(authorizeUrl($clientId, ['code_challenge' => null, 'code_challenge_method' => null]))->assertStatus(400);
});

test('the login page only lets active, verified users in and never signs anyone up', function () {
    $this->get('/login')->assertOk()->assertSee('Ledger Book')->assertDontSee('Sign up')->assertHeader('X-Frame-Options', 'DENY');

    $this->post('/login', ['email' => $this->user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
    foreach ([['is_active' => false], ['email_verified_at' => null], ['password' => null]] as $state) {
        $blocked = User::factory()->create($state);
        $this->post('/login', ['email' => $blocked->email, 'password' => 'password'])->assertSessionHasErrors('email');
    }
    $this->assertGuest('web');

    $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])->assertRedirect(route('login'));
    $this->assertAuthenticatedAs($this->user, 'web');
    $this->post('/logout')->assertRedirect(route('login'));
    $this->assertGuest('web');
});

test('the login page is rate limited', function () {
    foreach (range(1, 5) as $ignored) {
        $this->post('/login', ['email' => $this->user->email, 'password' => 'wrong'])->assertRedirect();
    }
    $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])->assertTooManyRequests();
});

test('a Google user can log in on the login page, but only with an existing account', function () {
    config(['services.google.client_id' => 'google-client']);
    $profile = fn (string $sub, string $email) => Http::response([
        'sub' => $sub, 'email' => $email, 'aud' => 'google-client', 'iss' => 'https://accounts.google.com', 'email_verified' => 'true',
    ]);
    Http::fakeSequence()->pushResponse($profile('sub-1', 'stranger@example.com'))->pushResponse($profile('sub-2', $this->user->email));

    $this->get('/login')->assertSee('accounts.google.com/gsi/client');
    $this->post('/login/google', ['id_token' => 'x'])->assertSessionHasErrors('email');
    expect(User::where('email', 'stranger@example.com')->exists())->toBeFalse();
    $this->assertGuest('web');

    $this->post('/login/google', ['id_token' => 'x'])->assertRedirect(route('login'));
    $this->assertAuthenticatedAs($this->user, 'web');
});

test('a deactivated user loses access at once', function () {
    $clientId = registerClient()->json('client_id');
    $token = exchange($clientId, approveAndGetCode($clientId))->json('access_token');
    $this->user->update(['is_active' => false]);

    callMcp($token)->assertForbidden();
    expect(Token::count())->toBe(1);
});
