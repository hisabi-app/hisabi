<?php

namespace App\Http\Queries\Goal\GetGoalDetailQuery;

use App\Http\Resources\GoalResource;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;

readonly class GetGoalDetailQueryResponse
{
    public function __construct(
        private array $detail
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'data' => [
                'goal' => new GoalResource($this->detail['goal']),
                'running' => $this->detail['running'],
                'transactions' => TransactionResource::collection($this->detail['transactions']),
            ],
        ]);
    }
}
