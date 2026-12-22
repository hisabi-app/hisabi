<?php

namespace App\Http\Queries\Goal\GetGoalBalanceQuery;

use App\Domains\Goal\Services\GoalService;

class GetGoalBalanceQueryHandler
{
    public function __construct(
        private readonly GoalService $goalService
    ) {}

    public function handle(GetGoalBalanceQuery $query): GetGoalBalanceQueryResponse
    {
        return new GetGoalBalanceQueryResponse($query->accountIds !== []
            ? $this->goalService->accountBalance($query->accountIds)
            : $this->goalService->balance($query->categoryIds));
    }
}
