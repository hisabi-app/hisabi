<?php

namespace App\Domains\AI\Mcp\Tools;

use App\Domains\AI\Mcp\Tools\Concerns\DescribesTransactions;
use App\Domains\AI\Services\ChangeLog;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;

/**
 * What the tools that change Hisabi share. Each write runs through ChangeLog::run(), so it lists in Settings
 * under "Changes made by AI apps", named after the app that made it, and can be undone as a whole.
 */
abstract class WriteTool extends Tool
{
    use DescribesTransactions;

    public function __construct(protected readonly ChangeLog $changes) {}

    // Only for a connection approved for "See and change". tools/call only finds a tool that registers for
    // the connection, so this is checked again on every call, not only when the tools are listed
    public function shouldRegister(Request $request): bool
    {
        return (bool) $request->user()?->tokenCan('mcp:write');
    }

    // The connection's OAuth client, which is the AI app
    protected function clientId(Request $request): ?string
    {
        $token = $request->user()?->currentAccessToken();
        $id = $token instanceof AccessToken ? $token->oauth_client_id : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    // The app's name as it registered itself, as Settings → AI apps lists it
    protected function app(Request $request): string
    {
        $clientId = $this->clientId($request);
        $name = $clientId ? Passport::client()->newQuery()->whereKey($clientId)->value('name') : null;

        return is_string($name) && $name !== '' ? $name : 'An AI app';
    }

    /**
     * The brand named in plain words, matched the way an SMS merchant is (a brand whose name or alias appears
     * in it), or a new one with that name and no category. Asked of the matcher first rather than trusting
     * wasRecentlyCreated, which a brand the matcher made earlier in the same process still carries.
     *
     * @return array{0: Brand, 1: bool} the brand, and whether it's new
     */
    protected function brandNamed(string $name): array
    {
        $matcher = app(BrandMatcher::class);

        if ($brand = $matcher->match($name)) {
            return [$brand, false];
        }

        return [$matcher->matchOrCreate($name), true];
    }

    // Said with every new brand: it has no category yet, like one a new SMS merchant makes
    protected function newBrandNote(Brand $brand): string
    {
        return "{$brand->name} is a new brand without a category. It shows in Needs you for the owner to pick one, "
            . 'and until then its transactions count in no total.';
    }

    /**
     * The change a write made, for undo_change; null when it changed nothing (and so isn't in the log).
     *
     * @return ?array{group: string, summary: string}
     */
    protected function change(?string $group, string $summary): ?array
    {
        return $group ? ['group' => $group, 'summary' => $summary] : null;
    }

    /**
     * The answer as JSON (structured, and as text for apps that only read text), always with the currency.
     *
     * @param  array<string, mixed>  $result
     */
    protected function answer(array $result): ResponseFactory
    {
        return Response::structured([...$result, 'currency' => config('hisabi.currency')]);
    }
}
