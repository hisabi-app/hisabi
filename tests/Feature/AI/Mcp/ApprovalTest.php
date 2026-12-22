<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Services\ChangeLog;
use App\Domains\Brand\Models\Brand;
use App\Http\Controllers\OAuth\ApproveAuthorizationController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\Token;
use Tests\TestCase;

/**
 * Connecting an AI app: it registers itself, the owner signs in and approves on Hisabi's screen,
 * choosing "See and change" or "See only", and the token gets what was chosen and no more.
 */
class ApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://app.example/callback';

    private User $owner;
    private string $clientId;
    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['email' => 'owner@example.com']);
        $this->clientId = $this->postJson('/oauth/register', ['client_name' => 'Corner Shop Assistant', 'redirect_uris' => [self::REDIRECT]])
            ->assertCreated()
            ->json('client_id');
        $this->verifier = Str::random(64);
    }

    public function test_what_the_screen_offers(): void
    {
        $both = ['mcp:read', 'mcp:write'];

        $this->assertSame(['mcp:read'], ApproveAuthorizationController::offered(['mcp:read']));
        $this->assertSame($both, ApproveAuthorizationController::offered($both));
        // Changing comes with seeing
        $this->assertSame($both, ApproveAuthorizationController::offered(['mcp:write']));
        // laravel/mcp's own scope, or none at all, names neither
        $this->assertSame($both, ApproveAuthorizationController::offered(['mcp:use']));
        $this->assertSame($both, ApproveAuthorizationController::offered([]));
    }

    public function test_the_screen_names_the_app_and_where_it_returns_to(): void
    {
        $this->actingAs($this->owner)
            ->get($this->authorizeUrl('mcp:read mcp:write'))
            ->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('OAuth/Authorize')
                ->where('client.name', 'Corner Shop Assistant')
                ->where('client.host', 'app.example')
                ->where('offered', ['mcp:read', 'mcp:write'])
                ->where('approveUrl', route('passport.authorizations.approve'))
                ->where('denyUrl', route('passport.authorizations.deny'))
                ->has('authToken')
                ->has('csrfToken'));
    }

    public function test_the_screen_names_the_address_this_approval_returns_to_not_the_first_registered(): void
    {
        $this->clientId = $this->postJson('/oauth/register', [
            'client_name' => 'Corner Shop Assistant',
            'redirect_uris' => [self::REDIRECT, 'https://elsewhere.example/callback'],
        ])->json('client_id');

        $this->actingAs($this->owner)
            ->get($this->authorizeUrl('mcp:read', 'https://elsewhere.example/callback'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('client.host', 'elsewhere.example'));
    }

    public function test_see_only_gives_a_token_that_can_only_see(): void
    {
        $token = $this->connect('mcp:read mcp:write', ['mcp:read'])['access_token'];

        $this->assertSame(['mcp:read'], Token::sole()->scopes);

        // The token works on /mcp, and nowhere Sanctum guards
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$token}"])
            ->assertOk()
            ->assertJsonPath('result.tools.*.name', [
                'overview', 'spending', 'breakdown', 'trend', 'balance', 'budgets', 'transactions', 'find_transactions',
                'list_brands', 'list_categories', 'list_accounts', 'list_changes', 'list_sms',
            ]);
        $this->postJson('/api/v1/sms/sync', ['messages' => []], ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    }

    public function test_refreshing_keeps_what_was_chosen_and_never_adds_to_it(): void
    {
        $refreshToken = $this->connect('mcp:read mcp:write', ['mcp:read'])['refresh_token'];
        $refresh = fn (array $extra = []) => $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $this->clientId,
            'refresh_token' => $refreshToken,
            ...$extra,
        ]);

        $refresh(['scope' => 'mcp:read mcp:write'])->assertStatus(400)->assertJsonPath('error', 'invalid_scope');

        $refresh()->assertOk();
        $this->assertSame([['mcp:read'], ['mcp:read']], Token::query()->orderBy('created_at')->pluck('scopes')->all());
    }

    public function test_see_and_change_gives_both(): void
    {
        $this->connect('mcp:read mcp:write', ['mcp:read', 'mcp:write']);

        $this->assertSame(['mcp:read', 'mcp:write'], Token::sole()->scopes);
    }

    public function test_a_change_made_with_the_token_is_logged_under_the_apps_name(): void
    {
        $token = $this->connect('mcp:read mcp:write', ['mcp:read', 'mcp:write'])['access_token'];
        Brand::factory()->create(['name' => 'Corner Shop']);

        $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'add_transaction', 'arguments' => ['amount' => 45, 'brand' => 'Corner Shop', 'date' => '2020-01-01']],
        ], ['Accept' => 'application/json, text/event-stream', 'Authorization' => "Bearer {$token}"])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.change.summary', 'Added 45.00 at Corner Shop');

        $change = app(ChangeLog::class)->latest(1)->sole();
        $this->assertSame('Added 45.00 at Corner Shop', $change->description);
        $this->assertSame('Corner Shop Assistant', $change->getProperty('app'));
    }

    public function test_an_app_asking_only_for_mcp_use_is_offered_both(): void
    {
        $this->connect('mcp:use', ['mcp:read', 'mcp:write']);

        $this->assertSame(['mcp:read', 'mcp:write'], Token::sole()->scopes);
    }

    public function test_a_tampered_form_gets_no_more_than_the_app_asked_for(): void
    {
        $this->connect('mcp:read', ['mcp:read', 'mcp:write']);

        $this->assertSame(['mcp:read'], Token::sole()->scopes);
    }

    public function test_choosing_nothing_is_a_no(): void
    {
        $this->actingAs($this->owner)->get($this->authorizeUrl('mcp:read mcp:write'))->assertOk();

        $location = $this->post(route('passport.authorizations.approve'), ['auth_token' => session('authToken')])
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringStartsWith(self::REDIRECT . '?', $location);
        $this->assertStringContainsString('error=access_denied', $location);
        $this->assertSame(0, Token::count());
    }

    public function test_cancel_is_a_no(): void
    {
        $this->actingAs($this->owner)->get($this->authorizeUrl('mcp:read mcp:write'))->assertOk();

        $location = $this->delete(route('passport.authorizations.deny'), ['auth_token' => session('authToken')])
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringContainsString('error=access_denied', $location);
    }

    public function test_signing_in_on_the_way_loads_the_screen_in_full(): void
    {
        $authorize = $this->authorizeUrl('mcp:read mcp:write');

        // A guest goes to sign in first, and comes back to approve
        $this->get($authorize)->assertRedirect(route('login'));

        // Inertia signs in over XHR, which can't follow the approval on to the app, so the page loads in full
        $location = $this->post('/login', ['email' => 'owner@example.com', 'password' => 'password'], ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->headers->get('X-Inertia-Location');

        $this->assertStringStartsWith(route('passport.authorizations.authorize') . '?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $back);
        parse_str(parse_url($authorize, PHP_URL_QUERY), $asked);
        $this->assertEquals($asked, $back);
    }

    public function test_signing_in_anywhere_else_is_unchanged(): void
    {
        $this->post('/login', ['email' => 'owner@example.com', 'password' => 'password'], ['X-Inertia' => 'true'])
            ->assertRedirect('/');
    }

    /**
     * Approves with $choice and exchanges the code for tokens, as an AI app would.
     *
     * @param  array<int, string>  $choice
     * @return array{access_token: string, refresh_token: string}
     */
    private function connect(string $scope, array $choice): array
    {
        $this->actingAs($this->owner)->get($this->authorizeUrl($scope))->assertOk();

        $location = $this->post(route('passport.authorizations.approve'), ['auth_token' => session('authToken'), 'scopes' => $choice])
            ->assertRedirect()
            ->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT . '?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $query['code'],
            'code_verifier' => $this->verifier,
        ])->assertOk()->json();
    }

    private function authorizeUrl(string $scope, string $redirect = self::REDIRECT): string
    {
        return route('passport.authorizations.authorize', [
            'client_id' => $this->clientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => 'state-1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }
}
