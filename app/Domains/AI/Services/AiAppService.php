<?php

namespace App\Domains\AI\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/**
 * The AI apps connected to Hisabi over MCP: each one is an OAuth client the app registered itself,
 * holding Passport tokens for the owner. Settings lists them and revokes them.
 */
class AiAppService
{
    // How often a token's use is written down: last used is for people, so minutes are plenty
    public const TOUCH_EVERY_MINUTES = 5;

    /**
     * The apps that can still reach /mcp for $userId, most recently used first: the client isn't revoked
     * and holds a token that isn't revoked and either hasn't expired or can still be refreshed.
     *
     * @return Collection<int, array{id: string, name: string, access: string, connected_at: Carbon, last_used_at: ?Carbon}>
     */
    public function connected(int $userId): Collection
    {
        $live = $this->tokensFor($userId)
            ->where('revoked', false)
            ->where(fn (Builder $query) => $query
                ->where('expires_at', '>', now())
                ->orWhereHas('refreshToken', fn (Builder $refresh) => $refresh->where('revoked', false)->where('expires_at', '>', now())))
            ->whereHas('client', fn (Builder $client) => $client->where('revoked', false))
            ->with('client:id,name')
            ->get(['id', 'client_id', 'scopes']);

        if ($live->isEmpty()) {
            return collect();
        }

        // Over every token the app has had, refreshed ones included: a refresh replaces the token,
        // and revoking the old one (Passport does on refresh) counts as using it too
        $history = $this->tokensFor($userId)
            ->whereIn('client_id', $live->pluck('client_id')->unique())
            ->groupBy('client_id')
            ->selectRaw('client_id, MIN(created_at) AS connected_at, MAX(CASE WHEN updated_at > created_at THEN updated_at END) AS last_used_at')
            ->toBase()
            ->get()
            ->keyBy('client_id');

        return $live->groupBy('client_id')
            ->map(function (Collection $tokens, string $clientId) use ($history) {
                $used = $history[$clientId]->last_used_at ?? null;

                return [
                    'id' => $clientId,
                    'name' => $tokens->first()->client->name,
                    // What it can do now, across all its live tokens
                    'access' => $tokens->contains(fn (Token $token) => in_array('mcp:write', $token->scopes ?? [], true)) ? 'write' : 'read',
                    'connected_at' => Carbon::parse($history[$clientId]->connected_at),
                    'last_used_at' => $used ? Carbon::parse($used) : null,
                ];
            })
            ->sortByDesc(fn (array $app) => ($app['last_used_at'] ?? $app['connected_at'])->getTimestamp())
            ->values();
    }

    /**
     * Cuts the app off at once and for good: every token, refresh token and pending code it holds for
     * $userId, and the client itself, so it has to register and be approved again to come back.
     * Returns the client, or null when it's unknown, already revoked, or never connected for $userId.
     */
    public function revoke(string $clientId, int $userId): ?Client
    {
        $client = Passport::client()->newQuery()->whereKey($clientId)->where('revoked', false)->lockForUpdate()->first();

        if (! $client || $this->tokensFor($userId)->where('client_id', $clientId)->doesntExist()) {
            return null;
        }

        $tokens = $this->tokensFor($userId)->where('client_id', $clientId);

        Passport::refreshToken()->newQuery()
            ->whereIn('access_token_id', (clone $tokens)->select('id'))
            ->update(['revoked' => true]);
        $tokens->update(['revoked' => true]);
        Passport::authCode()->newQuery()->where('client_id', $clientId)->where('user_id', $userId)->update(['revoked' => true]);

        $client->forceFill(['revoked' => true])->save();

        return $client;
    }

    /**
     * Writes down that the access token was just used, at most once every few minutes, so a busy
     * conversation costs a write now and then rather than one per call. A token that was never
     * touched since it was made is touched on its first use, whenever that is.
     */
    public function touch(string $tokenId): void
    {
        Passport::token()->newQuery()
            ->whereKey($tokenId)
            ->where(fn (Builder $query) => $query
                ->whereColumn('updated_at', '<=', 'created_at')
                ->orWhere('updated_at', '<=', now()->subMinutes(self::TOUCH_EVERY_MINUTES)))
            ->update(['updated_at' => now()]);
    }

    private function tokensFor(int $userId): Builder
    {
        return Passport::token()->newQuery()->where('user_id', $userId);
    }
}
