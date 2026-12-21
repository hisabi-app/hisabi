<?php

namespace App\Http\Queries\Goal\GetGoalDetailQuery;

use App\Domains\Goal\Services\GoalService;

class GetGoalDetailQueryHandler
{
    public function __construct(
        private readonly GoalService $goalService
    ) {}

    public function handle(GetGoalDetailQuery $query): GetGoalDetailQueryResponse
    {
        return new GetGoalDetailQueryResponse($this->goalService->getDetail($query->id));
    }
}
