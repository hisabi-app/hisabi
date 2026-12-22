<?php

namespace Tests\Feature\AI\Mcp;

use App\Domains\AI\Models\McpUser;
use App\Domains\AI\Services\ChangeLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;

/**
 * Calling Hisabi's MCP tools as a connected AI app: an OAuth client with a name (which the change log
 * records), holding a token for the owner.
 */
trait ActsAsAnAiApp
{
    protected User $owner;

    protected function connect(string $app, array $scopes = ['mcp:read', 'mcp:write']): Client
    {
        $this->owner ??= User::factory()->create();
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient($app, ['https://app.example/callback'], false);
        $this->actAs($client, $scopes);

        return $client;
    }

    // A fresh user each time: the token sits on the model, and another app's call carries its own
    protected function actAs(Client $client, array $scopes = ['mcp:read', 'mcp:write']): void
    {
        Passport::actingAs(McpUser::find($this->owner->id), $scopes, 'api', $client);
    }

    // One value from a tool's structured answer
    protected function value(TestResponse $response, string $path): mixed
    {
        $value = null;
        $response->assertStructuredContentPath($path, function ($found) use (&$value) {
            $value = $found;

            return true;
        });

        return $value;
    }

    // The newest change in the log
    protected function lastChange(): ?Activity
    {
        return app(ChangeLog::class)->latest(1)->first();
    }

    /**
     * Every row of the money tables, to compare before a change and after undoing it.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function snapshot(): array
    {
        return collect(['categories', 'brands', 'transactions', 'sms', 'budgets', 'budget_category', 'goals', 'goal_category', 'goal_account', 'accounts', 'balance_checks', 'transfers', 'transfer_dismissals'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }
}
