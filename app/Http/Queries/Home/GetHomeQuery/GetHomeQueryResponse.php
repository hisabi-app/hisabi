<?php

namespace App\Http\Queries\Home\GetHomeQuery;

use App\Http\Resources\BudgetResource;
use App\Http\Resources\GoalResource;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;

readonly class GetHomeQueryResponse
{
    public function __construct(
        private array $home
    ) {}

    public function toResponse(): JsonResponse
    {
        $needsYou = $this->home['needs_you'];

        return response()->json([
            'data' => [
                ...$this->home,
                'needs_you' => [
                    ...$needsYou,
                    'transfers' => [
                        'count' => $needsYou['transfers']['count'],
                        'items' => array_map(fn (array $pair) => [
                            'out' => new TransactionResource($pair['out']),
                            'in' => new TransactionResource($pair['in']),
                        ], $needsYou['transfers']['items']),
                    ],
                    'waiting_legs' => [
                        'count' => $needsYou['waiting_legs']['count'],
                        'items' => TransactionResource::collection($needsYou['waiting_legs']['items']),
                    ],
                ],
                'budgets' => BudgetResource::collection($this->home['budgets']),
                'goals' => GoalResource::collection($this->home['goals']),
                'recent' => TransactionResource::collection($this->home['recent']),
            ],
        ]);
    }
}
