<?php

namespace App\Domains\AI\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Deletes made by AI apps take two steps: a delete_* tool holds what it would delete here and answers with a
 * confirmation id, and confirm_delete takes it back once the person has agreed in their app. A pending delete
 * is kept in the cache by its kind (a delete_* tool's KIND: 'transaction', 'budget', 'brand', 'category',
 * 'account', 'transfer', or merge_brands' 'merge') and the row's id, for the same user and app only, for a few minutes, and can be taken once.
 */
class PendingDeletes
{
    public const MINUTES = 10;

    /**
     * Holds a delete of one row, $what saying it in words ("45.00 at Corner Shop on 2026-12-03"). $with is
     * anything else the delete needs, such as the brands a merge folds into row $id.
     *
     * @param  array<string, mixed>  $with
     * @return array{id: string, expires_at: CarbonInterface}
     */
    public function hold(string $kind, int $id, string $what, int|string $userId, ?string $clientId, array $with = []): array
    {
        $confirmation = (string) Str::uuid();
        $expiresAt = now()->addMinutes(self::MINUTES);

        Cache::put(self::key($confirmation), [
            'kind' => $kind,
            'id' => $id,
            'what' => $what,
            'user' => (string) $userId,
            'client' => $clientId,
            'with' => $with,
        ], $expiresAt);

        return ['id' => $confirmation, 'expires_at' => $expiresAt];
    }

    /**
     * The pending delete, taken so it can't be confirmed twice. Null when it's unknown, has expired, was
     * taken already, or is held for another user or app: all alike, so one app can't learn another's ids.
     *
     * @return ?array{kind: string, id: int, what: string, with: array<string, mixed>}
     */
    public function take(string $confirmation, int|string $userId, ?string $clientId): ?array
    {
        if (! Str::isUuid($confirmation)) {
            return null;
        }

        $key = self::key($confirmation);

        // A lock, so two calls with the same id at once can't both take it
        $pending = Cache::lock("{$key}:taking", 10)->get(function () use ($key, $userId, $clientId) {
            $pending = Cache::get($key);

            if (! is_array($pending) || $pending['user'] !== (string) $userId || $pending['client'] !== $clientId) {
                return null;
            }

            Cache::forget($key);

            return $pending;
        });

        return is_array($pending) ? ['kind' => $pending['kind'], 'id' => $pending['id'], 'what' => $pending['what'], 'with' => $pending['with'] ?? []] : null;
    }

    private static function key(string $confirmation): string
    {
        return "mcp-delete:{$confirmation}";
    }
}
