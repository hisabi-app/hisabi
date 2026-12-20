<?php

namespace App\Domains\AI\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A statement import takes two steps, like a delete (PendingDeletes): preview_import holds the lines it matched
 * here and answers with a preview id, and apply_import takes them back once the person has seen the preview.
 * A preview is kept in the cache for the same user and app only, for half an hour, and can be applied once.
 */
class PendingImports
{
    public const MINUTES = 30;

    /**
     * Holds a preview: the lines as given, and what each was found to be.
     *
     * @param  array<string, mixed>  $preview
     * @return array{id: string, expires_at: CarbonInterface}
     */
    public function hold(array $preview, int|string $userId, ?string $clientId): array
    {
        $id = (string) Str::uuid();
        $expiresAt = now()->addMinutes(self::MINUTES);

        Cache::put(self::key($id), ['user' => (string) $userId, 'client' => $clientId, 'preview' => $preview], $expiresAt);

        return ['id' => $id, 'expires_at' => $expiresAt];
    }

    /**
     * The preview, left in place, so a call that asks for the wrong lines doesn't use it up. Null when it's
     * unknown, has expired, was applied already, or is held for another user or app: all alike, so one app
     * can't learn another's ids.
     *
     * @return ?array<string, mixed>
     */
    public function find(string $id, int|string $userId, ?string $clientId): ?array
    {
        return Str::isUuid($id) ? self::own(Cache::get(self::key($id)), $userId, $clientId) : null;
    }

    /**
     * The preview, taken so it can't be applied twice; null as for find().
     *
     * @return ?array<string, mixed>
     */
    public function take(string $id, int|string $userId, ?string $clientId): ?array
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $key = self::key($id);

        // A lock, so two calls with the same id at once can't both take it
        $preview = Cache::lock("{$key}:taking", 10)->get(function () use ($key, $userId, $clientId) {
            $preview = self::own(Cache::get($key), $userId, $clientId);

            if ($preview !== null) {
                Cache::forget($key);
            }

            return $preview;
        });

        return is_array($preview) ? $preview : null;
    }

    /**
     * @return ?array<string, mixed>
     */
    private static function own(mixed $held, int|string $userId, ?string $clientId): ?array
    {
        if (! is_array($held) || $held['user'] !== (string) $userId || $held['client'] !== $clientId) {
            return null;
        }

        return $held['preview'];
    }

    private static function key(string $id): string
    {
        return "mcp-import:{$id}";
    }
}
