<?php

namespace App\Http\Queries\Goal\GetGoalBalanceQuery;

use Illuminate\Http\JsonResponse;

readonly class GetGoalBalanceQueryResponse
{
    public function __construct(
        private float $total
    ) {}

    public function toResponse(): JsonResponse
    {
        return response()->json([
            'data' => ['total' => round($this->total, 3)],
        ]);
    }
}
