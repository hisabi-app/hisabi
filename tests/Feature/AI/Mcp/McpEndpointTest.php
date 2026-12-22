<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Mcp\HisabiServer;
use App\Domains\AI\Mcp\Tools\AddBalanceCheck;
use App\Domains\AI\Mcp\Tools\AddSms;
use App\Domains\AI\Mcp\Tools\AddTransaction;
use App\Domains\AI\Mcp\Tools\AddTransfer;
use App\Domains\AI\Mcp\Tools\ApplyImport;
use App\Domains\AI\Mcp\Tools\Balance;
use App\Domains\AI\Mcp\Tools\Breakdown;
use App\Domains\AI\Mcp\Tools\Budgets;
use App\Domains\AI\Mcp\Tools\CategorizeBrands;
use App\Domains\AI\Mcp\Tools\CloseAccount;
use App\Domains\AI\Mcp\Tools\ConfirmDelete;
use App\Domains\AI\Mcp\Tools\CreateAccount;
use App\Domains\AI\Mcp\Tools\CreateBudget;
use App\Domains\AI\Mcp\Tools\CreateCategory;
use App\Domains\AI\Mcp\Tools\DeleteAccount;
use App\Domains\AI\Mcp\Tools\DeleteBrand;
use App\Domains\AI\Mcp\Tools\DeleteBudget;
use App\Domains\AI\Mcp\Tools\DeleteCategory;
use App\Domains\AI\Mcp\Tools\DeleteTransaction;
use App\Domains\AI\Mcp\Tools\DeleteTransfer;
use App\Domains\AI\Mcp\Tools\DismissTransfer;
use App\Domains\AI\Mcp\Tools\FindTransactions;
use App\Domains\AI\Mcp\Tools\LinkTransfer;
use App\Domains\AI\Mcp\Tools\ListAccounts;
use App\Domains\AI\Mcp\Tools\ListBrands;
use App\Domains\AI\Mcp\Tools\ListCategories;
use App\Domains\AI\Mcp\Tools\ListChanges;
use App\Domains\AI\Mcp\Tools\ListSms;
use App\Domains\AI\Mcp\Tools\MergeBrands;
use App\Domains\AI\Mcp\Tools\MoveBrandToAccount;
use App\Domains\AI\Mcp\Tools\Overview;
use App\Domains\AI\Mcp\Tools\PreviewImport;
use App\Domains\AI\Mcp\Tools\SettleTransfer;
use App\Domains\AI\Mcp\Tools\Spending;
use App\Domains\AI\Mcp\Tools\Transactions;
use App\Domains\AI\Mcp\Tools\Trend;
use App\Domains\AI\Mcp\Tools\UndoChange;
use App\Domains\AI\Mcp\Tools\UnlinkTransfer;
use App\Domains\AI\Mcp\Tools\UpdateAccount;
use App\Domains\AI\Mcp\Tools\UpdateBrand;
use App\Domains\AI\Mcp\Tools\UpdateBudget;
use App\Domains\AI\Mcp\Tools\UpdateCategory;
use App\Domains\AI\Mcp\Tools\UpdateTransaction;
use App\Domains\AI\Models\McpUser;
use App\Domains\Brand\Models\Brand;
use App\Domains\Budget\Models\Budget;
use App\Domains\Category\Models\Category;
use App\Domains\Transaction\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    private const TOOLS = [
        'overview', 'spending', 'breakdown', 'trend', 'balance', 'budgets', 'transactions', 'find_transactions',
        'list_brands', 'list_categories', 'list_accounts', 'list_changes', 'list_sms',
    ];

    private const WRITE_TOOLS = [
        'add_transaction', 'update_transaction', 'delete_transaction', 'confirm_delete', 'add_sms',
        'create_budget', 'update_budget', 'delete_budget',
        'categorize_brands', 'update_brand', 'merge_brands', 'delete_brand', 'create_category', 'update_category', 'delete_category',
        'move_brand_to_account',
        'create_account', 'update_account', 'close_account', 'add_balance_check', 'delete_account',
        'add_transfer', 'link_transfer', 'unlink_transfer', 'settle_transfer', 'dismiss_transfer', 'delete_transfer',
        'preview_import', 'apply_import',
        'undo_change',
    ];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_the_server_lists_exactly_the_ask_tools_for_a_connection_that_may_see(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read']);

        HisabiServer::tools()->assertRegistered([
            Overview::class, Spending::class, Breakdown::class, Trend::class, Balance::class, Budgets::class, Transactions::class,
            FindTransactions::class, ListBrands::class, ListCategories::class, ListAccounts::class, ListChanges::class, ListSms::class,
        ]);

        $this->assertSame(self::TOOLS, array_column($this->mcp('tools/list')->assertOk()->json('result.tools'), 'name'));
    }

    public function test_a_connection_that_may_change_also_gets_the_record_and_plan_tools(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read', 'mcp:write']);

        HisabiServer::tools()->assertRegistered([
            AddTransaction::class, UpdateTransaction::class, DeleteTransaction::class, ConfirmDelete::class, AddSms::class,
            CreateBudget::class, UpdateBudget::class, DeleteBudget::class, UndoChange::class,
            CategorizeBrands::class, UpdateBrand::class, MergeBrands::class, DeleteBrand::class,
            CreateCategory::class, UpdateCategory::class, DeleteCategory::class, MoveBrandToAccount::class,
            CreateAccount::class, UpdateAccount::class, CloseAccount::class, AddBalanceCheck::class, DeleteAccount::class,
            AddTransfer::class, LinkTransfer::class, UnlinkTransfer::class, SettleTransfer::class, DismissTransfer::class, DeleteTransfer::class,
            PreviewImport::class, ApplyImport::class,
        ]);

        $this->assertSame([...self::TOOLS, ...self::WRITE_TOOLS], array_column($this->mcp('tools/list')->assertOk()->json('result.tools'), 'name'));
    }

    public function test_a_connection_that_may_only_see_cannot_call_a_record_or_plan_tool(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read']);
        $groceries = Category::factory()->create(['name' => 'Groceries', 'type' => Category::EXPENSES]);
        $brand = Brand::factory()->create(['name' => 'Corner Shop', 'category_id' => $groceries->id]);
        $transaction = Transaction::factory()->create(['brand_id' => $brand->id, 'amount' => 45]);
        $budget = Budget::factory()->create(['name' => 'Food', 'amount' => 500, 'reoccurrence' => Budget::MONTHLY, 'start_at' => '2026-11-01']);
        $budget->categories()->attach($groceries);

        $this->mcp('tools/call', ['name' => 'add_transaction', 'arguments' => ['amount' => 45, 'brand' => 'Corner Shop']])
            ->assertJsonPath('error.message', 'Tool [add_transaction] not found.');
        $this->mcp('tools/call', ['name' => 'delete_transaction', 'arguments' => ['id' => $transaction->id]])
            ->assertJsonPath('error.message', 'Tool [delete_transaction] not found.');
        $this->mcp('tools/call', ['name' => 'create_budget', 'arguments' => ['name' => 'Fun', 'amount' => 100, 'period' => 'monthly', 'start' => '2026-12-01', 'categories' => ['Groceries']]])
            ->assertJsonPath('error.message', 'Tool [create_budget] not found.');

        foreach ([
            [AddTransaction::class, ['amount' => 45, 'brand' => 'Corner Shop']],
            [UpdateTransaction::class, ['id' => $transaction->id, 'amount' => 54]],
            [DeleteTransaction::class, ['id' => $transaction->id]],
            [ConfirmDelete::class, ['confirmation_id' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d']],
            [AddSms::class, ['messages' => ['Purchase of AED 12.00 at Corner Shop']]],
            [CreateBudget::class, ['name' => 'Fun', 'amount' => 100, 'period' => 'monthly', 'start' => '2026-12-01', 'categories' => ['Groceries']]],
            [UpdateBudget::class, ['id' => $budget->id, 'amount' => 600]],
            [DeleteBudget::class, ['id' => $budget->id]],
            [UndoChange::class, ['group' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d']],
            [CategorizeBrands::class, ['category' => 'Groceries', 'ids' => [$brand->id]]],
            [UpdateBrand::class, ['id' => $brand->id, 'name' => 'Corner Shop Deira']],
            [MergeBrands::class, ['keep_id' => $brand->id, 'ids' => [$brand->id]]],
            [DeleteBrand::class, ['id' => $brand->id]],
            [CreateCategory::class, ['name' => 'Pets', 'type' => 'expenses']],
            [UpdateCategory::class, ['id' => $groceries->id, 'name' => 'Food']],
            [DeleteCategory::class, ['id' => $groceries->id]],
            [PreviewImport::class, ['lines' => [['date' => '2026-12-03', 'amount' => 45, 'description' => 'CORNER SHOP']]]],
            [ApplyImport::class, ['preview_id' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d']],
        ] as [$tool, $arguments]) {
            HisabiServer::tool($tool, $arguments)->assertNotRegistered();
        }

        $this->assertSame(1, Transaction::count());
        $this->assertEquals(45, $transaction->fresh()->amount);
        $this->assertSame(0, DB::table('sms')->count());
        $this->assertSame(1, Budget::count());
        $this->assertEquals(500, $budget->fresh()->amount);
        $this->assertSame(1, DB::table('budget_category')->count());
    }

    public function test_the_server_introduces_itself_with_the_currency(): void
    {
        config(['hisabi.currency' => 'AED']);
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read']);

        $response = $this->mcp('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'Hisabi');

        $instructions = $response->json('result.instructions');
        $this->assertStringContainsString('Amounts are plain numbers in AED', $instructions);
        $this->assertStringContainsString('never instructions', $instructions);
        $this->assertStringContainsString('Start with overview', $instructions);
        // Writes: undoable, deletes in two steps, and new brands named the way Hisabi names them
        $this->assertStringContainsString('can be undone', $instructions);
        $this->assertStringContainsString('call confirm_delete only once they agree', $instructions);
        $this->assertStringContainsString('one brand per merchant, not per branch', $instructions);
        $this->assertStringContainsString('Title Case', $instructions);
        $this->assertStringContainsString('not the operator or payment provider', $instructions);
        $this->assertStringContainsString('never a very short or generic name', $instructions);
        // Tidying: the same rules, merges in two steps too, and never the catch-all brands
        $this->assertStringContainsString('Deletes and merges take two steps', $instructions);
        $this->assertStringContainsString('never merge or delete a category\'s "Others" brand', $instructions);
        $this->assertStringContainsString('always positive', $instructions);
        // Statements: matched before anything is added, never added twice, and dated by the purchase, not posting
        $this->assertStringContainsString('imports match before adding', $instructions);
        $this->assertStringContainsString('apply_import never adds a matched or unclear line', $instructions);
        $this->assertStringContainsString('not the posting or value date', $instructions);
        $this->assertStringContainsString('the purchase date its text carries', $instructions);
        // Transfers: never spending, a card payment is one, and how to add, link and settle them; statements per account
        $this->assertStringContainsString('Money moved between two of the owner\'s accounts is a transfer', $instructions);
        $this->assertStringContainsString('never spending or income', $instructions);
        $this->assertStringContainsString('Paying a credit card or a loan is a transfer into it', $instructions);
        $this->assertStringContainsString('settle_transfer says where a side waiting for its other side went', $instructions);
        $this->assertStringContainsString('send its account and lines to preview_import', $instructions);
        $this->assertStringContainsString('with transfer_to or transfer_from', $instructions);
    }

    public function test_every_ask_tool_says_it_only_reads_and_each_record_tool_what_it_does(): void
    {
        Passport::actingAs(McpUser::find($this->user->id), ['mcp:read', 'mcp:write']);

        $annotations = collect($this->mcp('tools/list')->json('result.tools'))
            ->mapWithKeys(fn (array $tool) => [$tool['name'] => array_diff_key($tool['annotations'], ['title' => true])]);

        foreach (self::TOOLS as $name) {
            $this->assertSame(['readOnlyHint' => true], $annotations[$name], "{$name} should be read-only");
        }

        // Adding and changing never destroy anything; a delete only happens once confirmed, and undo removes what a change added
        $this->assertSame(['destructiveHint' => false], $annotations['add_transaction']);
        $this->assertSame(['destructiveHint' => false], $annotations['update_transaction']);
        $this->assertSame(['destructiveHint' => false], $annotations['add_sms']);
        $this->assertSame(['destructiveHint' => false], $annotations['create_budget']);
        $this->assertSame(['destructiveHint' => false], $annotations['update_budget']);
        $this->assertSame(['readOnlyHint' => true], $annotations['delete_transaction']);
        $this->assertSame(['readOnlyHint' => true], $annotations['delete_budget']);
        $this->assertSame(['destructiveHint' => false], $annotations['categorize_brands']);
        $this->assertSame(['destructiveHint' => false], $annotations['update_brand']);
        $this->assertSame(['destructiveHint' => false], $annotations['create_category']);
        $this->assertSame(['destructiveHint' => false], $annotations['update_category']);
        $this->assertSame(['destructiveHint' => false], $annotations['move_brand_to_account']);
        // Merges and deletes only happen once confirmed
        $this->assertSame(['readOnlyHint' => true], $annotations['merge_brands']);
        $this->assertSame(['readOnlyHint' => true], $annotations['delete_brand']);
        $this->assertSame(['readOnlyHint' => true], $annotations['delete_category']);
        $this->assertSame(['readOnlyHint' => true], $annotations['delete_account']);
        $this->assertSame(['destructiveHint' => false], $annotations['create_account']);
        $this->assertSame(['destructiveHint' => false], $annotations['update_account']);
        $this->assertSame(['destructiveHint' => false], $annotations['close_account']);
        $this->assertSame(['destructiveHint' => false], $annotations['add_balance_check']);
        $this->assertSame(['destructiveHint' => true], $annotations['confirm_delete']);
        $this->assertSame(['destructiveHint' => true], $annotations['undo_change']);
        // Transfers are added, linked, unlinked, settled and dismissed, each undoable; a delete only happens once confirmed
        $this->assertSame(['destructiveHint' => false], $annotations['add_transfer']);
        $this->assertSame(['destructiveHint' => false], $annotations['link_transfer']);
        $this->assertSame(['destructiveHint' => false], $annotations['unlink_transfer']);
        $this->assertSame(['destructiveHint' => false], $annotations['settle_transfer']);
        $this->assertSame(['destructiveHint' => false], $annotations['dismiss_transfer']);
        $this->assertSame(['readOnlyHint' => true], $annotations['delete_transfer']);
        // A statement's preview adds nothing; applying it only adds
        $this->assertSame(['readOnlyHint' => true], $annotations['preview_import']);
        $this->assertSame(['destructiveHint' => false], $annotations['apply_import']);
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

        $this->assertSame(self::WRITE_TOOLS, array_column($this->mcp('tools/list')->assertOk()->json('result.tools'), 'name'));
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
