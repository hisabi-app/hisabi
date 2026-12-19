<?php

namespace App\Http\Queries\AI\GetAiAppsQuery;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

readonly class GetAiAppsQueryResponse
{
    public function __construct(
        private Collection $apps
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'data' => $this->apps->map(fn (array $app) => [
                'id' => $app['id'],
                'name' => $app['name'],
                'access' => $app['access'],
                'connected_at' => $app['connected_at']->toIso8601String(),
                'last_used_at' => $app['last_used_at']?->toIso8601String(),
            ]),
        ]);
    }
}
