<?php

namespace Tests\Feature\AI;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Tests\TestCase;

/**
 * Settings → AI apps: the apps connected over MCP, when each was last used, and revoking one.
 */
class AiAppsTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://app.example/callback';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
    }

    public function test_the_settings_page_gets_the_mcp_address(): void
    {
        $this->actingAs($this->owner)
            ->get('/settings')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Settings/Index')
                ->where('mcpUrl', url('/mcp')));
    }

    public function test_it_lists_the_connected_apps_with_what_each_may_do(): void
    {
        $claude = $this->makeApp('Claude', ['mcp:read', 'mcp:write']);
        $chatGpt = $this->makeApp('ChatGPT', ['mcp:read']);

        $apps = collect($this->actingAs($this->owner)->getJson('/api/v1/ai/apps')->assertOk()->json('data'))->keyBy('name');

        $this->assertEqualsCanonicalizing(['Claude', 'ChatGPT'], $apps->keys()->all());
        $this->assertSame(['id', 'name', 'access', 'connected_at', 'last_used_at'], array_keys($apps['Claude']));
        $this->assertSame($claude->id, $apps['Claude']['id']);
        $this->assertSame('write', $apps['Claude']['access']);
        $this->assertSame($chatGpt->id, $apps['ChatGPT']['id']);
        $this->assertSame('read', $apps['ChatGPT']['access']);
        $this->assertNull($apps['Claude']['last_used_at']);
    }

    public function test_an_app_may_change_when_any_of_its_live_tokens_may(): void
    {
        $client = $this->makeApp('Claude', ['mcp:read']);
        $this->token($client, ['mcp:read', 'mcp:write']);
        // A revoked token's scopes count for nothing
        $readOnly = $this->makeApp('ChatGPT', ['mcp:read']);
        $this->token($readOnly, ['mcp:read', 'mcp:write'], ['revoked' => true]);

        $apps = collect($this->actingAs($this->owner)->getJson('/api/v1/ai/apps')->json('data'))->keyBy('name');

        $this->assertCount(2, $apps);
        $this->assertSame('write', $apps['Claude']['access']);
        $this->assertSame('read', $apps['ChatGPT']['access']);
    }

    public function test_only_apps_that_can_still_reach_hisabi_are_listed(): void
    {
        // Still in: its access token ran out, but a refresh token renews it
        $this->makeApp('Renewable', ['mcp:read'], ['expires_at' => now()->subHour()]);

        $this->makeApp('Client revoked', ['mcp:read'])->forceFill(['revoked' => true])->save();
        $this->makeApp('Token revoked', ['mcp:read'], ['revoked' => true]);
        $this->makeApp('Expired, no refresh', ['mcp:read'], ['expires_at' => now()->subHour()], refresh: null);
        $this->makeApp('Expired, refresh revoked', ['mcp:read'], ['expires_at' => now()->subHour()], ['revoked' => true]);
        $this->makeApp('Expired, refresh expired', ['mcp:read'], ['expires_at' => now()->subHour()], ['expires_at' => now()->subMinute()]);
        $this->makeApp("Someone else's", ['mcp:read'], ['user_id' => User::factory()->create()->id]);
        $this->client('Registered, never approved');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/ai/apps')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Renewable');
    }

    public function test_last_used_is_noted_by_calls_to_mcp_at_most_every_five_minutes(): void
    {
        // Passport signs and checks tokens on the real clock, so the test's clock starts from it
        $start = $this->freezeSecond();
        $app = $this->connect('Claude');
        $this->assertNull($this->lastUsed());

        // The first call is noted, however soon after connecting
        $this->travel(30)->seconds();
        $this->callMcp($app['access_token'])->assertOk();
        $this->assertSame($start->copy()->addSeconds(30)->toIso8601String(), $this->lastUsed());

        // Calls in the next five minutes write nothing
        $this->travel(4)->minutes();
        $this->callMcp($app['access_token'])->assertOk();
        $this->assertSame($start->copy()->addSeconds(30)->toIso8601String(), $this->lastUsed());

        $this->travel(1)->minutes();
        $this->callMcp($app['access_token'])->assertOk();
        $this->assertSame($start->copy()->addSeconds(330)->toIso8601String(), $this->lastUsed());
    }

    public function test_last_used_carries_over_a_refreshed_token(): void
    {
        $start = $this->freezeSecond();
        $app = $this->connect('Claude');
        $this->travel(1)->minutes();
        $this->callMcp($app['access_token'])->assertOk();

        // Hours on, the app renews its token: refreshing counts as using it
        $this->travel(3)->hours();
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $app['client_id'], 'refresh_token' => $app['refresh_token']])->assertOk();

        $this->assertSame($start->copy()->addHours(3)->addMinute()->toIso8601String(), $this->lastUsed());
        $this->assertSame($start->toIso8601String(), $this->actingAs($this->owner)->getJson('/api/v1/ai/apps')->json('data.0.connected_at'));
    }

    public function test_revoking_cuts_the_app_off_at_once_and_for_good(): void
    {
        $app = $this->connect('Claude');
        $this->callMcp($app['access_token'])->assertOk();

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/ai/apps/{$app['client_id']}")
            ->assertOk()
            ->assertExactJson(['app' => ['id' => $app['client_id'], 'name' => 'Claude']]);

        $this->assertTrue(Passport::client()->find($app['client_id'])->revoked);
        $this->assertSame(0, Token::where('revoked', false)->count());
        $this->assertSame(0, RefreshToken::where('revoked', false)->count());

        // Its next call, a refresh, and the list all see it gone
        $this->callMcp($app['access_token'])->assertUnauthorized();
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $app['client_id'], 'refresh_token' => $app['refresh_token']])
            ->assertStatus(401);
        $this->actingAs($this->owner)->getJson('/api/v1/ai/apps')->assertJsonCount(0, 'data');
    }

    public function test_a_revoked_access_token_alone_is_refused(): void
    {
        // Passport checks the token row itself, not only the client
        $app = $this->connect('Claude');
        Token::query()->update(['revoked' => true]);

        $this->callMcp($app['access_token'])->assertUnauthorized();
    }

    public function test_a_revoked_client_alone_is_refused(): void
    {
        $app = $this->connect('Claude');
        Passport::client()->newQuery()->whereKey($app['client_id'])->update(['revoked' => true]);

        $this->callMcp($app['access_token'])->assertUnauthorized();
    }

    public function test_revoking_leaves_other_apps_connected(): void
    {
        $claude = $this->makeApp('Claude', ['mcp:read', 'mcp:write']);
        $chatGpt = $this->makeApp('ChatGPT', ['mcp:read']);

        $this->actingAs($this->owner)->deleteJson("/api/v1/ai/apps/{$claude->id}")->assertOk();

        $this->assertFalse($chatGpt->fresh()->revoked);
        $this->actingAs($this->owner)
            ->getJson('/api/v1/ai/apps')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'ChatGPT');
    }

    public function test_revoking_an_app_that_isnt_connected_is_a_404(): void
    {
        $this->actingAs($this->owner);

        $this->deleteJson('/api/v1/ai/apps/' . Str::uuid())->assertNotFound()->assertJsonPath('message', 'That app isn’t connected.');
        $this->deleteJson('/api/v1/ai/apps/not-a-client')->assertNotFound();

        // Registered but never approved, or approved by someone else
        $this->deleteJson("/api/v1/ai/apps/{$this->client('Never approved')->id}")->assertNotFound();
        $other = $this->makeApp('Theirs', ['mcp:read'], ['user_id' => User::factory()->create()->id]);
        $this->deleteJson("/api/v1/ai/apps/{$other->id}")->assertNotFound();
        $this->assertFalse($other->fresh()->revoked);

        // Already revoked
        $claude = $this->makeApp('Claude', ['mcp:read']);
        $this->deleteJson("/api/v1/ai/apps/{$claude->id}")->assertOk();
        $this->deleteJson("/api/v1/ai/apps/{$claude->id}")->assertNotFound();
    }

    public function test_every_endpoint_needs_the_web_login(): void
    {
        $group = (string) Str::uuid();
        $requests = [
            ['GET', '/api/v1/ai/apps'],
            ['DELETE', '/api/v1/ai/apps/' . Str::uuid()],
            ['GET', '/api/v1/ai/changes'],
            ['POST', "/api/v1/ai/changes/{$group}/undo"],
        ];

        foreach ($requests as [$method, $uri]) {
            $this->json($method, $uri)->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
        }

        // An AI app's own token doesn't open them either
        $token = $this->connect('Claude')['access_token'];
        $this->forgetSignIns();

        foreach ($requests as [$method, $uri]) {
            $this->json($method, $uri, [], ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
        }
    }

    // A client with a live token (and refresh token) for the owner, made straight in the database
    private function makeApp(string $name, array $scopes, array $token = [], ?array $refresh = []): Client
    {
        $client = $this->client($name);
        $this->token($client, $scopes, $token, $refresh);

        return $client;
    }

    private function client(string $name): Client
    {
        return app(ClientRepository::class)->createAuthorizationCodeGrantClient($name, [self::REDIRECT], false);
    }

    private function token(Client $client, array $scopes, array $attributes = [], ?array $refresh = []): Token
    {
        $token = Passport::token()->forceFill([
            'id' => Str::random(80),
            'user_id' => $this->owner->id,
            'client_id' => $client->id,
            'scopes' => $scopes,
            'revoked' => false,
            'expires_at' => now()->addDay(),
            ...$attributes,
        ]);
        $token->save();

        if ($refresh !== null) {
            Passport::refreshToken()->forceFill([
                'id' => Str::random(80),
                'access_token_id' => $token->id,
                'revoked' => false,
                'expires_at' => now()->addYear(),
                ...$refresh,
            ])->save();
        }

        return $token;
    }

    private function lastUsed(): ?string
    {
        return $this->actingAs($this->owner)->getJson('/api/v1/ai/apps')->assertJsonCount(1, 'data')->json('data.0.last_used_at');
    }

    /**
     * Registers, approves and exchanges the code, as an AI app would.
     *
     * @return array{client_id: string, access_token: string, refresh_token: string}
     */
    private function connect(string $name, array $choice = ['mcp:read', 'mcp:write']): array
    {
        $clientId = $this->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => [self::REDIRECT]])
            ->assertCreated()
            ->json('client_id');
        $verifier = Str::random(64);

        $this->actingAs($this->owner)->get(route('passport.authorizations.authorize', [
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'scope' => 'mcp:read mcp:write',
            'state' => 'state-1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]))->assertOk();

        $location = $this->post(route('passport.authorizations.approve'), ['auth_token' => session('authToken'), 'scopes' => $choice])
            ->assertRedirect()
            ->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        $tokens = ['client_id' => $clientId] + $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ])->assertOk()->json();

        $this->forgetSignIns();

        return $tokens;
    }

    private function callMcp(string $accessToken): TestResponse
    {
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => "Bearer {$accessToken}",
        ]);

        $this->forgetSignIns();

        return $response;
    }

    /**
     * Every request in a test runs in one app, so a guard keeps the user it found (the token's, or
     * actingAs()'s), auth:api stays the default guard, and Passport's once() keeps the clients it looked up:
     * start the next request afresh, as a real one (a new PHP process) would.
     */
    private function forgetSignIns(): void
    {
        $this->app['auth']->forgetGuards();
        config(['auth.defaults.guard' => 'web']);
        Once::flush();
    }
}
