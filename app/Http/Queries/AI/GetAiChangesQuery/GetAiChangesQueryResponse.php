<?php

namespace App\Http\Queries\AI\GetAiChangesQuery;

use App\Http\Resources\AiChangeResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

readonly class GetAiChangesQueryResponse
{
    public function __construct(
        private Collection $changes
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'data' => AiChangeResource::collection($this->changes),
        ]);
    }
}
