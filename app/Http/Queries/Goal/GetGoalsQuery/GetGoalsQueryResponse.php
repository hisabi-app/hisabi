<?php

namespace App\Http\Queries\Goal\GetGoalsQuery;

use App\Http\Resources\GoalResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;

readonly class GetGoalsQueryResponse
{
    public function __construct(
        private Collection $goals
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'data' => GoalResource::collection($this->goals),
        ]);
    }
}
