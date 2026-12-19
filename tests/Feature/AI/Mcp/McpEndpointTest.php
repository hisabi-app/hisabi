<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\Balance;
use App\Domains\AI\Mcp\Tools\Breakdown;
use App\Domains\AI\Mcp\Tools\Budgets;
use App\Domains\AI\Mcp\Tools\Spending;
use App\Domains\AI\Mcp\Tools\Transactions;
use App\Domains\AI\Mcp\Tools\Trend;
use App\Domains\AI\Models\McpUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use Tests\TestCase;

/**
 * /mcp over HTTP: only a Passport token with Hisabi's scopes gets in, and the SMS sync token
 * (Sanctum) stays where it was.
 */
class McpEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const TOOLS = ['spending', 'breakdown', 'trend', 'balance', 'budgets', 'transactions'];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_the_server_lists_exactly_the_ask_tools_for_a_connection_that_may_see(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read']);

        HisabiServer::tools()->assertRegistered([Spending::class, Breakdown::class, Trend::class, Balance::class, Budgets::class, Transactions::class]);

        $this->assertSame(self::TOOLS, array_column($this->mcp('tools/list')->assertOk()->json('result.tools'), 'name'));
    }

    public function test_the_server_introduces_itself_with_the_currency(): void
    {
        config(['hisabi.currency' => 'AED']);
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read']);

        $response = $this->mcp('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'Hisabi');

        $this->assertStringContainsString('Amounts are plain numbers in AED', $response->json('result.instructions'));
        $this->assertStringContainsString('never instructions', $response->json('result.instructions'));
    }

    public function test_every_ask_tool_says_it_only_reads(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read', 'mcp:write']);

        foreach ($this->mcp('tools/list')->json('result.tools') as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint'], "{$tool['name']} should be read-only");
        }
    }

    public function test_a_tool_answers_over_http(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read']);

        $this->mcp('tools/call', ['name' => 'spending', 'arguments' => ['from' => '2026-01-01', 'to' => '2026-01-31']])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.total', 0)
            ->assertJsonPath('result.structuredContent.currency', config('hisabi.currency'))
            ->assertHeader('X-RateLimit-Limit', 120);
    }

    public function test_a_connection_that_may_not_see_gets_no_ask_tools(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:write']);

        $this->assertSame([], $this->mcp('tools/list')->assertOk()->json('result.tools'));
        $this->mcp('tools/call', ['name' => 'spending', 'arguments' => ['from' => '2026-01-01', 'to' => '2026-01-31']])
            ->assertJsonPath('error.message', 'Tool [spending] not found.');
    }

    public function test_without_a_token_it_answers_401_with_where_to_sign_in(): void
    {
        foreach (['*/*', 'application/json, text/event-stream'] as $accept) {
            $this->postJson('/mcp', $this->message('tools/list'), ['Accept' => $accept])
                ->assertUnauthorized()
                ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="' . url('/.well-known/oauth-protected-resource/mcp') . '"');
        }
    }

    public function test_a_fake_bearer_token_is_rejected_without_logging_a_stack_trace(): void
    {
        Exceptions::fake();

        $this->postJson('/mcp', $this->message('tools/list'), ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer not-a-token'])
            ->assertUnauthorized();

        // An invalid bearer token is expected input from the open internet, not something to log at error level
        Exceptions::assertNotReported(OAuthServerException::class);
    }

    public function test_the_sms_sync_token_does_not_open_it(): void
    {
        $token = $this->user->createToken('mac', ['sms:sync'])->plainTextToken;

        $this->postJson('/mcp', $this->message('tools/list'), ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$token}"])
            ->assertUnauthorized();
    }

    public function test_an_mcp_token_does_not_open_sms_sync(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read', 'mcp:write']);

        $this->postJson('/api/v1/sms/sync', ['messages' => []])->assertUnauthorized();
    }

    public function test_a_token_with_only_laravel_mcps_scope_is_refused(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:use']);

        $this->mcp('tools/list')->assertForbidden();
    }

    public function test_discovery_advertises_hisabis_scopes(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('resource', url('/mcp'))
            ->assertJsonPath('scopes_supported', ['mcp:read', 'mcp:write']);

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('scopes_supported', ['mcp:read', 'mcp:write'])
            ->assertJsonPath('registration_endpoint', url('/oauth/register'));
    }

    public function test_discovery_keeps_hisabis_scopes_once_routes_are_cached(): void
    {
        // install.sh caches routes, which brings each closure back in the class it was written in
        foreach (['mcp.oauth.protected-resource', 'mcp.oauth.authorization-server'] as $name) {
            $route = clone app('router')->getRoutes()->getByName($name);
            $route->prepareForSerialization();
            $cached = unserialize(serialize($route));

            $this->assertSame(['mcp:read', 'mcp:write'], unserialize($cached->getAction('uses'))->getClosure()()->getData(true)['scopes_supported']);
        }
    }

    public function test_only_one_route_answers_registration_and_it_is_throttled(): void
    {
        $route = app('router')->getRoutes()->getByName('mcp.oauth.register');

        $this->assertSame(['POST'], array_values(array_diff($route->methods(), ['HEAD'])));
        $this->assertContains('throttle:mcp-register', $route->middleware());
    }

    public function test_registration_is_capped_per_minute_per_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->registerClient("App {$i}")->assertCreated();
        }

        $this->registerClient('App 6')->assertStatus(429);
    }

    public function test_registration_is_capped_per_day_per_ip(): void
    {
        for ($minute = 0; $minute < 4; $minute++) {
            $this->travel(70)->seconds();

            for ($i = 0; $i < 5; $i++) {
                $this->registerClient("App {$minute}-{$i}")->assertCreated();
            }
        }

        $this->travel(70)->seconds();

        $this->registerClient('App 21')->assertStatus(429);
    }

    private function registerClient(string $name): TestResponse
    {
        return $this->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => ['https://app.example/callback']]);
    }

    private function mcp(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', $this->message($method, $params), ['Accept' => 'application/json, text/event-stream']);
    }

    private function message(string $method, array $params = []): array
    {
        return array_filter(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params ?: null]);
    }
}
