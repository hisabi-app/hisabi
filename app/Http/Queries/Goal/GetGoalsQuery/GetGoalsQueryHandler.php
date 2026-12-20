<?php

namespace App\Http\Queries\Goal\GetGoalsQuery;

use App\Domains\Goal\Services\GoalService;

class GetGoalsQueryHandler
{
    public function __construct(
        private readonly GoalService $goalService
    ) {}

    public function handle(GetGoalsQuery $query): GetGoalsQueryResponse
    {
        return new GetGoalsQueryResponse($this->goalService->getAll());
    }
}
